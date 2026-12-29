<?php

namespace App\Domain\Account\Enums;

use App\Support\StateMachine\TransitionableState;
use App\Support\Status\HasTranslatedLabel;

/**
 * The twenty-two account statuses from requirements.txt §5.3.
 *
 * These are **states of one account**, not account types (§5, §44). Banij has
 * a single account structure: there is no customer account, no partner account,
 * and no conversion between them. Everything that looks like a "type" is either
 * a status here, a package entitlement, or a role.
 *
 * The transition map encodes the activation funnel — since D39: register,
 * verify, choose a package, pay, submit KYC, be verified, be approved — plus the
 * ways an active account can be restricted and restored. The earlier order (KYC
 * before the package) is kept alongside, so an account already part-way through
 * it finishes where it is. Anything not listed is refused, which is what stops an
 * account reaching Active without KYC approval.
 */
enum AccountStatus: string implements TransitionableState
{
    use HasTranslatedLabel;

    // Registration and verification
    case Registered = 'registered';
    case MobileVerificationPending = 'mobile_verification_pending';
    case EmailVerificationPending = 'email_verification_pending';

    // KYC (§7)
    case KycPending = 'kyc_pending';
    case KycSubmitted = 'kyc_submitted';
    case KycUnderReview = 'kyc_under_review';
    case KycResubmissionRequired = 'kyc_resubmission_required';
    case KycApproved = 'kyc_approved';
    case KycRejected = 'kyc_rejected';

    // Package and payment (§8, §9)
    case PackageSelectionPending = 'package_selection_pending';
    case PaymentPending = 'payment_pending';
    case PaymentVerificationPending = 'payment_verification_pending';
    case ApprovalPending = 'approval_pending';

    // Operating
    case Active = 'active';
    case PackageRenewalDue = 'package_renewal_due';
    case PackageExpired = 'package_expired';
    case LowWalletBalance = 'low_wallet_balance';
    case WalletTopupRequired = 'wallet_topup_required';

    // Restricted
    case TemporarilyRestricted = 'temporarily_restricted';
    case TemporarilyDisabled = 'temporarily_disabled';
    case Suspended = 'suspended';
    case Closed = 'closed';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            // Verified → package selection (D39); → KYC is the earlier order.
            self::Registered => [
                self::MobileVerificationPending,
                self::EmailVerificationPending,
                self::PackageSelectionPending,
                self::KycPending,
                self::Closed,
            ],

            self::MobileVerificationPending => [
                self::EmailVerificationPending,
                self::PackageSelectionPending,
                self::KycPending,
                self::Closed,
            ],

            self::EmailVerificationPending => [
                self::PackageSelectionPending,
                self::KycPending,
                self::Closed,
            ],

            // Not yet paid (an account that reached KYC under the order before
            // D39): back to its package, which is paid for first (D109).
            self::KycPending => [
                self::KycSubmitted,
                self::PackageSelectionPending,
                self::Closed,
            ],

            self::KycSubmitted => [
                self::KycUnderReview,
                self::Closed,
            ],

            // A reviewer may approve, reject, or ask for corrections (§7.3).
            // Closed is here because closing is an account action, not a review
            // outcome — a user must be able to leave while their KYC sits in a
            // queue, rather than being held until someone gets to it.
            self::KycUnderReview => [
                self::KycApproved,
                self::KycRejected,
                self::KycResubmissionRequired,
                self::Closed,
            ],

            self::KycResubmissionRequired => [
                self::KycSubmitted,
                self::KycRejected,
                self::Closed,
            ],

            // Rejection is not the end — §7.3 allows resubmission to be requested.
            self::KycRejected => [
                self::KycResubmissionRequired,
                self::Closed,
            ],

            // Paid first (D39): approved KYC is the last requirement, so the
            // account goes to the approval gate. Not yet paid (the earlier
            // order): on to package selection.
            self::KycApproved => [
                self::ApprovalPending,
                self::PackageSelectionPending,
                self::Closed,
            ],

            self::PackageSelectionPending => [
                self::PaymentPending,
                self::Closed,
            ],

            // A user may go back and choose a different package before paying.
            self::PaymentPending => [
                self::PaymentVerificationPending,
                self::PackageSelectionPending,
                self::Closed,
            ],

            // A failed or cancelled payment returns to payment, not forward.
            // A verified one goes on to KYC (D39), or — when KYC was already
            // approved under the earlier order — to the approval gate.
            self::PaymentVerificationPending => [
                self::KycPending,
                // Paid with KYC already approved, application still to come (D39).
                self::KycApproved,
                self::ApprovalPending,
                self::PaymentPending,
                self::Closed,
            ],

            // Activation needs payment verified, KYC approved, and administrative
            // approval (§5.1, §44, D39: always a person). This is the only route
            // into Active. Partners see this status as "Pending verification".
            // A reviewer asking for part of the application to be corrected
            // (D39) returns it to the partner: back to KycApproved, where the
            // application is edited and resubmitted.
            self::ApprovalPending => [
                self::Active,
                self::KycApproved,
                self::KycResubmissionRequired,
                self::Suspended,
                self::Closed,
            ],

            self::Active => [
                self::PackageRenewalDue,
                self::PackageExpired,
                self::LowWalletBalance,
                self::WalletTopupRequired,
                self::TemporarilyRestricted,
                self::TemporarilyDisabled,
                self::Suspended,
                self::Closed,
            ],

            self::PackageRenewalDue => [
                self::Active,
                self::PackageExpired,
                self::PaymentPending,
                self::Closed,
            ],

            // §8.4: features are restored after successful renewal verification.
            self::PackageExpired => [
                self::PaymentPending,
                self::Active,
                self::TemporarilyDisabled,
                self::Closed,
            ],

            // §24.3: services are restored after sufficient top-up.
            self::LowWalletBalance => [
                self::Active,
                self::WalletTopupRequired,
                self::TemporarilyRestricted,
                self::Closed,
            ],

            self::WalletTopupRequired => [
                self::Active,
                self::LowWalletBalance,
                self::TemporarilyRestricted,
                self::TemporarilyDisabled,
                self::Closed,
            ],

            self::TemporarilyRestricted => [
                self::Active,
                self::TemporarilyDisabled,
                self::Suspended,
                self::Closed,
            ],

            self::TemporarilyDisabled => [
                self::Active,
                self::Suspended,
                self::Closed,
            ],

            self::Suspended => [
                self::Active,
                self::Closed,
            ],

            // D18: a closed account is preserved read-only and never deleted.
            // Nothing leads out of it here, so no payment, top-up or sweep brings
            // one back; authorised staff do, through ReopenAccount (D148).
            self::Closed => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Closed;
    }

    protected static function statusLabelGroup(): string
    {
        return 'account';
    }

    /**
     * Status tone for the interface. Matches the five tones in `lib/status.ts`.
     */
    public function tone(): string
    {
        return match ($this) {
            self::Active, self::KycApproved => 'success',

            self::KycRejected, self::Suspended,
            self::TemporarilyDisabled, self::PackageExpired => 'danger',

            self::KycResubmissionRequired, self::PaymentPending,
            self::PackageRenewalDue, self::LowWalletBalance,
            self::WalletTopupRequired, self::TemporarilyRestricted => 'warning',

            self::KycUnderReview, self::KycSubmitted,
            self::PaymentVerificationPending, self::ApprovalPending => 'info',

            default => 'neutral',
        };
    }

    /**
     * Whether the account has completed activation (§5.1).
     */
    public function isActivated(): bool
    {
        return in_array($this, [
            self::Active,
            self::PackageRenewalDue,
            self::PackageExpired,
            self::LowWalletBalance,
            self::WalletTopupRequired,
            self::TemporarilyRestricted,
        ], true);
    }

    /**
     * Whether the account is still working through the activation funnel.
     */
    public function isOnboarding(): bool
    {
        return ! $this->isActivated()
            && ! in_array($this, [self::TemporarilyDisabled, self::Suspended, self::Closed], true);
    }

    /**
     * Whether the account may use the business features of its package.
     *
     * Deliberately narrower than {@see isActivated()}: an account that has
     * fallen below its minimum wallet balance keeps its data and its dashboard
     * but stops being able to trade (§24.3).
     */
    public function canTransact(): bool
    {
        return in_array($this, [
            self::Active,
            self::PackageRenewalDue,
            self::LowWalletBalance,
        ], true);
    }

    /**
     * Before activation a user reaches only the seven areas listed in §5.4:
     * profile, KYC, package selection, payment, activation status, support, and
     * activation notifications.
     */
    public function isRestrictedToOnboarding(): bool
    {
        return $this->isOnboarding();
    }
}
