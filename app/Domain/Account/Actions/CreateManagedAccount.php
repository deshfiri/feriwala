<?php

namespace App\Domain\Account\Actions;

use App\Concerns\PasswordValidationRules;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Referral\Actions\AttachReferrer;
use App\Domain\Referral\Actions\ResolveReferrer;
use App\Domain\Referral\ReferralCode;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Opens a Client/Partner account on someone's behalf (staff-created).
 *
 * Creates exactly what self-registration creates -- the person, the business
 * they own, the owner membership, and the referrer attachment -- through the
 * same models and actions, so nothing downstream can tell the two apart except
 * the audit trail. The business starts at {@see AccountStatus::Registered} and
 * walks the same onboarding funnel; staff then verify and activate it through
 * the existing, separately-audited actions.
 *
 * **The owner normally chooses their own password.** The identity is created
 * with a random secret nobody sees, and the owner receives a password-setup
 * link ({@see ManagePasswordSetup}). When staff choose `password_mode=set`
 * instead, the password they hand over is set through the same audited path
 * as a later reset ({@see SetPasswordByStaff}) and no link is sent. Either way
 * the password is only ever stored hashed, and never logged or shown back.
 *
 * Email and mobile start unverified -- opening an account is not evidence the
 * person owns them.
 */
class CreateManagedAccount
{
    use PasswordValidationRules;

    public function __construct(
        protected DatabaseManager $database,
        protected ReferralCode $referralCodes,
        protected ResolveReferrer $resolveReferrer,
        protected AttachReferrer $attachReferrer,
        protected ManagePasswordSetup $passwordSetup,
        protected SetPasswordByStaff $setPassword,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input  name, business_name, email, mobile, reason; optionally mobile_country, country, referral_code, password_mode (link|set), password, password_confirmation
     *
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): BusinessAccount
    {
        $data = validator($input, [
            'name' => ['required', 'string', 'max:255'],
            'business_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'mobile' => ['required', 'string', 'max:20', Rule::unique(User::class, 'mobile')],
            'mobile_country' => ['nullable', 'string', 'size:2', Rule::in(array_keys(app(InternationalMobile::class)->codes()))],
            'country' => ['nullable', Rule::in(app(Countries::class)->codes())],
            'referral_code' => ['nullable', 'string', 'max:16'],
            'reason' => ['required', 'string', 'max:1000'],
            'password_mode' => ['nullable', Rule::in(['link', 'set'])],
            'password' => ['exclude_unless:password_mode,set', ...$this->passwordRules()],
        ])->validate();

        $password = ($data['password_mode'] ?? 'link') === 'set' ? (string) $data['password'] : null;

        $data['mobile'] = app(InternationalMobile::class)->read(
            $data['mobile'],
            $data['mobile_country'] ?? null,
            $data['country'] ?? app(Countries::class)->default(),
        ) ?? throw ValidationException::withMessages(['mobile' => __('onboarding.refused.mobile_invalid')]);

        if (User::query()->where('mobile', $data['mobile'])->exists()) {
            throw ValidationException::withMessages(['mobile' => __('validation.unique', ['attribute' => 'mobile'])]);
        }

        $account = $this->database->transaction(function () use ($actor, $data, $password) {
            $referrer = $this->resolveReferrer->handle($data['referral_code'] ?? null);

            if (filled($data['referral_code'] ?? null) && $referrer === null) {
                throw ValidationException::withMessages([
                    'referral_code' => 'That partner code does not belong to an active account.',
                ]);
            }

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'mobile' => $data['mobile'],
                // A secret nobody sees; the owner sets their own below.
                'password' => Str::password(40),
                'country' => $data['country'] ?? app(Countries::class)->default(),
            ]);

            $user->forceFill([
                'identity_status' => UserStatus::Active,
                'referral_code' => $this->referralCodes->generate(),
                'referred_by_user_id' => $referrer?->id,
            ])->save();

            $account = BusinessAccount::create([
                'name' => $data['business_name'],
                'owner_id' => $user->id,
                'status' => AccountStatus::Registered,
            ]);

            $account->memberships()->create([
                'user_id' => $user->id,
                'role' => AccountRole::Owner->value,
            ]);

            $referrerAccount = $referrer?->ownedAccount;

            if ($referrer !== null && $referrerAccount !== null) {
                $this->attachReferrer->atRegistration($account, $referrerAccount, $referrer->referral_code);
            }

            $this->audit->handle(new AuditEntry(
                action: 'account.created_by_staff',
                actorId: $actor->id,
                auditableType: BusinessAccount::class,
                auditableId: $account->id,
                accountId: $account->id,
                after: [
                    'name' => $account->name,
                    'status' => $account->status->value,
                    'owner' => $user->public_id ?? $user->id,
                    // How the first password is chosen; never the password.
                    'sign_in_setup' => $password === null ? 'setup_link' : 'set_by_staff',
                ],
                reason: $data['reason'],
                module: 'account',
                isSensitive: true,
            ));

            if ($password !== null) {
                $this->setPassword->handle($user, $password, $actor, 'Account registered by staff: '.$data['reason']);
            }

            return $account;
        });

        if ($password !== null) {
            return $account;
        }

        $this->passwordSetup->issue($account->owner()->firstOrFail(), ManagePasswordSetup::USERS, $actor, 'Account registered by staff: '.$data['reason']);

        return $account;
    }
}
