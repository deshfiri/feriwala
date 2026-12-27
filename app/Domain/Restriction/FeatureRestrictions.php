<?php

namespace App\Domain\Restriction;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\KycRestrictions;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Exceptions\FeatureRestricted;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Whether staff have stopped a feature for an account (D137): the one place
 * that answers it, asked from inside the server-side Actions and route guards
 * that would otherwise let the activity through, exactly as
 * {@see KycRestrictions} is for a re-verification.
 *
 * It only ever adds a refusal on top of what package, status and role already
 * allow, so lifting a restriction can never hand anyone more than they had.
 *
 * Read from the clock every time: a restriction past its end is not in force,
 * whether or not the sweep has closed it yet.
 */
class FeatureRestrictions
{
    /** @var array<string, Collection<int, FeatureRestriction>> */
    protected array $cache = [];

    /** @var array<string, RestrictedCustomer|null> */
    protected array $customers = [];

    /**
     * The restrictions in force on a partner, vendor or customer, by feature.
     *
     * @return Collection<string, FeatureRestriction>
     */
    public function inForce(BusinessAccount|Supplier|RestrictedCustomer $subject): Collection
    {
        $key = match (true) {
            $subject instanceof Supplier => 's',
            $subject instanceof RestrictedCustomer => 'c',
            default => 'a',
        }.$subject->id;

        $rows = $this->cache[$key] ??= FeatureRestriction::query()
            ->of($subject)
            ->inForce()
            ->get();

        return $rows->filter(fn (FeatureRestriction $row) => $row->isInForce())
            ->keyBy(fn (FeatureRestriction $row) => $row->feature->value);
    }

    public function restricts(BusinessAccount|Supplier|RestrictedCustomer|null $subject, RestrictedFeature $feature): bool
    {
        return $subject !== null && $this->inForce($subject)->has($feature->value);
    }

    /**
     * Refuse when the feature is restricted.
     *
     * @throws FeatureRestricted
     */
    public function ensureAllowed(BusinessAccount|Supplier|RestrictedCustomer|null $subject, RestrictedFeature $feature): void
    {
        $row = $subject === null ? null : $this->inForce($subject)->get($feature->value);

        if ($row !== null) {
            throw new FeatureRestricted($feature, $row->ends_at);
        }
    }

    /**
     * The customer a mobile number names, when staff ever restricted it: the
     * checkout asks this for every order, so a number never restricted costs
     * one indexed read per request.
     */
    public function customer(?string $mobile): ?RestrictedCustomer
    {
        $hash = RestrictedCustomer::hashOf($mobile);

        if ($hash === null) {
            return null;
        }

        if (! array_key_exists($hash, $this->customers)) {
            $this->customers[$hash] = RestrictedCustomer::query()->where('mobile_hash', $hash)->first();
        }

        return $this->customers[$hash];
    }

    /** Whether staff stopped this feature for the customer with that number. */
    public function restrictsCustomer(?string $mobile, RestrictedFeature $feature): bool
    {
        return $this->restricts($this->customer($mobile), $feature);
    }

    /**
     * The partner account or vendor a signed-in person acts for.
     */
    public static function subjectOf(mixed $user): BusinessAccount|Supplier|null
    {
        return match (true) {
            $user instanceof Supplier => $user,
            $user instanceof User => $user->businessAccount,
            default => null,
        };
    }

    /**
     * What the account's own screens are told: the feature and when it ends.
     * Never the reason, nor who applied it.
     *
     * @return list<array{feature: string, ends_at: string|null}>
     */
    public function forScreens(BusinessAccount|Supplier|RestrictedCustomer|null $subject): array
    {
        if ($subject === null) {
            return [];
        }

        return array_values($this->inForce($subject)
            ->sortBy(fn (FeatureRestriction $row) => $row->feature->value)
            ->map(fn (FeatureRestriction $row) => [
                'feature' => $row->feature->value,
                'ends_at' => $row->ends_at?->toIso8601String(),
            ])
            ->all());
    }

    /**
     * The same, with each feature's label, for a screen that is not the
     * account's own (a customer's, shown to staff and to the shop).
     *
     * @return list<array{feature: string, label: string, ends_at: string|null}>
     */
    public function forScreensWithLabels(BusinessAccount|Supplier|RestrictedCustomer|null $subject): array
    {
        return array_map(fn (array $row) => [
            ...$row,
            'label' => RestrictedFeature::from($row['feature'])->label(),
        ], $this->forScreens($subject));
    }

    /**
     * Forget what was read, after a change in this request, or for a queue
     * worker or a test whose state moved underneath it.
     */
    public function forget(): void
    {
        $this->cache = [];
        $this->customers = [];
    }
}
