<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\ContactVerification\ContactMethod;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\ContactVerification\ManualCheckMethod;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Account\Models\StaffContactVerification;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Supplier\Actions\AdvanceSupplierPastVerification;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Notifications\Account\ContactVerifiedByStaff;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Staff confirm a person's email or mobile on their behalf -- for a
 * Client/Partner owner or a Supplier.
 *
 * Meant for correcting an onboarding lockout (a code that never arrives, a
 * mailbox that filters the link), not for skipping verification casually:
 *
 * - **A reason is mandatory** and recorded, with the actor and time, in both
 *   the audit log (sensitive) and an append-only {@see StaffContactVerification}
 *   row that marks the channel as staff-verified.
 * - **Never overwrites evidence.** A channel already verified -- by the person
 *   or by staff -- is refused, so the original verification stays the record
 *   and there is exactly one event per channel.
 * - **Goes through the funnel, not around it.** After confirming, the account
 *   or Supplier advances only if verification is now genuinely complete under
 *   the current requirement ({@see AdvanceAccountPastVerification},
 *   {@see AdvanceSupplierPastVerification}); nothing is activated here.
 * - **Tells the person.** They are notified which channel was confirmed.
 */
class VerifyContactManually
{
    public const EMAIL = 'email';

    public const MOBILE = 'mobile';

    public function __construct(
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
        protected AdvanceAccountPastVerification $advanceAccount,
        protected AdvanceSupplierPastVerification $advanceSupplier,
        protected ContactVerificationLog $log,
        protected ManagedStorage $storage,
    ) {}

    /**
     * @param  User|Supplier  $identity
     * @param  string  $channel  'email' or 'mobile'
     * @param  ManualCheckMethod|null  $check  how staff checked the person instead of a code
     * @param  UploadedFile|null  $evidence  a screenshot, a signed form: kept encrypted, staff-only
     *
     * @throws InvalidArgumentException
     */
    public function handle(
        User $actor,
        Model $identity,
        string $channel,
        string $reason,
        ?ManualCheckMethod $check = null,
        ?string $remarks = null,
        ?UploadedFile $evidence = null,
    ): void {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required and is recorded against this verification.');
        }

        if (! in_array($channel, [self::EMAIL, self::MOBILE], true)) {
            throw new InvalidArgumentException('Unknown contact channel.');
        }

        $column = $channel === self::EMAIL ? 'email_verified_at' : 'mobile_verified_at';
        $type = $identity instanceof Supplier ? 'supplier' : 'user';

        $stored = $evidence === null ? null : $this->storeEvidence($evidence, $type, $identity);

        $this->database->transaction(function () use ($actor, $identity, $channel, $reason, $column, $type, $check, $remarks, $stored) {
            /** @var User|Supplier $locked */
            $locked = $identity::query()->lockForUpdate()->findOrFail($identity->getKey());

            if ($channel === self::MOBILE && blank($locked->mobile)) {
                throw new InvalidArgumentException('There is no mobile number on file to confirm.');
            }

            if ($locked->{$column} !== null) {
                throw new InvalidArgumentException(__('contact_verification.errors.already_verified_kept'));
            }

            $locked->forceFill([$column => now()])->save();

            StaffContactVerification::query()->create([
                'identity_type' => $type,
                'identity_id' => $locked->getKey(),
                'channel' => $channel,
                'verified_by' => $actor->id,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            $this->log->record($locked, $channel, ContactVerificationEvent::MANUALLY_VERIFIED, [
                'method' => ContactMethod::Manual,
                'check_method' => $check,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'remarks' => $remarks,
                'evidence_disk' => $stored['disk'] ?? null,
                'evidence_path' => $stored['path'] ?? null,
                'evidence_name' => $stored['name'] ?? null,
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'identity.'.$channel.'_verified_by_staff',
                actorId: $actor->id,
                auditableType: $locked::class,
                auditableId: $locked->getKey(),
                before: [$column => null],
                after: [
                    $column => $locked->{$column}?->toIso8601String(),
                    'verified_by' => 'staff',
                    'method' => ContactMethod::Manual->value,
                    'check_method' => $check?->value,
                    'evidence' => $stored !== null,
                ],
                reason: $reason,
                module: $type === 'supplier' ? 'supplier' : 'account',
                isSensitive: true,
            ));

            if ($locked instanceof Supplier) {
                $this->advanceSupplier->handle($locked);
            } elseif ($locked->businessAccount !== null) {
                $this->advanceAccount->handle($locked->businessAccount, 'Verification completed by staff.');
            }
        });

        $identity->refresh()->notify(new ContactVerifiedByStaff($channel));
    }

    /**
     * Evidence is stored like a KYC document: on the private disk, under a
     * random name, encrypted.
     *
     * @param  User|Supplier  $identity
     * @return array{disk: string, path: string, name: string}
     */
    protected function storeEvidence(UploadedFile $file, string $type, Model $identity): array
    {
        $path = sprintf('contact-verification/%s/%s/%s', $type, $identity->getKey(), bin2hex(random_bytes(16)));

        $this->storage->diskForLocal('kyc')->put($path, encrypt((string) file_get_contents($file->getRealPath())));

        return [
            'disk' => $this->storage->diskNameForLocal('kyc'),
            'path' => $path,
            'name' => mb_substr($file->getClientOriginalName(), 0, 200),
        ];
    }
}
