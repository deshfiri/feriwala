<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Account\ContactVerification\ChangedContact;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\SupplierProfile;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Staff correcting a Supplier's personal and business details.
 *
 * - A changed sign-in email or mobile is a new one (D163): its verification is
 *   cleared, and the Supplier verifies it, the address by the link sent to it
 *   and the number by a code, unless staff verify it by hand. The history
 *   records the change.
 * - Every changed field is audited with its old and new value, except the
 *   ID number, which is recorded only as having changed.
 */
class UpdateSupplierProfileByStaff
{
    public function __construct(
        protected SupplierProfile $profile,
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
        protected ChangedContact $changedContact,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $kept  Fields the form did not send: kept exactly
     *                              as they are on record, so neither checked
     *                              nor changed.
     *
     * @throws ValidationException
     */
    public function handle(User $actor, Supplier $supplier, array $input, array $kept = []): Supplier
    {
        $input = $this->profile->normalise($input);

        // The form never shows the ID number; left empty, it is kept as it is.
        if (($input['identity_document_number'] ?? null) === null && $supplier->identity_document_number !== null) {
            $input['identity_document_number'] = $supplier->identity_document_number;
        }

        $rules = Arr::except($this->profile->rules($supplier), $kept);
        $validated = validator($input, [...$rules, 'reason' => ['required', 'string', 'max:1000']], $this->profile->messages())->validate();

        $changes = collect($this->profile->columns($validated))
            ->filter(fn ($value, $key) => $supplier->getAttribute($key) !== $value)
            ->all();

        if ($changes === []) {
            return $supplier;
        }

        $this->database->transaction(function () use ($actor, $supplier, $changes, $validated) {
            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            $before = collect($changes)->keys()->mapWithKeys(fn ($key) => [$key => $locked->getAttribute($key)])->all();
            $changedContacts = array_values(array_intersect(['email', 'mobile'], array_keys($changes)));
            $wasVerified = [];

            $locked->fill($changes);

            foreach ($changedContacts as $channel) {
                $wasVerified[$channel.'_verified'] = $locked->{$channel.'_verified_at'} !== null;
                $locked->{$channel.'_verified_at'} = null;
            }

            $locked->save();

            foreach ($changedContacts as $channel) {
                $this->changedContact->record($locked, $channel, $actor, (string) $validated['reason']);
            }

            $hide = fn (array $values) => array_key_exists('identity_document_number', $values)
                ? [...$values, 'identity_document_number' => '(changed)']
                : $values;

            $this->audit->handle(new AuditEntry(
                action: 'supplier.profile_updated_by_staff',
                actorId: $actor->id,
                auditableType: Supplier::class,
                auditableId: $locked->id,
                before: $hide($before) + $wasVerified,
                after: $hide($changes) + array_map(fn () => false, $wasVerified),
                reason: (string) $validated['reason'],
                module: 'supplier',
                isSensitive: true,
            ));

            $supplier->setRawAttributes($locked->getAttributes(), sync: true);
        });

        return $supplier;
    }
}
