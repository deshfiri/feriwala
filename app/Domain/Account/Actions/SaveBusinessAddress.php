<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Address\Actions\SaveSharedAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An active partner's business address, or the owner's home, in the Banij
 * format (D130, D133): the same address book entry the application wrote while
 * the account was being set up, changed in place of a copy, and recorded. Staff
 * give a reason; the partner changing their own gives none (D165). An address
 * given as it already stands changes nothing.
 */
class SaveBusinessAddress
{
    public function __construct(
        protected OnboardingApplication $application,
        protected SaveSharedAddress $save,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  string|null  $reason  staff's; null when the partner changes their own
     * @param  array{division_id: int, district_id: int, upazila_id: int|null, union_id: int|null, area_id?: int|null, detailed_address: string, postcode: string|null}  $place
     * @return bool whether the address changed
     */
    public function handle(User $actor, BusinessAccount $account, array $place, ?string $reason, ClientAddressType $type = ClientAddressType::Business): bool
    {
        return DB::transaction(function () use ($actor, $account, $place, $reason, $type): bool {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->lockForUpdate()->findOrFail($account->id);
            // The owner's home, or the business's own address (D133).
            $existing = $type === ClientAddressType::Residential
                ? $this->application->residentialAddress($locked)
                : $this->application->businessAddress($locked);

            // A postcode left out is the area's own, filled in on saving.
            $given = [$place['division_id'], $place['district_id'], $place['upazila_id'], $place['union_id'], $place['area_id'] ?? null, trim($place['detailed_address']), $place['postcode'] ?? $existing?->postcode];

            if ($existing !== null && [$existing->division_id, $existing->district_id, $existing->upazila_id, $existing->union_id, $existing->area_id, $existing->detailed_address, $existing->postcode] === $given) {
                return false;
            }

            $owner = $locked->owner;
            $address = $this->save->handle(
                ownerType: AddressOwnerType::BusinessAccount,
                ownerId: $locked->id,
                type: $type->value,
                contactName: $type === ClientAddressType::Residential ? (string) ($owner->name ?? $locked->name) : $locked->name,
                contactMobile: (string) ($locked->business_mobile ?? $owner?->mobile),
                divisionId: $place['division_id'],
                districtId: $place['district_id'],
                upazilaId: $place['upazila_id'],
                unionId: $place['union_id'],
                detailedAddress: trim($place['detailed_address']),
                landmark: null,
                postcode: $place['postcode'],
                makeDefault: true,
                existing: $existing,
                areaId: $place['area_id'] ?? null,
            );

            $this->audit->handle(new AuditEntry(
                action: ($type === ClientAddressType::Residential ? 'account.home_address_updated' : 'account.business_address_updated').($reason === null ? '' : '_by_staff'),
                actorId: $actor->id,
                auditableType: BusinessAccount::class,
                auditableId: $locked->id,
                before: [$type->value.'_address' => $existing?->lines()],
                after: [$type->value.'_address' => $address->lines()],
                reason: $reason,
                accountId: $locked->id,
                module: 'account',
            ));

            return true;
        });
    }
}
