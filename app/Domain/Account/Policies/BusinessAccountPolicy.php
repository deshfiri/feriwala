<?php

namespace App\Domain\Account\Policies;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Models\BusinessAccount;
use App\Models\User;

/**
 * Who may look at business accounts, and who may decide on them (§32, D23).
 *
 * Seeing the approval queue and approving from it are separate permissions. A
 * support agent should be able to answer "where has my application got to"
 * without being able to let anyone onto the platform.
 *
 * The subject is the account; the actor is a person. "Their own" therefore means
 * an account they are a member of — an owner must not approve their own
 * business, and neither must a staff member they invited.
 */
class BusinessAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can($this->permission(PermissionAction::View));
    }

    public function view(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return true;
        }

        return $user->can($this->permission(PermissionAction::View));
    }

    /**
     * Reading the administrator's view of an account (§7.2, §32).
     *
     * Deliberately **not** {@see view()}. That one lets a member see their own
     * account, which is right for a screen written for them; an administrative
     * screen is written for somebody else and carries internal reasons,
     * staff-only notes and reviewer metadata beside the facts. §7.2 forbids that
     * material reaching the applicant, and a policy that admits members would
     * hand it to them through their own account's URL.
     *
     * So membership is a refusal here rather than a grant, exactly as it is for
     * approving one's own activation.
     */
    public function viewDossier(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::View));
    }

    /**
     * Approving an activation is the moment a business gains the run of the
     * platform (§5.1, §44), so it is its own permission — and never one's own.
     */
    public function approveActivation(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Approve));
    }

    /**
     * Sending an applicant back for corrections sits with approval.
     *
     * A reviewer who can let someone in should be able to ask them to fix a
     * document first — the alternative is a queue whose only options are yes or
     * escalate, which produces approvals that should not have happened.
     */
    public function requestKycResubmission(User $user, BusinessAccount $account): bool
    {
        return $this->approveActivation($user, $account);
    }

    /**
     * Declining an applicant at the activation gate (§5.3).
     *
     * Scoped to the approval queue, and kept on `account.reject` because that
     * is what it is: a decision about someone who has never traded. Suspending
     * a business that **is** trading is a different and larger power — see
     * {@see suspendTrading()} — and must not ride on the queue's permission.
     */
    public function suspend(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Reject));
    }

    /**
     * Stopping a business that is already trading (§5.3).
     *
     * Its own permission, `account.suspend`, because the consequences are not
     * the queue's: the business stops selling, its invited staff lose the ERP,
     * and its websites stop taking orders. Whoever works the approval queue
     * should not thereby be able to halt a live business.
     *
     * Sensitive, so the §32.2 escalation applies on top of holding it.
     */
    public function suspendTrading(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Suspend));
    }

    /**
     * Restricting single features of a trading business, and changing or
     * ending those restrictions (D137). Never one's own account.
     */
    public function restrictFeatures(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Restrict));
    }

    /**
     * Lifting a suspension (§5.3).
     *
     * Separately grantable from `account.suspend` so a narrow role can be
     * given neither — but the default roles hold both, because a role that can
     * stop a business and not restart it turns a reversible decision into a
     * permanent one in practice, which is what §5.3 and D18 keep apart.
     */
    public function reactivate(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Reactivate));
    }

    /**
     * Closing a partner's account (D148). Never one's own business.
     */
    public function close(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Deactivate));
    }

    /**
     * Opening a closed one again (D148): its own permission, so a role may be
     * given the closing without the undoing. The default roles hold both.
     */
    public function reopen(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Reopen));
    }

    /**
     * Opening an account on someone's behalf.
     */
    public function create(User $user): bool
    {
        return $user->can($this->permission(PermissionAction::Create));
    }

    /**
     * Changing an account's non-immutable details and managing its
     * password-setup invitation. Never one's own business: staff do not
     * administer an account they belong to.
     */
    public function manageIdentity(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Edit));
    }

    /**
     * Manually confirming the owner's email or mobile.
     */
    public function verifyContact(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::Verify));
    }

    /**
     * Verifying one channel of the owner's contact by hand, or resetting it.
     * Mobile and email are separate permissions; `account.verify` still counts.
     */
    public function verifyContactChannel(User $user, BusinessAccount $account, string $channel): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        $action = $channel === 'email' ? PermissionAction::VerifyEmail : PermissionAction::VerifyMobile;

        return $user->can($this->permission($action)) || $user->can($this->permission(PermissionAction::Verify));
    }

    public function sendVerificationCode(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::SendVerificationCode));
    }

    /**
     * Completing an account's onboarding by hand and activating it.
     *
     * It does three jobs that each have their own permission elsewhere:
     * deciding an activation, confirming a contact on someone's behalf, and
     * (by waiver) standing in for a payment. So it asks for the first two
     * together rather than minting a looser third door to the same room.
     */
    public function completeManually(User $user, BusinessAccount $account): bool
    {
        return $this->approveActivation($user, $account)
            && $this->verifyContact($user, $account);
    }

    /**
     * Waiving the activation payment of an account still being set up (D109).
     *
     * Standing in for a payment is part of deciding an activation, so it asks
     * for that authority rather than a new, looser permission.
     */
    public function waiveActivationPayment(User $user, BusinessAccount $account): bool
    {
        return $this->approveActivation($user, $account);
    }

    /**
     * Putting a KYC document on the business's round on its behalf.
     *
     * The KYC edit permission, and never one's own business: staff must not
     * supply evidence for an account they belong to.
     */
    public function uploadKycDocument(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can(PermissionCatalogue::name(PermissionModule::Kyc, PermissionAction::Edit));
    }

    /**
     * Uploading KYC documents *and* approving the round in the same act, from
     * the original document in front of staff.
     *
     * Both halves are checked: it is an upload, so `kyc.edit`, and it is a
     * decision, so `kyc.approve`. Nobody does it to their own account.
     */
    public function verifyKycOnTheSpot(User $user, BusinessAccount $account): bool
    {
        return $this->uploadKycDocument($user, $account)
            && $user->can(PermissionCatalogue::name(PermissionModule::Kyc, PermissionAction::Approve));
    }

    /**
     * Opening a business's own dashboard as its owner.
     *
     * This shows an administrator everything the owner sees, including what
     * §7.2 keeps from the applicant's reviewer and the other way round, so it
     * rides on the sensitive-data permission rather than on `view`. Never one's
     * own business, which would be a way of acting as a member of it.
     */
    public function openDashboard(User $user, BusinessAccount $account): bool
    {
        if ($user->belongsToAccount($account)) {
            return false;
        }

        return $user->can($this->permission(PermissionAction::ViewSensitiveData));
    }

    protected function permission(PermissionAction $action): string
    {
        return PermissionCatalogue::name(PermissionModule::Account, $action);
    }
}
