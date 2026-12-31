<?php

namespace App\Domain\Package\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\PackageFeatureType;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Gives a package's current customers what the package says today (D136).
 *
 * Each customer's subscription keeps a copy of the package as it was bought
 * (§8.3), so changing the package changes nothing for them on its own. This is
 * the one deliberate way across, asked for by the owner when every partner on
 * Pro moved to the new lifetime Pro: for each subscription that still grants
 * something, on this package,
 *
 *   - its copy becomes the package as it is now, except that **no limit is
 *     lowered and nothing granted is taken away**: a higher limit, unlimited,
 *     or a facility the customer already had is kept;
 *   - on a lifetime package its end date goes, so a term that was due for
 *     renewal or inside its grace days is plain active again, and the
 *     reminders stop;
 *   - an unpaid renewal opened for it is cancelled, so nobody is asked to pay
 *     for a renewal they no longer need.
 *
 * Updated **in place**, not as a new subscription: the websites, their domain
 * and hosting periods hang on the subscription itself, and a new one would
 * have to be re-linked to every one of them. The old copy and dates are kept
 * in the audit log instead, one line per customer, under one batch, so the
 * whole move can be undone. Nothing is charged, no email or notice is sent,
 * and websites, orders, products, wallets and staff are not touched.
 *
 * Skipped and listed, never changed: terms that ended or were cancelled, ones
 * not paid for yet, and an account part way through moving to another package.
 */
class ApplyPackageTerms
{
    public const AUDIT_ACTION = 'package.terms_applied';

    public const UNDO_ACTION = 'package.terms_applied_undone';

    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * What would change, changing nothing.
     *
     * @return array{package: string, lifetime: bool, moving: array<int, array<string, mixed>>, unpaid: array<int, array<string, mixed>>, skipped: array<int, array<string, mixed>>}
     */
    public function preview(Package $package): array
    {
        $package->loadMissing(['features', 'charges']);
        $terms = SubscriptionTerms::capture($package);

        $moving = [];

        foreach ($this->entitling($package)->get() as $subscription) {
            if ($this->midChange($subscription)) {
                continue;
            }

            $moving[] = $this->describe($subscription, $terms);
        }

        $unpaid = [];

        foreach ($this->unpaidChoices($package)->get() as $subscription) {
            $unpaid[] = $this->describe($subscription, $terms);
        }

        return [
            'package' => $package->name,
            'lifetime' => $package->validity_days === null,
            'moving' => $moving,
            'unpaid' => $unpaid,
            'skipped' => $this->skipped($package),
        ];
    }

    /**
     * Make the move. Run again, it changes nothing already moved.
     *
     * @return array{batch: string, moved: int, unchanged: int, renewals_cancelled: int, unpaid_moved: int, skipped: array<int, array<string, mixed>>}
     */
    public function apply(Package $package): array
    {
        $package->loadMissing(['features', 'charges']);
        $batch = (string) Str::ulid();
        $moved = 0;
        $unchanged = 0;
        $renewalsCancelled = 0;

        foreach ($this->entitling($package)->pluck('id') as $id) {
            $this->database->transaction(function () use ($id, $package, $batch, &$moved, &$unchanged, &$renewalsCancelled) {
                /** @var UserPackage|null $subscription */
                $subscription = UserPackage::query()->whereKey($id)->lockForUpdate()->first();

                if ($subscription === null
                    || ! $subscription->status->entitles()
                    || $subscription->package_id !== $package->id
                    || $this->midChange($subscription)) {
                    return;
                }

                $before = $this->snapshot($subscription);
                $terms = $this->merged($subscription, SubscriptionTerms::capture($package));
                $lifetime = $package->validity_days === null;

                $subscription->terms = $terms;
                $subscription->terms_captured_at = now()->toImmutable();

                if ($lifetime) {
                    $subscription->expires_at = null;
                    $subscription->grace_ends_at = null;

                    if ($subscription->status !== UserPackageStatus::Active) {
                        // Renewal due and grace both return to Active.
                        $subscription->transitionTo(UserPackageStatus::Active);
                    }
                }

                $after = $this->snapshot($subscription);

                if ($this->sameTerms($before, $after)) {
                    $unchanged++;

                    return;
                }

                $subscription->save();

                $cancelled = 0;

                if ($lifetime) {
                    $renewals = UserPackage::query()
                        ->where('renews_user_package_id', $subscription->id)
                        ->where('status', UserPackageStatus::PendingPayment)
                        ->lockForUpdate()
                        ->get();

                    foreach ($renewals as $renewal) {
                        $renewal->transitionTo(UserPackageStatus::Cancelled);
                        $renewal->cancelled_at = now()->toImmutable();
                        $renewal->save();
                        $cancelled++;
                    }
                }

                $renewalsCancelled += $cancelled;
                $moved++;

                $this->audit->handle(new AuditEntry(
                    action: self::AUDIT_ACTION,
                    auditableType: UserPackage::class,
                    auditableId: $subscription->id,
                    before: $before,
                    after: [...$after, 'batch' => $batch, 'renewals_cancelled' => $cancelled],
                    module: 'package',
                ));
            });
        }

        $unpaidMoved = 0;

        foreach ($this->unpaidChoices($package)->pluck('id') as $id) {
            $this->database->transaction(function () use ($id, $package, $batch, &$unpaidMoved) {
                /** @var UserPackage|null $subscription */
                $subscription = UserPackage::query()->whereKey($id)->lockForUpdate()->first();

                if ($subscription === null
                    || $subscription->status !== UserPackageStatus::PendingPayment
                    || $subscription->package_id !== $package->id
                    || $subscription->renews_user_package_id !== null
                    || $subscription->source !== SubscriptionSource::Purchase) {
                    return;
                }

                $before = $this->snapshot($subscription);

                $subscription->terms = $this->mergedKeepingPrice($subscription, SubscriptionTerms::capture($package));
                $subscription->terms_captured_at = now()->toImmutable();

                $after = $this->snapshot($subscription);

                if ($this->sameTerms($before, $after)) {
                    return;
                }

                $subscription->save();
                $unpaidMoved++;

                $this->audit->handle(new AuditEntry(
                    action: self::AUDIT_ACTION,
                    auditableType: UserPackage::class,
                    auditableId: $subscription->id,
                    before: $before,
                    after: [...$after, 'batch' => $batch, 'unpaid' => true],
                    module: 'package',
                ));
            });
        }

        return [
            'batch' => $batch,
            'moved' => $moved,
            'unchanged' => $unchanged,
            'renewals_cancelled' => $renewalsCancelled,
            'unpaid_moved' => $unpaidMoved,
            'skipped' => $this->skipped($package),
        ];
    }

    /**
     * Put back the copies and dates a batch replaced.
     *
     * The terms and dates come back exactly. The status stays Active: the
     * daily sweep moves a term whose old end date is near or past on to
     * renewal due or ended, as it would have. A cancelled renewal invoice is
     * not reopened; the customer can open a new renewal.
     *
     * @return array{restored: int}
     */
    public function undo(string $batch): array
    {
        $restored = 0;

        $logs = AuditLog::query()
            ->where('action', self::AUDIT_ACTION)
            ->where('after->batch', $batch)
            ->get();

        foreach ($logs as $log) {
            $this->database->transaction(function () use ($log, $batch, &$restored) {
                /** @var UserPackage|null $subscription */
                $subscription = UserPackage::query()->whereKey($log->auditable_id)->lockForUpdate()->first();
                /** @var array<string, mixed> $before */
                $before = $log->before ?? [];

                if ($subscription === null || ! isset($before['terms'])) {
                    return;
                }

                $now = $this->snapshot($subscription);

                $subscription->terms = $before['terms'];
                $subscription->terms_captured_at = isset($before['terms_captured_at']) ? $before['terms_captured_at'] : null;
                $subscription->expires_at = isset($before['expires_at']) ? $before['expires_at'] : null;
                $subscription->grace_ends_at = isset($before['grace_ends_at']) ? $before['grace_ends_at'] : null;
                $subscription->save();
                $restored++;

                $this->audit->handle(new AuditEntry(
                    action: self::UNDO_ACTION,
                    auditableType: UserPackage::class,
                    auditableId: $subscription->id,
                    before: $now,
                    after: [...$this->snapshot($subscription), 'batch' => $batch],
                    module: 'package',
                ));
            });
        }

        return ['restored' => $restored];
    }

    /**
     * The package's new copy, keeping whatever the customer already had more of.
     *
     * @return array<string, mixed>
     */
    protected function merged(UserPackage $subscription, SubscriptionTerms $new): array
    {
        $held = $subscription->terms();
        $stored = $new->toArray();

        if ($held === null) {
            return $stored;
        }

        // What this customer paid on an offer stays theirs; an offer running
        // now is not one they bought at (D156).
        if ($held->offerFee !== null) {
            $stored['offer_fee'] = $held->offerFee->toDecimal();
        }

        foreach (PackageFeature::cases() as $feature) {
            $stored['features'][$feature->value] = $this->higher(
                $feature,
                $held->feature($feature),
                $new->feature($feature),
            );
        }

        return $stored;
    }

    /**
     * For a package chosen and not yet paid for (owner, 2026-12-26): the new
     * copy's features and length, the more generous kept, and every figure of
     * money exactly as it was quoted when the package was chosen. So paying
     * later gives the package as it is now, at the price they were shown.
     *
     * @return array<string, mixed>
     */
    protected function mergedKeepingPrice(UserPackage $subscription, SubscriptionTerms $new): array
    {
        $merged = $this->merged($subscription, $new);
        $held = $subscription->terms()?->toArray();

        if ($held === null) {
            return $merged;
        }

        foreach (['fee', 'registration_fee', 'renewal_fee', 'required_deposit', 'minimum_balance', 'currency_code', 'charges'] as $money) {
            if (array_key_exists($money, $held)) {
                $merged[$money] = $held[$money];
            }
        }

        return $merged;
    }

    /**
     * Packages chosen at sign-up and not yet paid for: what they will get when
     * they pay. Not renewals (those are cancelled on a lifetime move) and not a
     * move to another package (that one carries its own terms).
     *
     * @return Builder<UserPackage>
     */
    protected function unpaidChoices(Package $package)
    {
        return UserPackage::query()
            ->with('businessAccount')
            ->where('package_id', $package->id)
            ->where('status', UserPackageStatus::PendingPayment)
            ->whereNull('renews_user_package_id')
            ->where('source', SubscriptionSource::Purchase)
            ->orderBy('id');
    }

    /**
     * The more generous of two values for one feature: unlimited over any
     * number, the larger number, granted over not.
     */
    protected function higher(PackageFeature $feature, bool|int|string|null $held, bool|int|string|null $new): bool|int|string|null
    {
        return match ($feature->type()) {
            PackageFeatureType::Limit => $held === null || $new === null ? null : max((int) $held, (int) $new),
            PackageFeatureType::Boolean => $held === true || $new === true,
            PackageFeatureType::Text => $new,
        };
    }

    /**
     * @return Builder<UserPackage>
     */
    protected function entitling(Package $package)
    {
        return UserPackage::query()
            ->with('businessAccount')
            ->where('package_id', $package->id)
            ->whereIn('status', UserPackageStatus::entitling())
            ->orderBy('id');
    }

    /**
     * An account with a move to another package opened and not yet paid.
     */
    protected function midChange(UserPackage $subscription): bool
    {
        return UserPackage::query()
            ->where('business_account_id', $subscription->business_account_id)
            ->where('status', UserPackageStatus::PendingPayment)
            ->whereIn('source', [SubscriptionSource::Upgrade, SubscriptionSource::Downgrade])
            ->exists();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function skipped(Package $package): array
    {
        $out = [];

        foreach ($this->entitling($package)->get() as $subscription) {
            if ($this->midChange($subscription)) {
                $out[] = $this->who($subscription) + ['reason' => 'moving to another package'];
            }
        }

        $others = UserPackage::query()
            ->with('businessAccount')
            ->where('package_id', $package->id)
            ->whereIn('status', [UserPackageStatus::Expired, UserPackageStatus::Cancelled, UserPackageStatus::PendingPayment])
            ->whereNull('renews_user_package_id')
            // An unpaid sign-up is moved too (unpaidChoices), not skipped.
            ->where(fn ($query) => $query->where('status', '!=', UserPackageStatus::PendingPayment)
                ->orWhere('source', '!=', SubscriptionSource::Purchase))
            ->orderBy('id')
            ->get();

        foreach ($others as $subscription) {
            $out[] = $this->who($subscription) + ['reason' => match ($subscription->status) {
                UserPackageStatus::Expired => 'ended',
                UserPackageStatus::Cancelled => 'cancelled',
                default => 'not paid yet',
            }];
        }

        return $out;
    }

    /**
     * One customer's line in the dry run: who, where they stand, what changes.
     *
     * @return array<string, mixed>
     */
    protected function describe(UserPackage $subscription, SubscriptionTerms $terms): array
    {
        $held = $subscription->terms();
        $changes = [];

        foreach (PackageFeature::editable() as $feature) {
            // The term's own value: null on a limit is unlimited, never "none".
            $from = $held !== null ? $held->feature($feature) : $feature->default();
            $to = $this->higher($feature, $from, $terms->feature($feature));

            if ($from !== $to) {
                $changes[] = sprintf('%s: %s → %s', $feature->value, $this->word($from), $this->word($to));
            }
        }

        return $this->who($subscription) + [
            'status' => $subscription->status->value,
            'ends' => $subscription->expires_at?->toDateString() ?? 'never',
            'changes' => $changes,
        ];
    }

    /**
     * @return array{account: string, partner: string|null}
     */
    protected function who(UserPackage $subscription): array
    {
        return [
            'account' => $subscription->businessAccount->name ?? '#'.$subscription->business_account_id,
            'partner' => $subscription->businessAccount?->partner_number,
        ];
    }

    protected function word(bool|int|string|null $value): string
    {
        return match (true) {
            $value === null => 'unlimited',
            $value === true => 'yes',
            $value === false => 'no',
            default => (string) $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function snapshot(UserPackage $subscription): array
    {
        return [
            'terms' => $subscription->terms,
            'terms_captured_at' => $subscription->terms_captured_at?->toIso8601String(),
            'expires_at' => $subscription->expires_at?->toIso8601String(),
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            'status' => $subscription->status->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    protected function sameTerms(array $before, array $after): bool
    {
        return $before['terms'] == $after['terms']
            && $before['expires_at'] === $after['expires_at']
            && $before['grace_ends_at'] === $after['grace_ends_at']
            && $before['status'] === $after['status'];
    }
}
