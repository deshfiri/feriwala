<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\SupplierPlaces;
use App\Domain\Supplier\SupplierProfile;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * A Supplier keeping its own details up to date (D165): the contact person,
 * another mobile, the home address, and what the business is reached on. Only
 * the fields sent are checked and changed, by the same rules staff's edit
 * applies ({@see SupplierProfile}), and every change is recorded.
 *
 * The sign-in email and mobile, the business name and what its KYC proved are
 * not among them: sent here, they change nothing.
 */
class UpdateOwnSupplierProfile
{
    public function __construct(
        protected SupplierProfile $profile,
        protected SupplierPlaces $places,
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input  the fields, and addresses as `{block}_place`
     * @param  User|null  $visitor  the administrator making it from the Supplier's panel, if any
     *
     * @throws ValidationException
     */
    public function handle(Supplier $supplier, array $input, ?User $visitor = null): void
    {
        $blocks = array_keys(SupplierPlaces::BLOCKS);
        $fields = array_values(array_diff(
            array_intersect(SupplierProfile::OWN_FIELDS, array_keys($input)),
            $blocks,
        ));

        // The sign-in ones go along to be compared with, never to be changed.
        $values = $this->profile->normalise([
            ...Arr::only($input, [...$fields, ...array_values(SupplierProfile::PHONES)]),
            'mobile' => $supplier->mobile,
            'email' => $supplier->email,
            'country_code' => $supplier->country_code ?? 'BD',
        ]);

        $validated = validator($values, Arr::only($this->profile->rules($supplier), $fields), $this->profile->messages())->validate();

        // The business address is asked for only when there is none yet; an
        // older text address stays until a Banij one replaces it (D128).
        $required = array_key_exists('business_address_place', $input) && blank($supplier->business_address) ? ['business_address'] : [];
        $places = $this->places->read($input, $required);

        $this->database->transaction(function () use ($supplier, $validated, $places, $visitor): void {
            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);
            $was = $locked->getAttributes();

            $locked->fill($validated);
            $locked->fill($this->places->save($locked, $places));

            $changes = $locked->getDirty();

            if ($changes === []) {
                return;
            }

            $locked->save();

            $this->audit->handle(new AuditEntry(
                action: 'supplier.profile_updated',
                actorId: $visitor?->id,
                actorType: $visitor === null ? 'supplier' : 'user',
                actorLabel: $visitor === null ? $locked->business_name : null,
                auditableType: Supplier::class,
                auditableId: $locked->id,
                before: array_intersect_key($was, $changes),
                after: $changes,
                module: 'supplier',
            ));

            $supplier->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }
}
