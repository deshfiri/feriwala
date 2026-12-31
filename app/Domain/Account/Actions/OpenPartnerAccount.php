<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\UserStatus;
use App\Domain\Account\Exceptions\StaffLimitReached;
use App\Domain\Account\Models\AccountInvitation;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Referral\Actions\AttachReferrer;
use App\Domain\Referral\Actions\ResolveReferrer;
use App\Domain\Referral\ReferralCode;
use App\Models\User;
use App\Support\Localization\Countries;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opens a Banij account from details already checked (§5.1, §5.2).
 *
 * Opening is not activating. The new account starts at
 * {@see AccountStatus::Registered} and must still verify, choose a package,
 * pay, verify identity, add personal and business details, submit, and be
 * approved by a person before it can trade (§5.1, §44, D39).
 */
class OpenPartnerAccount
{
    public function __construct(
        private AcceptStaffInvitation $acceptStaffInvitation,
        private ReferralCode $referralCodes,
        private ResolveReferrer $resolveReferrer,
        private AttachReferrer $attachReferrer,
    ) {}

    /**
     * @param  array<string, mixed>  $input  `accepted_at` is when the terms were accepted, if not just now
     * @param  string|null  $locale  the language they registered in, where it is known
     */
    public function handle(array $input, ?string $locale): User
    {
        return DB::transaction(function () use ($input, $locale) {
            $referrer = $this->resolveReferrer->handle($input['referral_code'] ?? null);

            $user = User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'mobile' => $input['mobile'],
                'password' => $input['password'],
                'date_of_birth' => $input['date_of_birth'] ?? null,
                'gender' => $input['gender'] ?? null,
                'country' => $input['country'] ?? app(Countries::class)->default(),
                'nationality' => $input['nationality'] ?? null,
                ...($locale === null ? [] : ['locale' => $locale]),
            ]);

            $user->forceFill([
                'identity_status' => UserStatus::Active,
                // Issued at registration so the code is stable for the life of
                // the account; it only becomes usable once the account is active
                // (§25.1), which ResolveReferrer enforces.
                'referral_code' => $this->referralCodes->generate(),
                'referred_by_user_id' => $referrer?->id,
                'terms_accepted_at' => $input['accepted_at'] ?? now(),
                'privacy_accepted_at' => $input['accepted_at'] ?? now(),
            ])->save();

            /*
             * Somebody registering to accept an invitation is joining a business
             * that already exists, so no second one is opened for them (D1, D23).
             *
             * Without this they would leave registration owning an account and
             * therefore holding the one membership D1 allows — and the
             * invitation that brought them here would be unacceptable, refused
             * for a conflict registration itself had just created.
             */
            $invitation = $this->invitationFor($input, $user);

            if ($invitation !== null) {
                try {
                    $this->acceptStaffInvitation->handle($invitation, $user);
                } catch (StaffLimitReached $exception) {
                    // The seat went while they were filling in the form. Said
                    // plainly rather than quietly opening a business of their
                    // own, which is not what they came here to do.
                    throw ValidationException::withMessages([
                        'invitation' => $exception->getMessage(),
                    ]);
                }

                return $user;
            }

            /*
             * Otherwise registering creates two things (D23): the person, and
             * the business they are about to onboard. They are the owner, and
             * the commercial funnel — KYC, package, activation payment — runs
             * against the account rather than against them.
             *
             * Somebody Banij hires as platform staff gets no account, which
             * is why this belongs to registration rather than to User::create.
             */
            $account = BusinessAccount::create([
                'name' => $user->name,
                'owner_id' => $user->id,
                'status' => AccountStatus::Registered,
            ]);

            $account->memberships()->create([
                'user_id' => $user->id,
                'role' => AccountRole::Owner->value,
            ]);

            // The code the owner typed makes the referrer's business this
            // business's direct referrer (D24). ResolveReferrer already
            // admitted only an active business.
            $referrerAccount = $referrer?->ownedAccount;

            if ($referrer !== null && $referrerAccount !== null) {
                $this->attachReferrer->atRegistration($account, $referrerAccount, $referrer->referral_code);
            }

            return $user;
        });
    }

    /**
     * The invitation this registration is answering, if it is answering one.
     *
     * The token is not enough on its own: {@see AccountInvitation::matches()}
     * still has to agree that this is the person it was addressed to, so
     * registering with somebody else's link produces an ordinary new business
     * rather than access to theirs.
     *
     * @param  array<string, mixed>  $input
     */
    private function invitationFor(array $input, User $user): ?AccountInvitation
    {
        $token = $input['invitation'] ?? null;

        if (! is_string($token) || $token === '') {
            return null;
        }

        $invitation = AccountInvitation::query()->where('token', $token)->live()->first();

        return $invitation?->matches($user) === true ? $invitation : null;
    }
}
