<?php

namespace App\Domain\Supplier\Policies;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Kyc\Policies\KycSubmissionPolicy;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;

/**
 * Who among staff may see and decide on Supplier applications (D25, P13-1).
 *
 * Nothing here authorizes a Supplier's own access to its own record — a
 * Supplier is never a `User` and this policy is never asked about one. Self
 * access is a query-scoping concern in the Supplier-guarded controllers
 * (§31.3-equivalent), not a Gate check.
 */
class SupplierPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can($this->permission(PermissionAction::View));
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::View));
    }

    /**
     * Approving or rejecting a KYC round — the two outcomes of one decision,
     * exactly as {@see KycSubmissionPolicy::review()}
     * covers both with one permission.
     */
    public function decide(User $user): bool
    {
        return $user->can($this->permission(PermissionAction::Approve));
    }

    public function suspend(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::Suspend));
    }

    public function reactivate(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::Suspend));
    }

    /** Restricting single features of a vendor, and changing or ending them (D137). */
    public function restrictFeatures(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::Restrict));
    }

    /**
     * Putting a KYC document on a Supplier's round on its behalf.
     *
     * Rides on `supplier.kyc.review`: whoever may judge the evidence may also
     * supply it, which is what an administrator onboarding a Supplier over the
     * phone is doing.
     */
    public function uploadKycDocument(User $user, Supplier $supplier): bool
    {
        return $user->can(PermissionCatalogue::name(PermissionModule::SupplierKyc, PermissionAction::Review));
    }

    /**
     * Opening a Supplier's own portal as that Supplier.
     *
     * The same permission as opening a business's dashboard
     * (`account.view_sensitive_data`): both show staff exactly what the account
     * holder sees, payout and wallet figures included, so one grant governs
     * both rather than a second near-duplicate verb appearing for Suppliers.
     */
    public function openDashboard(User $user, Supplier $supplier): bool
    {
        return $user->can(PermissionCatalogue::name(PermissionModule::Account, PermissionAction::ViewSensitiveData));
    }

    /**
     * Opening a Supplier account on a Supplier's behalf.
     */
    public function create(User $user): bool
    {
        return $user->can($this->permission(PermissionAction::Create));
    }

    /**
     * Changing a Supplier's non-immutable profile and managing their
     * password-setup invitation.
     */
    public function update(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::Edit));
    }

    /**
     * Manually confirming a Supplier's email or mobile.
     */
    public function verify(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::Verify));
    }

    /**
     * Refusing an application. Its own permission now; whoever could decide
     * Suppliers before still can, so no role loses what it had.
     */
    public function reject(User $user): bool
    {
        return $user->can($this->permission(PermissionAction::Reject)) || $this->decide($user);
    }

    /**
     * Setting the password, requiring a change at next sign-in, set-password links.
     */
    public function manageCredentials(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::ManageCredentials));
    }

    public function sendVerificationCode(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::SendVerificationCode));
    }

    /**
     * Verifying one channel by hand, or resetting it. Mobile and email are
     * separate permissions; the older all-in-one `supplier.verify` still counts.
     */
    public function verifyChannel(User $user, Supplier $supplier, string $channel): bool
    {
        $action = $channel === 'email' ? PermissionAction::VerifyEmail : PermissionAction::VerifyMobile;

        return $user->can($this->permission($action)) || $this->verify($user, $supplier);
    }

    /**
     * Closing the account (D148).
     */
    public function deactivate(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::Deactivate));
    }

    /**
     * Opening a closed one again (D148).
     */
    public function reopen(User $user, Supplier $supplier): bool
    {
        return $user->can($this->permission(PermissionAction::Reopen));
    }

    protected function permission(PermissionAction $action): string
    {
        return PermissionCatalogue::name(PermissionModule::Supplier, $action);
    }
}
