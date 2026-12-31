<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Account\Actions\ManagePasswordSetup;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierDraft;
use App\Domain\Supplier\SupplierProfile;
use App\Models\User;
use App\Notifications\Supplier\SupplierAccountCreated;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Opens a Supplier account on someone's behalf. Suppliers cannot register
 * themselves; this is the only way an account comes to exist.
 *
 * Goes through {@see RegisterSupplier} -- the same E.164 mobile handling,
 * uniqueness and status history -- on the Supplier guard's own table, never
 * the Client/Partner one. The account starts "pending contact verification":
 * nothing here verifies a contact, passes KYC or activates anything. Its KYC
 * round is opened at once, so the batch it will be asked against is fixed now.
 *
 * The first password is either
 * - set by staff (typed, or generated in the browser and handed over in
 *   person), optionally to be changed at first sign-in; it is hashed at once
 *   and never written to a log, an audit entry, an email or an SMS; or
 * - left to the Supplier, through a set-password link ({@see ManagePasswordSetup}).
 */
class CreateManagedSupplier
{
    public const PASSWORD_SET = 'set';

    public const PASSWORD_LINK = 'link';

    public function __construct(
        protected RegisterSupplier $register,
        protected ManagePasswordSetup $passwordSetup,
        protected RecordAuditLog $audit,
        protected SupplierProfile $profile,
        protected DatabaseManager $database,
        protected OpenSupplierKycRound $rounds,
    ) {}

    /**
     * @param  array<string, mixed>  $input  the profile ({@see SupplierProfile::FIELDS}), phone countries, password_mode, password(+_confirmation), must_change_password, reason
     *
     * @throws ValidationException
     */
    public function handle(User $actor, array $input, ?SupplierDraft $draft = null): Supplier
    {
        $input = $this->profile->normalise($input);
        $input['password_mode'] ??= self::PASSWORD_LINK;
        $input['country_code'] ??= 'BD';

        $validated = validator($input, [
            ...$this->profile->rules(),
            'password_mode' => ['required', Rule::in([self::PASSWORD_SET, self::PASSWORD_LINK])],
            'password' => ['exclude_unless:password_mode,'.self::PASSWORD_SET, 'required', 'string', 'confirmed', Password::defaults()],
            'must_change_password' => ['boolean'],
            'reason' => ['required', 'string', 'max:1000'],
        ], $this->profile->messages())->validate();

        $setsPassword = $validated['password_mode'] === self::PASSWORD_SET;
        $secret = $setsPassword ? (string) $validated['password'] : Str::password(40);

        $supplier = $this->database->transaction(function () use ($actor, $validated, $secret, $setsPassword, $draft) {
            $supplier = $this->register->handle([
                ...$this->profile->columns($validated),
                'password' => $secret,
                'password_confirmation' => $secret,
            ]);

            $supplier->forceFill([
                'created_by' => $actor->id,
                // A password staff know is one the Supplier should replace.
                'must_change_password' => $setsPassword && (bool) ($validated['must_change_password'] ?? true),
            ])->save();

            $this->audit->handle(new AuditEntry(
                action: 'supplier.created_by_staff',
                actorId: $actor->id,
                auditableType: Supplier::class,
                auditableId: $supplier->id,
                after: [
                    'business_name' => $supplier->business_name,
                    'business_type' => $supplier->business_type,
                    'status' => $supplier->status->value,
                    // How the first password was handled; never the password.
                    'sign_in_setup' => $setsPassword ? 'set_by_staff' : 'setup_link',
                    'must_change_password' => $supplier->must_change_password,
                    'from_draft' => $draft?->public_id,
                ],
                reason: (string) $validated['reason'],
                module: 'supplier',
                isSensitive: true,
            ));

            $draft?->delete();

            return $supplier;
        });

        if ($setsPassword) {
            $supplier->notify((new SupplierAccountCreated)->locale($supplier->locale));
        } else {
            $this->passwordSetup->issue($supplier, ManagePasswordSetup::SUPPLIERS, $actor, 'Account registered by staff: '.$validated['reason']);
        }

        $this->openKycRound($supplier);

        return $supplier;
    }

    /**
     * The Supplier's KYC round, opened now so it is pinned to the batch that
     * applies to them (the default Supplier KYC, or one aimed at their business
     * type or country) from the moment the account exists. A batch that cannot
     * be given is reported, never a reason to lose the account just created:
     * the round is pinned when it is next opened instead.
     */
    protected function openKycRound(Supplier $supplier): void
    {
        try {
            $this->rounds->handle($supplier);
        } catch (InvalidArgumentException|InvalidKycBatch $exception) {
            report($exception);
        }
    }
}
