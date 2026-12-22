<?php

namespace App\Domain\Address\Queries;

use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\AddressStatus;
use App\Domain\Address\Models\SharedAddress;
use App\Http\Controllers\Supplier\PayoutMethodController;
use App\Support\Search\Search;
use Illuminate\Database\Eloquent\Collection;

/**
 * Self-scoped reads over the shared address book (§31.3).
 *
 * The owner is always a parameter, never resolved from `auth()` in here —
 * the controller resolves the acting `BusinessAccount` or Supplier from its
 * own guard and passes the id down, the same convention
 * {@see PayoutMethodController} already uses.
 */
class SharedAddressesForOwner
{
    /**
     * The owner's addresses, optionally narrowed by what was typed (contact,
     * mobile or address) and by type, and with or without archived ones.
     *
     * @return Collection<int, SharedAddress>
     */
    public function forOwner(AddressOwnerType $ownerType, int $ownerId, ?string $search = null, ?string $type = null, bool $withArchived = true): Collection
    {
        return SharedAddress::query()
            ->where('owner_type', $ownerType->value)
            ->where('owner_id', $ownerId)
            ->when(! $withArchived, fn ($query) => $query->where('status', '!=', AddressStatus::Archived->value))
            ->tap(fn ($query) => Search::in($query, $search, [
                Search::text('shared_addresses.contact_name'),
                Search::phone('shared_addresses.contact_mobile'),
                Search::text('shared_addresses.detailed_address'),
                Search::text('shared_addresses.landmark'),
            ]))
            ->when($type, fn ($query, string $kind) => $query->where('type', $kind))
            ->with(['division', 'district', 'upazila', 'union', 'area'])
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get();
    }

    public function findForOwner(AddressOwnerType $ownerType, int $ownerId, string $publicId): ?SharedAddress
    {
        return SharedAddress::query()
            ->where('owner_type', $ownerType->value)
            ->where('owner_id', $ownerId)
            ->where('public_id', $publicId)
            ->first();
    }
}
