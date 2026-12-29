<?php

namespace App\Domain\Access\Enums;

/**
 * The permission verbs from requirements.txt §32.2 — the original twenty, and
 * View settings added by D24.
 *
 * Permissions are named `<module>.<action>` — `withdrawal.approve`,
 * `kyc.view_kyc_documents`. Keeping the verb list closed means a new module
 * inherits a vocabulary that is already understood, rather than inventing
 * `canApproveWithdrawals` in one place and `withdrawal_approval` in another.
 */
enum PermissionAction: string
{
    case View = 'view';
    case Create = 'create';
    case Edit = 'edit';
    case Delete = 'delete';
    case Archive = 'archive';
    case Approve = 'approve';
    case Reject = 'reject';
    case Verify = 'verify';
    case Export = 'export';
    case Publish = 'publish';
    case Unpublish = 'unpublish';
    case ReleasePayment = 'release_payment';
    case AdjustWallet = 'adjust_wallet';
    case ReverseTransaction = 'reverse_transaction';

    /**
     * Turning a wallet's platform credit into withdrawable money (D-new).
     *
     * Its own verb, not `adjust_wallet`: an adjustment decides a balance should
     * change, and this decides that money which could only ever be spent inside
     * the platform may now leave it. Who may do that is worth granting on its own.
     */
    case ConvertBalance = 'convert_balance';
    case ManageSettings = 'manage_settings';
    case ViewSensitiveData = 'view_sensitive_data';
    case ViewKycDocuments = 'view_kyc_documents';
    case ViewAuditLogs = 'view_audit_logs';
    case ManageBackups = 'manage_backups';
    case ManageIntegrations = 'manage_integrations';

    /**
     * Inviting, re-roling, suspending and closing platform staff logins --
     * kept apart from `access.edit`, which also edits role and permission
     * definitions, so an Admin can run their team without redefining what a
     * role may do. Whose login may be touched is StaffAuthority's.
     */
    case ManageStaff = 'manage_staff';

    /** Seeing a configuration without the right to change it (§32.2 as amended by D24). */
    case ViewSettings = 'view_settings';

    /** Taking a Supplier out of operation, or a listing out of the queue, without deciding it (D25). */
    case Suspend = 'suspend';

    /** Working a queue item — requesting a correction or refusing it — short of the stronger approval verb (D25). */
    case Review = 'review';

    /**
     * Putting a suspended account back into operation.
     *
     * Its own verb rather than a reuse of `approve`: approval is the decision
     * to let someone in for the first time, and this is the decision to undo a
     * decision — different evidence, different question, and worth being
     * separately grantable even though the default roles hold both.
     */
    case Reactivate = 'reactivate';

    /**
     * Stopping single features of a partner or vendor for a time, short of
     * suspending them, and changing or ending that (D137). Sensitive on the
     * same terms as suspending.
     */
    case Restrict = 'restrict';

    /**
     * Marking a payment paid by hand when the gateway's own confirmation did not
     * land. Its own verb, not `approve` or `reverse_transaction`: it brings money
     * onto the books rather than sending it back, and who may do it is worth
     * granting separately.
     */
    case SettleManually = 'settle_manually';

    /**
     * Taking a configuration live or off: publishing a KYC batch, switching it on,
     * and choosing which one is the default. Apart from `edit`, because building a
     * batch and deciding that every new applicant is asked for it are different
     * decisions (D30).
     */
    case Activate = 'activate';

    /** Choosing which template a KYC round is opened against (D30). */
    case Assign = 'assign';

    /**
     * Marking a parcel as having arrived (D35). Its own verb: confirming that goods
     * physically reached the warehouse is a different job, and a different person's,
     * from deciding whether they are fit to restock.
     */
    case Receive = 'receive';

    /** Judging goods that came back — counting them and deciding where each unit goes (D35). */
    case Inspect = 'inspect';

    /**
     * Posting the money a case settles: the refund, the charges and the loss (D35).
     * Apart from `inspect` so the person who decides the goods are fine is not the
     * person who decides what is paid for them.
     */
    case Refund = 'refund';

    /** Deciding who bears a damage loss, and for how much (D35). */
    case AssignLiability = 'assign_liability';

    /** Sending a damaged item out of stock to the Partner who owns it (D35). */
    case Dispatch = 'dispatch';

    /**
     * Posting an approved damage loss (D35). Apart from `assign_liability` so the
     * person who decides who bears a loss is not the person who posts it.
     */
    case Finalize = 'finalize';

    /**
     * A Partner reading their own damaged items (D35). Named here so the verb is
     * in the catalogue; a Partner is a business identity and is authorized by
     * ownership of the case, not by holding this permission.
     */
    case ViewSelf = 'view_self';

    /** A Partner asking for their own damaged item to be delivered, and paying for it (D35). Authorized as `view_self` is. */
    case RequestDelivery = 'request_delivery';

    /**
     * Correcting who an order is for — name, phone, email, note — through a
     * revision (D38). Its own verb, apart from `edit`, which moves an order
     * along its workflow and never changes what it says.
     */
    case EditCustomer = 'edit_customer';

    /** Correcting an order's delivery and billing addresses through a revision (D38). */
    case EditAddress = 'edit_address';

    /** Adding, removing or changing an order's lines and quantities, with the stock that follows (D38). */
    case ReviseItems = 'revise_items';

    /**
     * Correcting an order's prices, discount, delivery charge, COD fee or
     * payment method (D38). Sensitive: a revision that changes what someone
     * pays opens a payment or a refund.
     */
    case ReviseFinancials = 'revise_financials';

    /**
     * Placing a replacement for an order that needs a different account,
     * storefront or source — the fields no revision may change — and
     * superseding the original (D38).
     */
    case Replace = 'replace';

    /** Sending a verification code to someone's email or mobile from their account page. */
    case SendVerificationCode = 'send_verification_code';

    /** Marking a mobile number verified by hand, after another check (never a code). */
    case VerifyMobile = 'verify_mobile';

    /** Marking an email address verified by hand, after another check (never a code). */
    case VerifyEmail = 'verify_email';

    /** Setting someone's password, requiring a change at next sign-in, sending set-password links. */
    case ManageCredentials = 'manage_credentials';

    /** Closing a partner's or vendor's account: nothing in it can be used until it is reopened (D148). */
    case Deactivate = 'deactivate';

    /** Opening a closed account again (D148). Its own verb: undoing it is a decision of its own. */
    case Reopen = 'reopen';

    public function label(): string
    {
        return match ($this) {
            self::View => 'View',
            self::Create => 'Create',
            self::Edit => 'Edit',
            self::Delete => 'Delete',
            self::Archive => 'Archive',
            self::Approve => 'Approve',
            self::Reject => 'Reject',
            self::Verify => 'Verify',
            self::Export => 'Export',
            self::Publish => 'Publish',
            self::Unpublish => 'Unpublish',
            self::ReleasePayment => 'Release payment',
            self::AdjustWallet => 'Adjust wallet',
            self::ReverseTransaction => 'Reverse transaction',
            self::ConvertBalance => 'Convert balance',
            self::ManageSettings => 'Manage settings',
            self::ViewSensitiveData => 'View sensitive data',
            self::ViewKycDocuments => 'View KYC documents',
            self::ViewAuditLogs => 'View audit logs',
            self::ManageBackups => 'Manage backups',
            self::ManageIntegrations => 'Manage integrations',
            self::ManageStaff => 'Manage staff',
            self::ViewSettings => 'View settings',
            self::Suspend => 'Suspend',
            self::Review => 'Review',
            self::Reactivate => 'Reactivate',
            self::Restrict => 'Restrict features',
            self::SettleManually => 'Settle manually',
            self::Activate => 'Activate',
            self::Assign => 'Assign',
            self::Receive => 'Receive',
            self::Inspect => 'Inspect',
            self::Refund => 'Refund',
            self::AssignLiability => 'Assign liability',
            self::Dispatch => 'Dispatch',
            self::Finalize => 'Finalize',
            self::ViewSelf => 'View own',
            self::RequestDelivery => 'Request delivery',
            self::EditCustomer => 'Edit customer details',
            self::EditAddress => 'Edit addresses',
            self::ReviseItems => 'Revise items',
            self::ReviseFinancials => 'Revise financials',
            self::Replace => 'Replace',
            self::SendVerificationCode => 'Send verification codes',
            self::VerifyMobile => 'Verify mobile by hand',
            self::VerifyEmail => 'Verify email by hand',
            self::ManageCredentials => 'Manage credentials',
            self::Deactivate => 'Close account',
            self::Reopen => 'Reopen closed account',
        };
    }

    /**
     * Actions that require the §32.2 escalation — password confirmation, two
     * factor, a second approver, or a mandatory reason — on top of holding the
     * permission itself.
     *
     * Holding a permission answers "may this person do it". Escalation answers
     * "is it really them, right now, and do they mean it". Money movement and
     * access to personal documents need both.
     */
    public function isSensitive(): bool
    {
        return match ($this) {
            self::ReleasePayment,
            self::AdjustWallet,
            self::ReverseTransaction,
            self::ConvertBalance,
            self::ViewSensitiveData,
            self::ViewKycDocuments,
            self::ManageBackups,
            self::ManageIntegrations,
            // Taking a Supplier out of operation needs a recorded reason and
            // is the kind of decision a second factor should stand behind
            // (D25). Holding `supplier.suspend` is what makes Supplier Manager
            // a two-factor role.
            self::Suspend,
            /*
             * And putting one back. Restoring the ability to trade is the
             * decision an attacker would actually want — a suspension that
             * can be quietly lifted protects nothing — so it escalates on the
             * same terms as imposing one.
             */
            self::Reactivate,
            // Stopping part of an account, or lifting it (D137).
            self::Restrict,
            self::SettleManually,
            // A revision that changes what someone pays opens a payment or a
            // refund (D38): password, two factor and a reason, like a refund.
            self::ReviseFinancials,
            // Closing an account, or opening a closed one: a reason and a second factor.
            self::Deactivate,
            self::Reopen,
            self::Delete => true,
            default => false,
        };
    }
}
