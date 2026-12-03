<?php

namespace App\Domain\Risk\Queries;

use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Models\RiskListEntry;
use Illuminate\Support\Collection;

/**
 * What the blacklist and whitelist say about an order (D47).
 *
 * Banij's own list counts everywhere, a Partner's only in their shops. The
 * customer's number is the strongest word: a trusted number is not blocked for
 * sharing somebody's internet address. A block beats a trust on the same thing.
 */
class RiskLists
{
    public function verdict(?int $accountId, ?string $mobileHash, ?string $ipHash, ?string $deviceHash): ?RiskListEffect
    {
        $wanted = array_filter([
            RiskListKind::Mobile->value => $mobileHash,
            RiskListKind::Ip->value => $ipHash,
            RiskListKind::Device->value => $deviceHash,
        ]);

        if ($wanted === []) {
            return null;
        }

        /** @var Collection<int, RiskListEntry> $entries */
        $entries = RiskListEntry::query()
            ->inForce()
            ->whereIn('value_hash', array_values($wanted))
            ->where(fn ($query) => $query->whereNull('business_account_id')
                ->when($accountId !== null, fn ($mine) => $mine->orWhere('business_account_id', $accountId)))
            ->get()
            ->filter(fn (RiskListEntry $entry) => ($wanted[$entry->kind->value] ?? null) === $entry->value_hash);

        $says = fn (bool $mobile, RiskListEffect $effect) => $entries->contains(
            fn (RiskListEntry $entry) => ($entry->kind === RiskListKind::Mobile) === $mobile && $entry->effect === $effect,
        );

        return match (true) {
            $says(true, RiskListEffect::Block) => RiskListEffect::Block,
            $says(true, RiskListEffect::Allow) => RiskListEffect::Allow,
            $says(false, RiskListEffect::Block) => RiskListEffect::Block,
            $says(false, RiskListEffect::Allow) => RiskListEffect::Allow,
            default => null,
        };
    }

    /** The entry for one number on one list: Banij's, or a Partner's. */
    public function mobileEntry(?int $accountId, ?string $mobileHash): ?RiskListEntry
    {
        if ($mobileHash === null) {
            return null;
        }

        /** @var RiskListEntry|null $entry */
        $entry = RiskListEntry::query()
            ->inForce()
            ->where('kind', RiskListKind::Mobile)
            ->where('value_hash', $mobileHash)
            ->where('business_account_id', $accountId)
            ->first();

        return $entry;
    }
}
