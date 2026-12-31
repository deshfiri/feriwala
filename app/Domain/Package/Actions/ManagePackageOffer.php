<?php

namespace App\Domain\Package\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Data\PackageOfferInput;
use App\Domain\Package\Data\PackagePrice;
use App\Domain\Package\Enums\PackageOfferStatus;
use App\Domain\Package\Exceptions\PackageOfferRefused;
use App\Domain\Package\Models\Package;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;

/**
 * A package's offer: setting one, changing it, ending it (D156).
 *
 * The regular price in `fee` is never touched, so when an offer ends there is
 * nothing to put back: {@see PackagePrice} simply reads the regular price
 * again. Nothing already bought changes either; a subscription, a payment and
 * an invoice each keep their own copy of what was charged.
 *
 * Every change is in the audit log: saved and ended with who did it, and an
 * offer that started or ran out by itself as the system's own entry.
 */
class ManagePackageOffer
{
    public const SAVED = 'package.offer_saved';

    public const ENDED = 'package.offer_ended';

    public const STARTED = 'package.offer_started';

    public const EXPIRED = 'package.offer_expired';

    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * Put one offer on every package given, new or in place of the one it has.
     * All of them or none: one package it does not fit refuses the whole save.
     *
     * @param  Collection<int, Package>  $packages
     * @param  array<string, string>  $versions  slug => the offer the form was opened with, from {@see self::version()}
     *
     * @throws PackageOfferRefused
     */
    public function save(Collection $packages, PackageOfferInput $offer, User $by, array $versions = []): void
    {
        $this->database->transaction(function () use ($packages, $offer, $by, $versions) {
            $refused = [];

            // One order for everybody, so two saves at once never wait on each other.
            foreach ($packages->sortBy('id') as $package) {
                foreach ($this->saveOne($package, $offer, $by, $versions[$package->slug] ?? null) as $box => $message) {
                    $refused[$box][] = $packages->count() > 1 ? "{$package->name}: {$message}" : $message;
                }
            }

            if ($refused !== []) {
                throw new PackageOfferRefused(array_map(fn (array $messages) => implode(' ', $messages), $refused));
            }
        });
    }

    /**
     * @return array<string, string> what stands in the way, by the box it was typed in
     */
    protected function saveOne(Package $package, PackageOfferInput $offer, User $by, ?string $version): array
    {
        $stored = $this->locked($package);
        $at = CarbonImmutable::now()->startOfSecond();
        $status = PackagePrice::statusOf($stored, $at);

        // Somebody changed the offer while this form was open: saving over
        // it could bring back an offer they had just ended.
        if ($version !== null && $version !== self::version($stored)) {
            return ['versions' => (string) __('package.offer.errors.changed')];
        }

        $live = $status?->isLive() === true;
        $asStored = $live && $offer->startsAt !== null
            && $stored->offer_starts_at?->startOfMinute()->equalTo($offer->startsAt->startOfMinute());

        $startsAt = match (true) {
            $asStored => $stored->offer_starts_at ?? $at,
            $offer->startsAt !== null => $offer->startsAt,
            $status === PackageOfferStatus::Active => $stored->offer_starts_at ?? $at,
            default => $at,
        };

        $before = $this->facts($stored, $at);

        $stored->fill([
            'offer_enabled' => true,
            'offer_registration_percent' => $offer->registration?->percent,
            'offer_registration_amount' => $offer->registration?->amount,
            'offer_upgrade_percent' => $offer->upgrade?->percent,
            'offer_upgrade_amount' => $offer->upgrade?->amount,
            'offer_starts_at' => $startsAt,
            'offer_ends_at' => $offer->endsAt,
        ]);

        $errors = array_filter([
            ...$this->problem($stored),
            'starts_at' => $offer->startsAt !== null && ! $asStored && $offer->startsAt->lessThanOrEqualTo($at)
                ? (string) __('package.offer.errors.start_past')
                : null,
            'ends_at' => match (true) {
                $offer->endsAt === null => null,
                $offer->endsAt->lessThanOrEqualTo($at) => (string) __('package.offer.errors.end_past'),
                $offer->endsAt->lessThanOrEqualTo($startsAt) => (string) __('package.offer.errors.end_before_start'),
                default => null,
            },
        ]);

        if ($errors !== [] || ! $stored->isDirty()) {
            return $errors;
        }

        $stored->offer_logged_status = PackagePrice::statusOf($stored, $at)?->value;
        $stored->save();

        $this->record(self::SAVED, $stored, $by, $before, $this->facts($stored, $at));

        return [];
    }

    /**
     * End an offer that is running or set to start: the regular price applies
     * from this moment.
     *
     * @return bool whether there was one to end
     */
    public function end(Package $package, User $by): bool
    {
        return (bool) $this->database->transaction(function () use ($package, $by) {
            $stored = $this->locked($package);
            $at = CarbonImmutable::now()->startOfSecond();

            if (PackagePrice::statusOf($stored, $at)?->isLive() !== true) {
                return false;
            }

            $before = $this->facts($stored, $at);

            $stored->fill([
                'offer_enabled' => false,
                'offer_logged_status' => PackageOfferStatus::Disabled->value,
            ])->save();

            $this->record(self::ENDED, $stored, $by, $before, $this->facts($stored, $at));

            return true;
        });
    }

    /**
     * Refuse a new regular or minimum price that a live offer no longer fits,
     * so an offer cannot be broken from the other side.
     *
     * @throws PackageOfferRefused
     */
    public function assertFits(Package $package): void
    {
        $live = PackagePrice::statusOf($package, CarbonImmutable::now())?->isLive() === true;

        if ($live && $this->problem($package) !== []) {
            throw new PackageOfferRefused([
                $package->wasChanged('fee') ? 'fee' : 'minimum_price' => (string) __('package.offer.errors.no_longer_fits'),
            ]);
        }
    }

    /**
     * Write down the offers that started or ran out by themselves, once each.
     *
     * Only the record: the price already changed with the clock. An offer that
     * started and ended between two runs gets both entries.
     *
     * @return int how many entries were written
     */
    public function recordClockChanges(?CarbonImmutable $at = null): int
    {
        $at ??= CarbonImmutable::now();
        $written = 0;

        $ids = Package::query()
            ->where('offer_enabled', true)
            ->whereIn('offer_logged_status', [PackageOfferStatus::Scheduled->value, PackageOfferStatus::Active->value])
            ->where(fn ($query) => $query
                ->where('offer_ends_at', '<=', $at)
                ->orWhere(fn ($starting) => $starting
                    ->where('offer_logged_status', PackageOfferStatus::Scheduled->value)
                    ->where('offer_starts_at', '<=', $at)))
            ->pluck('id');

        foreach ($ids as $id) {
            $written += (int) $this->database->transaction(function () use ($id, $at): int {
                $package = Package::query()->whereKey($id)->lockForUpdate()->first();
                $status = $package === null ? null : PackagePrice::statusOf($package, $at);

                // Changed by someone, or written by another run, since the scan.
                if ($package === null || $status === null || $status->value === $package->offer_logged_status) {
                    return 0;
                }

                $written = 0;

                if ($package->offer_logged_status === PackageOfferStatus::Scheduled->value
                    && in_array($status, [PackageOfferStatus::Active, PackageOfferStatus::Expired], true)) {
                    $this->record(self::STARTED, $package, null, null, $this->facts($package, $at, PackageOfferStatus::Active));
                    $written++;
                }

                if ($status === PackageOfferStatus::Expired) {
                    $this->record(self::EXPIRED, $package, null, null, $this->facts($package, $at));
                    $written++;
                }

                $package->forceFill(['offer_logged_status' => $status->value])->save();

                return $written;
            });
        }

        return $written;
    }

    /**
     * Names the offer as it is stored, so a form can tell whether it changed
     * since it was opened. The clock starting or ending it does not.
     */
    public static function version(Package $package): string
    {
        return substr(hash('sha256', implode('|', [
            $package->offer_enabled ? '1' : '0',
            $package->offer_registration_percent,
            $package->offer_registration_amount?->toDecimal(),
            $package->offer_upgrade_percent,
            $package->offer_upgrade_amount?->toDecimal(),
            $package->offer_starts_at?->getTimestamp(),
            $package->offer_ends_at?->getTimestamp(),
        ])), 0, 16);
    }

    /**
     * Why this package cannot be sold at its offer, beside the box it was typed
     * in; empty when it can. An upgrade's is held to the whole price as well:
     * the partner may have next to nothing left of the package they hold.
     *
     * @return array<string, string>
     */
    protected function problem(Package $package): array
    {
        $problems = [];

        foreach (['registration' => CouponPurchase::Activation, 'upgrade' => CouponPurchase::Upgrade] as $box => $purchase) {
            $discount = $package->discount($purchase);

            if ($discount === null) {
                continue;
            }

            $price = $discount->priceAfter($package->fee);

            $problems["{$box}.value"] = match (true) {
                $price === null => (string) __('package.offer.errors.too_much', ['price' => $package->fee->format()]),
                // The least it may be sold for, by a coupon (D124) or an offer.
                $package->minimum_price !== null && $price->lessThan($package->minimum_price) => (string) __('package.offer.errors.below_minimum', ['price' => $package->minimum_price->format()]),
                default => null,
            };
        }

        return array_filter($problems);
    }

    protected function locked(Package $package): Package
    {
        /** @var Package $stored */
        $stored = Package::query()->withTrashed()->whereKey($package->id)->lockForUpdate()->firstOrFail();

        return $stored;
    }

    /**
     * @return array<string, string|null>
     */
    protected function facts(Package $package, CarbonImmutable $at, ?PackageOfferStatus $status = null): array
    {
        return [
            'offer_status' => ($status ?? PackagePrice::statusOf($package, $at))?->value,
            'offer_price' => $package->discount(CouponPurchase::Activation)?->priceAfter($package->fee)?->toDecimal(),
            'offer_registration_percent' => $package->offer_registration_percent,
            'offer_registration_amount' => $package->offer_registration_amount?->toDecimal(),
            'offer_upgrade_percent' => $package->offer_upgrade_percent,
            'offer_upgrade_amount' => $package->offer_upgrade_amount?->toDecimal(),
            'regular_price' => $package->fee->toDecimal(),
            'offer_starts_at' => $package->offer_starts_at?->toIso8601String(),
            'offer_ends_at' => $package->offer_ends_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, string|null>|null  $before
     * @param  array<string, string|null>  $after
     */
    protected function record(string $action, Package $package, ?User $by, ?array $before, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $by?->id,
            actorType: $by === null ? 'system' : 'user',
            auditableType: Package::class,
            auditableId: $package->id,
            before: $before,
            after: $after,
            module: 'package',
        ));
    }
}
