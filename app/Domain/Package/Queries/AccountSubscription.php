<?php

namespace App\Domain\Package\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageCard;
use App\Domain\Package\PackageComparison;

/**
 * What an account's own subscription looks like to them (§8.2, §8.4).
 *
 * Built from the **captured terms**, not the package as it stands today. The
 * whole point of the snapshot is that an account sees what it bought; reading
 * the live row here would undo that at the last step, on the one screen where
 * the difference is visible to the person it affects.
 *
 * Shows history as well as the current term. "What am I on" and "what have I
 * paid for" are both questions an account holder asks, and a screen answering
 * only the first sends them to support for the second.
 */
class AccountSubscription
{
    /**
     * The subscription an account is currently on, or null before it has one.
     *
     * @return array<string, mixed>|null
     */
    public function current(BusinessAccount $account): ?array
    {
        // A term that grants something, or one waiting to be paid for — the
        // two an account holder would call "mine".
        $live = [
            UserPackageStatus::Active,
            UserPackageStatus::RenewalDue,
            UserPackageStatus::GracePeriod,
            UserPackageStatus::PendingPayment,
        ];

        /*
         * `current_user_package_id` is a pointer, and cancelling or expiring a
         * term does not clear it — so the pointer alone would keep presenting a
         * closed term as the current one, complete with its renewal fee and the
         * entitlements it no longer grants. Its status has to agree.
         */
        $pointed = $account->currentPackage()->with('package')->first();

        $subscription = $pointed !== null && in_array($pointed->status, $live, true)
            ? $pointed
            : $account->packages()->whereIn('status', $live)->latest('id')->first();

        if ($subscription === null) {
            return null;
        }

        $row = $this->present($subscription, withFeatures: true);

        // What it includes, said as its card says it (D136), and the rule that
        // a paid package moves only up.
        $row['card'] = app(PackageCard::class)->forSubscription($subscription);
        // What the term includes, in the comparison's groups and words.
        $terms = $subscription->terms();
        $row['includes'] = $terms === null ? [] : app(PackageComparison::class)->included(
            fn (PackageFeature $feature) => $terms->feature($feature),
        );
        $row['is_paid_package'] = $subscription->isPaidPackage();
        // The package's price, as it was sold to this account.
        $row['price'] = $subscription->terms()?->soldAt()->jsonSerialize();
        $row['can_upgrade'] = $subscription->package !== null && Package::query()
            ->available()
            ->where('fee', '>', $subscription->terms()?->fee->toDecimal() ?? '0')
            ->exists();

        return $row;
    }

    /**
     * Every term this account has held, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function history(BusinessAccount $account): array
    {
        return $account->packages()
            ->orderByDesc('id')
            ->get()
            ->map(fn (UserPackage $subscription) => $this->present($subscription))
            ->all();
    }

    /**
     * The status as a person reads it. A package waiting for activation whose
     * payment Banij recorded as made outside the platform, or waived (D109),
     * is not "awaiting payment": it says which. Its status stays pending
     * payment until the account is activated.
     *
     * @return array{status_label: string, status_tone: string}
     */
    protected function statusShown(UserPackage $subscription): array
    {
        $account = $subscription->status === UserPackageStatus::PendingPayment
            ? BusinessAccount::query()->find($subscription->business_account_id)
            : null;

        if ($account !== null && $account->activationPaymentIsWaived()) {
            return [
                'status_label' => (string) __($subscription->source === SubscriptionSource::Purchase
                    ? 'package.status.paid_outside'
                    : 'package.status.payment_waived'),
                'status_tone' => 'success',
            ];
        }

        return [
            'status_label' => $subscription->status->label(),
            'status_tone' => $subscription->status->tone(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(UserPackage $subscription, bool $withFeatures = false): array
    {
        $terms = $subscription->terms();

        $row = [
            'id' => $subscription->public_id,

            // The name as it was sold. A package renamed since must not
            // retitle a term somebody already holds.
            'package' => $terms?->name,

            'status' => $subscription->status->value,
            ...$this->statusShown($subscription),
            'entitles' => $subscription->status->entitles(),

            'source' => $subscription->source->value,
            'source_label' => $subscription->source->label(),

            'started_at' => $subscription->started_at?->toIso8601String(),
            'expires_at' => $subscription->expires_at?->toIso8601String(),
            'grace_ends_at' => $subscription->grace_ends_at?->toIso8601String(),
            'cancelled_at' => $subscription->cancelled_at?->toIso8601String(),

            'days_remaining' => $this->daysRemaining($subscription),
            'in_grace_period' => $subscription->isInGracePeriod(),

            'paid' => $subscription->paid_fee?->jsonSerialize(),

            'renewal_fee' => $terms?->renewalFee?->jsonSerialize(),
            'renewal_frequency' => $terms?->renewalFrequency,
        ];

        if (! $withFeatures || $terms === null) {
            return $row;
        }

        // What this term actually grants, resolved from the snapshot — so an
        // account reading its limits sees the ones it is held to.
        $row['features'] = array_map(
            fn (PackageFeature $feature) => [
                'key' => $feature->value,
                'label' => $feature->label(),
                'type' => $feature->type()->value,
                'value' => $terms->feature($feature),
            ],
            PackageFeature::cases(),
        );

        return $row;
    }

    /**
     * Whole days until the term ends, negative once it has.
     */
    protected function daysRemaining(UserPackage $subscription): ?int
    {
        if ($subscription->expires_at === null) {
            return null;
        }

        // Floor, so "1 day left" never appears for something due in an hour.
        return (int) floor(
            now()->diffInHours($subscription->expires_at, absolute: false) / 24
        );
    }
}
