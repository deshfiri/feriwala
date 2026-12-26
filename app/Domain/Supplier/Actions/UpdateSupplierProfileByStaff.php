<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\Models\ContactVerificationEvent;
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
 * - The sign-in email stays as it was: it is the account's identity and is
 *   locked in the database.
 * - A changed mobile number is a new number: its verification is cleared and
 *   the Supplier verifies the new one. The history records the change.
 * - Every changed field is audited with its old and new value, except the
 *   ID number, which is recorded only as having changed.
 */
class UpdateSupplierProfileByStaff
{
    public function __construct(
        protected SupplierProfile $profile,
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
        protected ContactVerificationLog $log,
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
        $input = $this->profile->normalise([...$input, 'email' => $supplier->email]);

        // The form never shows the ID number; left empty, it is kept as it is.
        if (($input['identity_document_number'] ?? null) === null && $supplier->identity_document_number !== null) {
            $input['identity_document_number'] = $supplier->identity_document_number;
        }

        $rules = Arr::except($this->profile->rules($supplier), $kept);
        $validated = validator($input, [...$rules, 'reason' => ['required', 'string', 'max:1000']], $this->profile->messages())->validate();

        $changes = collect($this->profile->columns($validated))
            ->except('email')
            ->filter(fn ($value, $key) => $supplier->getAttribute($key) !== $value)
            ->all();

        if ($changes === []) {
            return $supplier;
        }

        $this->database->transaction(function () use ($actor, $supplier, $changes, $validated) {
            /** @var Supplier $locked */
            $locked = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            $before = collect($changes)->keys()->mapWithKeys(fn ($key) => [$key => $locked->getAttribute($key)])->all();
            $mobileChanged = array_key_exists('mobile', $changes);
            $wasVerified = $locked->mobile_verified_at !== null;

            $locked->fill($changes);

            if ($mobileChanged) {
                $locked->mobile_verified_at = null;
            }

            $locked->save();

            if ($mobileChanged) {
                $this->log->record($locked, 'mobile', ContactVerificationEvent::CONTACT_CHANGED, [
                    'actor_id' => $actor->id,
                    'reason' => $validated['reason'],
                    'contact' => (string) $locked->mobile,
                ]);
            }

            $hide = fn (array $values) => array_key_exists('identity_document_number', $values)
                ? [...$values, 'identity_document_number' => '(changed)']
                : $values;

            $this->audit->handle(new AuditEntry(
                action: 'supplier.profile_updated_by_staff',
                actorId: $actor->id,
                auditableType: Supplier::class,
                auditableId: $locked->id,
                before: $hide($before) + ($mobileChanged ? ['mobile_verified' => $wasVerified] : []),
                after: $hide($changes) + ($mobileChanged ? ['mobile_verified' => false] : []),
                reason: (string) $validated['reason'],
                module: 'supplier',
                isSensitive: true,
            ));

            $supplier->setRawAttributes($locked->getAttributes(), sync: true);
        });

        return $supplier;
    }
}
