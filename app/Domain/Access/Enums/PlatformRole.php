<?php

namespace App\Domain\Access\Enums;

use App\Domain\Access\Enums\PermissionAction as Action;
use App\Domain\Access\Enums\PermissionModule as Module;
use App\Domain\Access\PermissionCatalogue;
use Illuminate\Support\Str;

/**
 * The administrative roles from requirements.txt §32.1, and those added since.
 *
 * These are **platform** roles. They are held against the whole system, not
 * against a partner account, and are stored with a null `account_id` (D2). Staff
 * roles inside a partner account are a separate scope and never appear here —
 * mixing the two is how a partner's bookkeeper ends up able to approve
 * withdrawals for everyone.
 *
 * Each role is deliberately narrow. §32.2 pairs permissions with escalation for
 * sensitive actions, so a role granting `withdrawal.release_payment` still
 * requires confirmation at the moment of use.
 */
enum PlatformRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case ContentManager = 'content_manager';
    case KycManager = 'kyc_manager';
    case PackageManager = 'package_manager';
    case ProductManager = 'product_manager';
    case InventoryManager = 'inventory_manager';
    case OrderManager = 'order_manager';
    case FulfillmentManager = 'fulfillment_manager';
    case CourierManager = 'courier_manager';
    case FinanceManager = 'finance_manager';
    case WalletManager = 'wallet_manager';
    case WithdrawalApprover = 'withdrawal_approver';
    case PaymentManager = 'payment_manager';
    case ReferralManager = 'referral_manager';
    case SmsManager = 'sms_manager';
    case SeoManager = 'seo_manager';
    case ReportViewer = 'report_viewer';
    case SystemAdministrator = 'system_administrator';
    case BackupManager = 'backup_manager';

    /** The Supplier account domain (D25): applications, KYC, listings, pricing, stock. */
    case SupplierManager = 'supplier_manager';

    /** Answers partner support tickets; new tickets are shared among these agents. */
    case CustomerSupport = 'customer_support';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::Admin => 'Admin',
            self::ContentManager => 'Content Manager',
            self::KycManager => 'KYC Manager',
            self::PackageManager => 'Package Manager',
            self::ProductManager => 'Product Manager',
            self::InventoryManager => 'Inventory Manager',
            self::OrderManager => 'Order Manager',
            self::FulfillmentManager => 'Fulfillment Manager',
            self::CourierManager => 'Courier Manager',
            self::FinanceManager => 'Finance Manager',
            self::WalletManager => 'Wallet Manager',
            self::WithdrawalApprover => 'Withdrawal Approver',
            self::PaymentManager => 'Payment Manager',
            self::ReferralManager => 'Partner Network Manager',
            self::SmsManager => 'SMS Manager',
            self::SeoManager => 'SEO Manager',
            self::ReportViewer => 'Report Viewer',
            self::SystemAdministrator => 'System Administrator',
            self::BackupManager => 'Backup Manager',
            self::SupplierManager => 'Vendor Manager',
            self::CustomerSupport => 'Customer Support',
        };
    }

    /**
     * Super Admin is granted everything implicitly via a Gate::before rule
     * rather than by holding 200-odd permission rows, so the grant cannot drift
     * out of step with the catalogue as modules are added.
     */
    public function grantsEverything(): bool
    {
        return $this === self::SuperAdmin;
    }

    /**
     * Whether this role may not be used without a second factor (§36).
     *
     * **Derived, not listed.** §32.2 already names the actions that need more
     * than a permission behind them — releasing a payment, adjusting a wallet,
     * reversing a transaction, reading sensitive data or KYC documents, managing
     * backups or integrations, and deleting things. A role that can do any of
     * them is a sensitive role, and saying so this way means a role gaining one
     * of those verbs gains the requirement in the same edit. A hand-kept second
     * list is one that drifts, and it drifts silently.
     *
     * Super Admin qualifies on its own: it holds the catalogue.
     *
     * The boundary is real rather than decorative — a Report Viewer sees and
     * exports reports and neither verb is sensitive, so it stays outside.
     */
    public function requiresTwoFactor(): bool
    {
        if ($this->grantsEverything()) {
            return true;
        }

        /*
         * Read from the permissions the role actually holds, not from the raw
         * grants: a verb the module does not accept is dropped by the catalogue,
         * and an Order Manager granted `delete` on a module with no delete
         * permission does not, in fact, delete anything.
         */
        return self::permissionsRequireTwoFactor($this->permissions());
    }

    /**
     * Whether a set of permissions carries a sensitive verb (§32.2), and so
     * makes a second factor mandatory for whoever holds it. Shared with a
     * Super-Admin-customised role, whose permissions live in the database.
     *
     * @param  iterable<int, string>  $permissions
     */
    public static function permissionsRequireTwoFactor(iterable $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (Action::tryFrom(Str::after($permission, '.'))?->isSensitive() ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * The permission names this role holds.
     *
     * @return array<int, string>
     */
    public function permissions(): array
    {
        if ($this->grantsEverything()) {
            return PermissionCatalogue::all();
        }

        $permissions = [];

        foreach ($this->grants() as $module => $actions) {
            foreach ($actions as $action) {
                $name = $module.'.'.$action->value;

                if (PermissionCatalogue::exists($name)) {
                    $permissions[] = $name;
                }
            }
        }

        sort($permissions);

        return array_values(array_unique($permissions));
    }

    /**
     * Module-to-verb grants for this role, keyed by module value.
     *
     * A verb listed here that the module does not accept is dropped by
     * {@see permissions()} rather than inventing a permission — the catalogue
     * stays the single source of truth.
     *
     * @return array<string, array<int, Action>>
     */
    protected function grants(): array
    {
        $read = [Action::View, Action::Export];
        $manage = [Action::View, Action::Create, Action::Edit, Action::Delete, Action::Export];
        $review = [Action::Approve, Action::Reject, Action::Verify];

        return match ($this) {
            self::SuperAdmin => [],

            // Broad operational oversight, but deliberately not money movement,
            // KYC documents, backups, or permissions.
            self::Admin => [
                /*
                 * Suspending and restoring a trading business are granted
                 * together, deliberately: a role that can stop a business but
                 * not restart it turns a reversible decision into a permanent
                 * one in practice, which is exactly what §5.3 and D18 keep
                 * apart. They are separate *permissions* so a narrower role
                 * can be given neither, not so one can be given half.
                 */
                Module::Account->value => [
                    ...$manage, ...$review,
                    Action::Suspend, Action::Reactivate, Action::Restrict, Action::ManageSettings,
                    Action::SendVerificationCode, Action::VerifyMobile, Action::VerifyEmail,
                    // Closing and reopening, together for the same reason (D148).
                    Action::Deactivate, Action::Reopen,
                ],
                Module::Package->value => $manage,
                Module::Coupon->value => [Action::View, Action::Create, Action::Edit, Action::Archive, Action::Assign],
                // Sees the templates, builds none and switches none.
                Module::KycBatch->value => [Action::View],
                Module::Catalog->value => [...$manage, Action::ManageSettings],
                Module::Order->value => [...$manage, ...$review],
                Module::FraudProtection->value => [Action::View, Action::Edit, Action::ManageSettings, Action::Restrict],

                // The whole of a case except the money and the liability (D35):
                // those are the Finance Manager's, so the person who accepts the
                // goods is not the person who decides what is paid for them.
                Module::ReturnCase->value => [
                    Action::View, Action::Create, Action::Review,
                    Action::Receive, Action::Inspect, Action::Export,
                ],
                Module::Exchange->value => [Action::View, Action::Create, Action::Review],
                Module::Damage->value => [Action::View, Action::Inspect],
                Module::Inventory->value => $read,
                Module::Website->value => $manage,
                Module::Report->value => $read,
                Module::Notification->value => [Action::View, Action::Create, Action::Edit],
                // Reading, not removing: clearing the log or setting its
                // retention is the Super Admin's alone (D33, 2026-10-14).
                Module::Audit->value => [Action::ViewAuditLogs],

                /*
                 * Running the team below them: inviting, re-roling, suspending
                 * and closing staff logins. Not `access.edit` -- what a role may
                 * do stays with the System Administrator and Super Admin -- and
                 * never an Admin or a Super Admin (StaffAuthority).
                 */
                Module::Access->value => [Action::View, Action::ManageStaff],

                /*
                 * The one piece of money handling an Admin holds: seeing a
                 * payment and marking it paid by hand when the gateway's
                 * confirmation never landed. Sensitive, so it still needs a
                 * confirmed password, two-factor and a reason every time.
                 */
                Module::Payment->value => [Action::View, Action::SettleManually],

                // Oversight only (D25) — deliberately not pricing or stock,
                // for the same reason Admin holds no Payment permission at
                // all: approving Suppliers and reviewing listings is
                // operational; setting a confidential rate is not. A Vendor's
                // details and sign-in are theirs to change and verify, as a
                // partner's are (D163); opening, approving and suspending one
                // stays with SupplierManager.
                Module::Supplier->value => [
                    Action::View, Action::Edit, Action::Delete, Action::Deactivate, Action::Reopen,
                    Action::ManageCredentials, Action::SendVerificationCode,
                    Action::VerifyMobile, Action::VerifyEmail,
                ],
                Module::SupplierListing->value => [Action::View],
                Module::SourcingGroup->value => [Action::View],

                Module::ProductSupplier->value => [Action::View, Action::Create, Action::Edit],
                Module::ContentLibrary->value => [Action::View, Action::Create, Action::Edit, Action::Delete],
                Module::LearningCenter->value => [Action::View, Action::Create, Action::Edit, Action::Publish, Action::Delete],
                Module::Support->value => [Action::View, Action::Create, Action::Edit, Action::Assign, Action::ManageSettings],
            ],

            self::ContentManager => [
                Module::ContentLibrary->value => [Action::View, Action::Create, Action::Edit, Action::Delete],
                Module::LearningCenter->value => [Action::View, Action::Create, Action::Edit, Action::Publish, Action::Delete],
                Module::Catalog->value => [Action::View],
                Module::Cms->value => [...$manage, Action::Publish, Action::Unpublish, Action::Archive],
                Module::Seo->value => [Action::View, Action::Edit],
            ],

            self::KycManager => [
                Module::Kyc->value => [
                    Action::View, Action::Edit, Action::Export,
                    ...$review, Action::ViewKycDocuments, Action::ManageSettings,
                ],
                // The whole batch lifecycle, including revealing a typed value in
                // full (sensitive, so this stays a two-factor role).
                Module::KycBatch->value => [
                    Action::View, Action::Create, Action::Edit,
                    Action::Activate, Action::Assign, Action::Review,
                    Action::ViewSensitiveData,
                ],
                Module::Account->value => [Action::View, Action::Export],
            ],

            self::PackageManager => [
                Module::Package->value => [...$manage, Action::Archive, Action::Approve, Action::ManageSettings],
                Module::Coupon->value => [Action::View, Action::Create, Action::Edit, Action::Archive, Action::Assign],
                Module::Account->value => [Action::View],
            ],

            self::ProductManager => [
                Module::Catalog->value => [
                    ...$manage, Action::Archive, Action::Publish, Action::Unpublish,
                ],
                Module::Inventory->value => [Action::View],
                Module::PartnerSelling->value => [Action::View, Action::Publish, Action::Unpublish],

                /*
                 * Read-only visibility into what Suppliers are proposing for
                 * the catalogue this role manages (D25) — never the pricing
                 * or stock permissions. Sensitive pricing is not handed to an
                 * ordinary catalogue role by default, exactly as the batch
                 * requires; connecting a listing to the catalogue and setting
                 * its Platform Rate stay with `SupplierManager`.
                 */
                Module::SupplierListing->value => [Action::View],
                Module::SourcingGroup->value => [Action::View, Action::Create, Action::Edit, Action::Archive],
                Module::ProductSupplier->value => [Action::View, Action::Create, Action::Edit],
                Module::ContentLibrary->value => [Action::View, Action::Create, Action::Edit, Action::Delete],
            ],

            self::InventoryManager => [
                Module::Support->value => [Action::View, Action::Create, Action::Edit],
                Module::Inventory->value => [Action::View, Action::Edit, Action::Approve, Action::Export],
                Module::Catalog->value => [Action::View],
                Module::Fulfillment->value => [Action::View],

                // Judging and moving the goods that came back (D35) — never the money.
                Module::ReturnCase->value => [Action::View, Action::Inspect],
                Module::Damage->value => [Action::View, Action::Inspect, Action::Dispatch],

                // Read-only: seeing what a Supplier can currently supply,
                // never editing it (D25) — that stays with SupplierManager.
                Module::SupplierStock->value => [Action::View],
            ],

            self::OrderManager => [
                Module::Support->value => [Action::View, Action::Create, Action::Edit],
                Module::Order->value => [...$manage, ...$review, Action::Archive, Action::ManageSettings],
                Module::FraudProtection->value => [Action::View, Action::Edit, Action::Restrict],
                Module::ReturnCase->value => [
                    Action::View, Action::Create, Action::Review,
                    Action::Receive, Action::Inspect, Action::Export,
                ],
                Module::Exchange->value => [Action::View, Action::Create, Action::Review],
                Module::Damage->value => [Action::View, Action::Inspect],
                Module::Inventory->value => [Action::View],
                Module::Fulfillment->value => [Action::View, Action::Create],
                Module::Courier->value => [Action::View],
            ],

            self::FulfillmentManager => [
                Module::Fulfillment->value => [Action::View, Action::Create, Action::Edit, Action::Approve, Action::Export],
                Module::Order->value => [Action::View, Action::Edit],

                // The warehouse side of a case (D35): the parcel, the goods, the damaged item.
                Module::ReturnCase->value => [Action::View, Action::Receive, Action::Inspect],
                Module::Damage->value => [Action::View, Action::Inspect, Action::Dispatch],
                Module::Inventory->value => [Action::View],
                Module::Courier->value => [Action::View, Action::Create],
            ],

            self::CourierManager => [
                Module::Courier->value => [...$manage, Action::Approve, Action::ManageIntegrations],
                Module::Order->value => [Action::View],
                Module::Settlement->value => [Action::View, Action::Export],
                Module::DeliverySettings->value => [Action::View, Action::Edit, Action::ManageSettings],
            ],

            // Sees the whole financial picture and may reverse, but releasing a
            // payout is a separate role so the person who books an amount is not
            // the person who pays it out.
            self::FinanceManager => [
                Module::Support->value => [Action::View, Action::Create, Action::Edit],
                // The money of a case (D35): charges, refunds and who bears a loss.
                Module::ReturnCase->value => [Action::View, Action::Refund, Action::Export],
                Module::Exchange->value => [Action::View],
                Module::Damage->value => [Action::View, Action::AssignLiability, Action::Finalize],
                Module::Ledger->value => [Action::View, Action::Export, Action::ViewSensitiveData],
                Module::Payment->value => [Action::View, Action::Verify, Action::Export, ...$review],
                Module::Wallet->value => [Action::View, Action::Export, Action::Approve],
                Module::Commission->value => [Action::View, Action::Export, ...$review, Action::ReverseTransaction],
                Module::Settlement->value => [Action::View, Action::Create, Action::Approve, Action::Export],
                Module::Withdrawal->value => [Action::View, Action::Export],
                Module::Report->value => [Action::View, Action::Export, Action::ViewSensitiveData],
            ],

            self::WalletManager => [
                Module::Wallet->value => [
                    Action::View, Action::AdjustWallet, Action::ReverseTransaction,
                    Action::Export, Action::ManageSettings,
                ],
                Module::Ledger->value => [Action::View, Action::Export],
            ],

            // Exists to release payouts and nothing else.
            self::WithdrawalApprover => [
                Module::Withdrawal->value => [
                    Action::View, Action::Edit, Action::Approve, Action::Reject,
                    Action::ReleasePayment, Action::Export,
                ],
                Module::Wallet->value => [Action::View],
                Module::Kyc->value => [Action::View],
            ],

            self::PaymentManager => [
                Module::Support->value => [Action::View, Action::Create, Action::Edit],
                Module::Payment->value => [
                    Action::View, Action::Create, Action::Verify, Action::Export,
                    ...$review, Action::ManageSettings, Action::ManageIntegrations,

                    /*
                     * Sending money back (§26.3, P2-31). Sensitive, so holding
                     * it is not enough on its own — a refund still needs a
                     * confirmed password, two-factor and a reason.
                     */
                    Action::ReverseTransaction,
                ],
                Module::Ledger->value => [Action::View],
            ],

            self::ReferralManager => [
                Module::Referral->value => [
                    Action::View, Action::Create, Action::Edit, Action::Export,
                    ...$review, Action::ManageSettings, Action::ViewSettings,
                ],
                Module::Commission->value => [Action::View],
            ],

            self::SmsManager => [
                Module::Sms->value => [...$manage, Action::ManageSettings, Action::ManageIntegrations],
                Module::Notification->value => [Action::View, Action::Create, Action::Edit],
            ],

            self::SeoManager => [
                Module::Seo->value => [Action::View, Action::Edit, Action::ManageSettings],
                Module::Cms->value => [Action::View, Action::Edit],
            ],

            // Reads reports but not the sensitive columns inside them.
            self::ReportViewer => [
                Module::Report->value => [Action::View, Action::Export],
            ],

            self::SystemAdministrator => [
                Module::Support->value => [Action::View, Action::Create, Action::Edit, Action::Assign],
                Module::System->value => [Action::View, Action::ManageSettings, Action::ManageIntegrations],
                Module::Integration->value => [Action::View, Action::ManageIntegrations, Action::ManageSettings],
                Module::Access->value => [...$manage, Action::ManageSettings, Action::ManageStaff],
                Module::Audit->value => [Action::ViewAuditLogs, Action::Export],
            ],

            self::BackupManager => [
                Module::Backup->value => [Action::View, Action::Create, Action::ManageBackups],
                Module::System->value => [Action::View],
            ],

            // The whole Supplier domain (D25): applications, their KYC,
            // listing review and approval, pricing, and stock — deliberately
            // one role rather than split across several, since a beta-stage
            // team is realistically one or two people covering all of it;
            // narrower roles can be split out once real usage shows where
            // the boundary actually falls.
            self::SupplierManager => [
                Module::Supplier->value => [
                    Action::View, Action::Approve, Action::Suspend, Action::Restrict,
                    Action::Create, Action::Edit, Action::Verify,
                    // Staff-run onboarding. Closing an account, and reopening
                    // one, stay with administrators.
                    Action::Reject, Action::ManageCredentials, Action::SendVerificationCode,
                    Action::VerifyMobile, Action::VerifyEmail,
                ],
                Module::SupplierKyc->value => [Action::View, Action::Review],
                // Opening a Supplier's round on a chosen batch and grading it;
                // building or switching batches on stays with the KYC Manager.
                Module::KycBatch->value => [Action::View, Action::Assign, Action::Review],
                Module::SupplierListing->value => [Action::View, Action::Review, Action::Approve],
                Module::SupplierPricing->value => [Action::View, Action::Edit],
                Module::SupplierStock->value => [Action::View, Action::Edit],
                Module::SupplierPayable->value => [Action::View, Action::Approve],
                Module::Catalog->value => [Action::View],

                // Deciding which Supplier listings fulfil which product is
                // part of reviewing them.
                Module::SourcingGroup->value => [Action::View, Action::Create, Action::Edit],
                Module::ProductSupplier->value => [Action::View, Action::Create, Action::Edit],

                /*
                 * View, decide and reject a Supplier withdrawal (D25,
                 * P13-24) — but never release the payment. That stays with
                 * WithdrawalApprover alone, the same separation of duties
                 * the Client/Partner side already draws: whoever approves
                 * a request is not also the one who can move the money.
                 */
                Module::Withdrawal->value => [Action::View, Action::Edit, Action::Approve, Action::Reject],
            ],

            /*
             * Answers partner tickets: replies and internal notes, status and
             * priority, and handing a ticket of their own on to a colleague
             * (SupportTicketAccess::staffMayTransfer). Seeing every ticket and
             * routing anyone's stays with `support.assign`. The partner's
             * account, orders and websites are readable, so a problem can be
             * looked into from the ticket; nothing there can be changed.
             */
            self::CustomerSupport => [
                Module::Support->value => [Action::View, Action::Create, Action::Edit],
                Module::Account->value => [Action::View],
                Module::Order->value => [Action::View],
                Module::Website->value => [Action::View],
            ],
        };
    }
}
