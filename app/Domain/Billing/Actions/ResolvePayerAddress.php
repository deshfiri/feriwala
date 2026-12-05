<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\AddressStatus;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Location\Queries\AreaAddress;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Integrations\Payment\Data\PayerAddress;

/**
 * The postal address a gateway that requires one is given for a payer.
 *
 * One answer from every address the payer has already given, best first:
 *
 *   1. the billing, then shipping, address the order was placed with — what the
 *      payer typed on the checkout page a moment ago;
 *   2. the Partner portal's address book (business, then operational);
 *   3. the owner's saved billing, shipping and present addresses.
 *
 * The first one with every part a gateway insists on wins. Nothing is ever
 * defaulted or invented: when none is complete the answer is `null`, and
 * {@see missing()} names what the most relevant address still lacks so the
 * payer is told exactly what to add.
 */
class ResolvePayerAddress
{
    /** What a gateway needs, with the label shown to the payer. */
    protected const PARTS = [
        'line' => 'street address',
        'city' => 'city',
        'state' => 'division or district',
        'postcode' => 'postcode',
        'country' => 'country',
    ];

    public function __construct(protected AreaAddress $areas) {}

    public function handle(?BusinessAccount $account, ?Order $order = null): ?PayerAddress
    {
        foreach ($this->candidates($account, $order) as $candidate) {
            if ($this->missingFrom($candidate) === []) {
                /** @var array{line: string, city: string, state: string, postcode: string, country: string} $parts */
                $parts = array_map(fn (mixed $part): string => trim((string) $part), $candidate);

                return new PayerAddress(...$parts);
            }
        }

        return null;
    }

    /**
     * The account owner's own billing address, when it is complete — the
     * address every partner payment is made with, on any gateway.
     */
    public function billing(BusinessAccount $account): ?PayerAddress
    {
        $billing = $account->owner === null
            ? null
            : UserAddress::query()->currentFor($account->owner->id, AddressType::Billing)->first();

        return $billing === null ? null : $this->fromSnapshot($billing->toSnapshot());
    }

    /**
     * A saved address (a `UserAddress` snapshot) as a gateway's payer address,
     * when it is complete.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function fromSnapshot(array $snapshot): ?PayerAddress
    {
        $candidate = $this->fromFlat($snapshot);

        if ($this->missingFrom($candidate) !== []) {
            return null;
        }

        /** @var array{line: string, city: string, state: string, postcode: string, country: string} $parts */
        $parts = array_map(fn (mixed $part): string => trim((string) $part), $candidate);

        return new PayerAddress(...$parts);
    }

    /**
     * @return array{line: mixed, city: mixed, state: mixed, postcode: mixed, country: mixed}|null
     */
    protected function billingCandidate(BusinessAccount $account): ?array
    {
        if ($account->owner === null) {
            return null;
        }

        $address = UserAddress::query()->currentFor($account->owner->id, AddressType::Billing)->first();

        return $address === null ? null : $this->fromFlat($address->toSnapshot());
    }

    /**
     * What the most relevant address on file still lacks, as plain labels.
     *
     * @return list<string>
     */
    public function missing(?BusinessAccount $account, ?Order $order = null): array
    {
        // The address closest to complete: the payer is told the least they must add.
        $fewest = null;

        foreach ($this->candidates($account, $order) as $candidate) {
            $missing = $this->missingFrom($candidate);

            if ($fewest === null || count($missing) < count($fewest)) {
                $fewest = $missing;
            }
        }

        return $fewest ?? array_values(self::PARTS);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return list<string>
     */
    protected function missingFrom(array $candidate): array
    {
        $missing = [];

        foreach (self::PARTS as $key => $label) {
            $value = $candidate[$key] ?? null;

            if (! is_string($value) || trim($value) === '') {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    /**
     * Every address the payer has given, best first, as the five parts.
     *
     * @return iterable<array{line: mixed, city: mixed, state: mixed, postcode: mixed, country: mixed}>
     */
    protected function candidates(?BusinessAccount $account, ?Order $order): iterable
    {
        foreach ([$order?->billing_address, $order?->shipping_address] as $snapshot) {
            if (is_array($snapshot) && $snapshot !== []) {
                // An address chosen by its area: what it lacks comes from the area.
                yield $this->fromFlat($this->areas->complete($snapshot));
            }
        }

        // A storefront customer pays for their own order: their address or none.
        // The Partner's address book is the Partner's, never the customer's.
        if ($account === null || $order?->source === OrderSource::Website) {
            return;
        }

        // The billing address the owner keeps for payments comes first.
        $billing = $this->billingCandidate($account);

        if ($billing !== null) {
            yield $billing;
        }

        $shared = SharedAddress::query()
            ->where('owner_type', AddressOwnerType::BusinessAccount->value)
            ->where('owner_id', $account->id)
            ->where('status', AddressStatus::Active->value)
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();

        foreach ($shared as $address) {
            yield [
                'line' => $address->detailed_address,
                'city' => $address->location_snapshot['district']['en'] ?? null,
                'state' => $address->location_snapshot['division']['en'] ?? null,
                'postcode' => $address->postcode,
                'country' => 'BD',
            ];
        }

        if ($account->owner === null) {
            return;
        }

        foreach ([AddressType::Shipping, AddressType::Present] as $type) {
            foreach (UserAddress::query()->currentFor($account->owner->id, $type)->get() as $address) {
                yield $this->fromFlat($address->toSnapshot());
            }
        }
    }

    /**
     * A checkout address (`line_1` or a storefront's `line1`, `city`, `district`,
     * `postcode`, `country`).
     *
     * A city left blank falls back to the district it sits in, and the other
     * way round — both are real places the payer named, not placeholders. The
     * state is the division when the address has one (an address chosen by its
     * area), otherwise the district.
     *
     * @param  array<array-key, mixed>  $flat
     * @return array{line: mixed, city: mixed, state: mixed, postcode: mixed, country: mixed}
     */
    protected function fromFlat(array $flat): array
    {
        $city = $this->text($flat['city'] ?? null) ?? $this->text($flat['district'] ?? null);
        $state = $this->text($flat['division'] ?? null) ?? $this->text($flat['district'] ?? null) ?? $this->text($flat['city'] ?? null);

        return [
            // `line_1` from Banij's own forms; `line1` from a storefront's checkout (contract §5).
            'line' => $this->text($flat['line_1'] ?? null) ?? $this->text($flat['line1'] ?? null) ?? $this->text($flat['detailed_address'] ?? null),
            'city' => $city,
            'state' => $state,
            'postcode' => $flat['postcode'] ?? null,
            'country' => $this->countryCode($this->text($flat['country'] ?? null)),
        ];
    }

    protected function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected function countryCode(?string $country): ?string
    {
        return match (mb_strtolower((string) $country)) {
            '' => null,
            'bangladesh', 'bd' => 'BD',
            default => mb_strlen((string) $country) === 2 ? mb_strtoupper((string) $country) : null,
        };
    }
}
