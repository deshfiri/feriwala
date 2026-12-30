<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\ApplicationFields;
use App\Domain\Account\Data\BusinessSetup;
use App\Domain\Account\Data\StaffEdit;
use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Account\PreferredDomainExtensions;
use App\Domain\Address\Actions\ArchiveSharedAddress;
use App\Domain\Address\Actions\SaveSharedAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use Illuminate\Database\DatabaseManager;

/**
 * Onboarding step 6 (D39): the business or shop name and — optionally — a
 * business mobile, email and address. A business mobile or email left out means
 * the owner's own is used.
 *
 * No domain is asked for (D150). One that an older app or Banij still gives is a
 * preference only: a name and one of the extensions the admin has enabled, for
 * staff to check and buy by hand; nothing is bought here (D9).
 */
class SaveBusinessSetup
{
    public function __construct(
        protected OnboardingApplication $application,
        protected PreferredDomainExtensions $extensions,
        protected SaveSharedAddress $sharedAddresses,
        protected ArchiveSharedAddress $archiveAddress,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  StaffEdit|null  $staff  Banij correcting it on the partner's behalf (D117)
     *
     * @throws OnboardingRefused
     */
    public function handle(BusinessAccount $account, BusinessSetup $setup, ?StaffEdit $staff = null): BusinessAccount
    {
        $domain = $this->domainGiven($setup);

        return $this->database->transaction(function () use ($account, $setup, $domain, $staff): BusinessAccount {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $staff === null ? $this->application->assertEditable($locked) : $this->application->assertStaffEditable($locked);
            $before = ['business_name' => $locked->name, 'preferred_domain' => $locked->preferredDomain(), 'business_address' => $this->application->businessAddress($locked)?->id];

            $email = $setup->businessEmail === null ? null : mb_strtolower(trim($setup->businessEmail));
            $mobileChanged = $setup->businessMobile !== $locked->business_mobile;
            $emailChanged = $email !== $locked->business_email;

            // A mobile or email of the business's own counts once its holder
            // proved it (D113). One Banij enters on the partner's behalf counts
            // as proved by Banij, on record with who and why (D120).
            if ($staff === null && $setup->businessMobile !== null && ! VerifyBusinessContact::mobileProved($locked, $setup->businessMobile)) {
                throw OnboardingRefused::because('business_mobile_unproved', 'mobile_number');
            }

            if ($staff === null && $email !== null && ! VerifyBusinessContact::emailProved($locked, $email)) {
                throw OnboardingRefused::because('business_email_unproved', 'email');
            }

            $owner = $locked->owner ?? throw OnboardingRefused::because('not_onboarding');
            $existingAddress = $this->application->businessAddress($locked);
            $addressRemoved = $setup->address === null && $setup->removeAddress && $existingAddress !== null;
            $addressChanged = $addressRemoved || ($setup->address !== null && $this->addressChanged($existingAddress, $setup->address));

            if ($addressRemoved) {
                $this->archiveAddress->handle($existingAddress);
            }

            if ($setup->address !== null) {
                $this->sharedAddresses->handle(
                    ownerType: AddressOwnerType::BusinessAccount,
                    ownerId: $locked->id,
                    type: ClientAddressType::Business->value,
                    contactName: trim($setup->businessName),
                    contactMobile: $setup->businessMobile ?? (string) $owner->mobile,
                    divisionId: $setup->address['division_id'],
                    districtId: $setup->address['district_id'],
                    upazilaId: $setup->address['upazila_id'],
                    unionId: $setup->address['union_id'],
                    areaId: $setup->address['area_id'] ?? null,
                    detailedAddress: trim($setup->address['detailed_address']),
                    landmark: null,
                    postcode: $setup->address['postcode'],
                    makeDefault: true,
                    existing: $existingAddress,
                );
            }

            // A staff check vouches only for the domain it looked at.
            $domainChanged = $domain !== null && $locked->preferredDomain() !== $domain['name'].$domain['extension'];

            // The partner saving the page answers everything asked of it;
            // Banij's edit answers what it changed (D117, D120).
            $fixed = $staff === null ? ApplicationFields::inSections(['business', 'domain']) : array_keys(array_filter([
                'business_name' => trim($setup->businessName) !== $locked->name,
                'business_mobile' => $mobileChanged,
                'business_email' => $emailChanged,
                'business_address' => $addressChanged,
                'domain' => $domainChanged,
            ]));
            $open = ApplicationFields::afterFixing($locked->correction_sections, $locked->correction_fields, $fixed);

            $locked->forceFill([
                ...($domainChanged ? [
                    'preferred_domain_check_result' => null,
                    'preferred_domain_checked_at' => null,
                    'preferred_domain_checked_by' => null,
                    'preferred_domain_check_note' => null,
                ] : []),
                'name' => trim($setup->businessName),
                'business_mobile' => $setup->businessMobile,
                'business_mobile_verified_at' => match (true) {
                    $setup->businessMobile === null => null,
                    $staff !== null && $mobileChanged => now(),
                    default => $locked->business_mobile_verified_at,
                },
                'business_email' => $email,
                'business_email_verified_at' => match (true) {
                    $email === null => null,
                    $staff !== null && $emailChanged => now(),
                    default => $locked->business_email_verified_at,
                },
                ...($domain === null ? [] : [
                    'preferred_domain_name' => $domain['name'],
                    'preferred_domain_extension' => $domain['extension'],
                ]),
                // Banij's edit leaves the step open while the partner is still
                // asked something on it, so they are taken there (D121).
                'business_setup_completed_at' => $staff !== null && array_intersect($open['sections'] ?? [], ['business', 'domain']) !== []
                    ? $locked->business_setup_completed_at
                    : now(),
                'correction_sections' => $open['sections'],
                'correction_fields' => $open['fields'],
            ])->save();

            $this->audit->handle(new AuditEntry(
                // Banij changed someone's business: what it was, who and why (D117).
                action: $staff === null ? 'onboarding.business_setup_saved' : 'onboarding.business_setup_saved_by_staff',
                actorId: $staff === null ? $owner->id : $staff->by->id,
                before: $staff === null ? null : $before,
                auditableType: BusinessAccount::class,
                auditableId: $locked->id,
                after: [
                    'business_name' => $locked->name,
                    'preferred_domain' => $locked->preferredDomain(),
                    'business_mobile_given' => $setup->businessMobile !== null,
                    'business_email_given' => $setup->businessEmail !== null,
                    'business_address_given' => $setup->address !== null,
                    // Which fields Banij changed, never the mobile or email themselves.
                    ...($staff === null ? [] : ['business_address' => $this->application->businessAddress($locked)?->id, 'changed' => $fixed]),
                ],
                reason: $staff?->reason,
                accountId: $locked->id,
                module: 'account',
                isSensitive: $staff !== null,
            ));

            return $locked;
        });
    }

    /**
     * The domain that came with the setup, checked, or null when none did.
     *
     * @return array{name: string, extension: string}|null
     *
     * @throws OnboardingRefused
     */
    protected function domainGiven(BusinessSetup $setup): ?array
    {
        if ($setup->domainName === null) {
            return null;
        }

        $extension = PreferredDomainExtensions::normalise((string) $setup->domainExtension);

        if ($extension === null || ! $this->extensions->allows($extension)) {
            throw OnboardingRefused::because('extension_not_offered', 'domain_extension');
        }

        $name = mb_strtolower(trim($setup->domainName));

        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $name) !== 1) {
            throw OnboardingRefused::because('domain_name_invalid', 'domain_name');
        }

        return ['name' => $name, 'extension' => $extension];
    }

    /**
     * Whether an address as given differs from the one on record.
     *
     * @param  array{division_id: int, district_id: int, upazila_id: int|null, union_id: int|null, area_id?: int|null, detailed_address: string, postcode: string|null}  $given
     */
    protected function addressChanged(?SharedAddress $existing, array $given): bool
    {
        if ($existing === null) {
            return true;
        }

        return [$existing->division_id, $existing->district_id, $existing->upazila_id, $existing->union_id, $existing->area_id, $existing->detailed_address, $existing->postcode]
            !== [$given['division_id'], $given['district_id'], $given['upazila_id'], $given['union_id'], $given['area_id'] ?? null, trim($given['detailed_address']), $given['postcode']];
    }
}
