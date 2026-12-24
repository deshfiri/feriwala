<?php

namespace App\Providers;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\AccountInvitation;
use App\Domain\Account\Models\AccountMembership;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Policies\AccountMembershipPolicy;
use App\Domain\Account\Policies\BusinessAccountPolicy;
use App\Domain\Account\Policies\UserPolicy;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Address\Policies\SharedAddressPolicy;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Policies\CouponPolicy;
use App\Domain\Cases\Models\CaseEvidence;
use App\Domain\Cases\Policies\CaseEvidencePolicy;
use App\Domain\Catalog\Policies\CatalogModelPolicy;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Courier\Policies\ShipmentPolicy;
use App\Domain\Damage\Models\OrderDamage;
use App\Domain\Damage\Policies\DamagePolicy;
use App\Domain\ExternalStore\Models\ExternalStore;
use App\Domain\ExternalStore\Policies\ExternalStorePolicy;
use App\Domain\Inventory\Policies\InventoryPolicy;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycDocument;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Kyc\Policies\KycBatchPolicy;
use App\Domain\Kyc\Policies\KycDocumentPolicy;
use App\Domain\Kyc\Policies\KycDocumentTypePolicy;
use App\Domain\Kyc\Policies\KycSubmissionPolicy;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Policies\OrderPolicy;
use App\Domain\Order\Policies\PartnerPayablePolicy;
use App\Domain\Order\Policies\ReturnCasePolicy;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Policies\PackagePolicy;
use App\Domain\Payout\Models\PayoutMethod;
use App\Domain\Payout\Policies\PayoutMethodPolicy;
use App\Domain\Risk\Policies\FraudProtectionPolicy;
use App\Domain\Sourcing\Models\ProductSourcingGroup;
use App\Domain\Sourcing\Policies\ProductSourcingGroupPolicy;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierProductListing;
use App\Domain\Supplier\Models\SupplierProductListingLot;
use App\Domain\Supplier\Models\SupplierWithdrawal;
use App\Domain\Supplier\Policies\SupplierKycSubmissionPolicy;
use App\Domain\Supplier\Policies\SupplierOfferPolicy;
use App\Domain\Supplier\Policies\SupplierPayablePolicy;
use App\Domain\Supplier\Policies\SupplierPolicy;
use App\Domain\Supplier\Policies\SupplierProductListingLotPolicy;
use App\Domain\Supplier\Policies\SupplierProductListingPolicy;
use App\Domain\Supplier\Policies\SupplierWithdrawalPolicy;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Policies\WebsitePolicy;
use App\Domain\Withdrawal\Models\AccountWithdrawal;
use App\Domain\Withdrawal\Policies\AccountWithdrawalPolicy;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Policy registration and the Super Admin override.
 */
class AuthorizationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(KycSubmission::class, KycSubmissionPolicy::class);
        Gate::policy(KycDocument::class, KycDocumentPolicy::class);

        // Configuring what applicants are asked for is `kyc.manage_settings`,
        // not `kyc.approve` — shaping the catalogue is not reviewing a case.
        Gate::policy(KycDocumentType::class, KycDocumentTypePolicy::class);

        // Reusable KYC batches (D30): building, switching on, assigning and
        // grading are separate permissions, not one `manage_settings`.
        Gate::policy(KycBatch::class, KycBatchPolicy::class);
        Gate::policy(BusinessAccount::class, BusinessAccountPolicy::class);

        // Shaping what Banij sells is its own permission set (§8.1):
        // writing package copy and withdrawing a plan are different jobs.
        Gate::policy(Package::class, PackagePolicy::class);

        // Banij's coupons (D124): giving revenue away is its own permission set.
        Gate::policy(Coupon::class, CouponPolicy::class);

        // Which catalogue products can fulfil one another's orders: a
        // platform-staff decision, never a Supplier's.
        Gate::policy(ProductSourcingGroup::class, ProductSourcingGroupPolicy::class);

        // Both staff management and invitations answer to the membership policy:
        // the question in each case is what the actor's own membership permits.
        Gate::policy(AccountMembership::class, AccountMembershipPolicy::class);
        Gate::policy(AccountInvitation::class, AccountMembershipPolicy::class);

        /*
         * Whether a person may sign in at all is an identity question, so it has
         * a policy of its own rather than being folded into the business
         * account's (§6, D23). Registered explicitly because the policy does not
         * live where auto-discovery looks.
         */
        Gate::policy(User::class, UserPolicy::class);

        /*
         * Every catalogue model answers to one policy (§12), so a check phrased
         * as a Gate ability, a permission name, or a controller call cannot
         * reach a different answer.
         */
        foreach (CatalogPolicy::MODELS as $model) {
            Gate::policy($model, CatalogModelPolicy::class);
        }

        // An order is seen by the account that placed it and by staff who may
        // see orders (§18.4, §18.5).
        Gate::policy(Order::class, OrderPolicy::class);

        // A return, exchange or damage case is seen by the Partner whose order it
        // is and by staff holding the case permissions (D35).
        Gate::policy(OrderReturn::class, ReturnCasePolicy::class);

        // A damage case: the Partner whose order it is reads it as their own and
        // asks for the item to be delivered; staff act through `damage.*` (D35).
        Gate::policy(OrderDamage::class, DamagePolicy::class);

        // Case evidence: its uploader's while a draft, then the account's whose
        // case it is and the staff who may see that kind of case (D35).
        Gate::policy(CaseEvidence::class, CaseEvidencePolicy::class);

        // A dedicated website is run by the account that owns it and
        // administered by staff who may administer websites (§16.3).
        Gate::policy(Website::class, WebsitePolicy::class);

        // A partner's own store on another platform: its account's, and only
        // for someone holding `store:manage` there (D29).
        Gate::policy(ExternalStore::class, ExternalStorePolicy::class);

        // The courier-neutral shipment domain (Advanced Order Management
        // batch, Commit 5; §21). Staff-only -- a shipment is seen and run
        // through the admin Order/Shipment screens, never a Client/Partner
        // or Supplier surface.
        Gate::policy(Shipment::class, ShipmentPolicy::class);

        /*
         * The shared address book, Client/Partner side only — a Supplier's
         * own addresses are query-scoped in the Supplier-guarded controller,
         * the same as its payout methods (§31.3, Location Directory + Shared
         * Address module).
         */
        Gate::policy(SharedAddress::class, SharedAddressPolicy::class);

        /*
         * The shared payout-method table, Client/Partner side only — a
         * Supplier's own payout methods are query-scoped in the
         * Supplier-guarded controller, the same as its addresses.
         */
        Gate::policy(PayoutMethod::class, PayoutMethodPolicy::class);

        /*
         * A Client/Partner `BusinessAccount`'s own withdrawals (§27) — both
         * the account's self-service view/request and staff review share
         * this one policy, the same as {@see WalletPolicy}'s shape for the
         * wallet it draws from.
         */
        Gate::policy(AccountWithdrawal::class, AccountWithdrawalPolicy::class);

        // What a Partner owes for sales below their wholesale price (D72).
        Gate::policy(PartnerPayable::class, PartnerPayablePolicy::class);

        /*
         * The Supplier account domain (D25). Staff-side only — a Supplier's
         * access to its own records is query-scoping in the Supplier-guarded
         * controllers, never a Gate check against a `User`.
         */
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(SupplierKycSubmission::class, SupplierKycSubmissionPolicy::class);
        Gate::policy(SupplierProductListing::class, SupplierProductListingPolicy::class);
        Gate::policy(SupplierProductListingLot::class, SupplierProductListingLotPolicy::class);
        Gate::policy(SupplierOffer::class, SupplierOfferPolicy::class);
        Gate::policy(SupplierPayable::class, SupplierPayablePolicy::class);
        Gate::policy(SupplierWithdrawal::class, SupplierWithdrawalPolicy::class);

        /*
         * Super Admin passes every check without holding permission rows, so
         * the grant cannot drift out of step with the catalogue as modules are
         * added.
         *
         * Returning null rather than false when the role is absent is essential:
         * false here would short-circuit every other check and deny everyone.
         *
         * It does not put the account owner at risk. The owner's protection is
         * in {@see \App\Domain\Account\Actions\ManageStaff}, which refuses to
         * remove or demote them whatever the caller is permitted to do — an
         * invariant of the account rather than a grant that can be overridden.
         */
        /*
         * One ordered hook instead of three independent ones, because the order
         * is the rule. `config('permission.register_permission_check_method')`
         * is off so the permission package does not register its own check
         * ahead of this one.
         */
        Gate::before(function (Authenticatable $user, string $ability, array &$arguments = []) {
            /*
             * 0. Only a platform/Client/Partner `User` can ever be granted
             *    anything here. A Supplier session is a different
             *    authenticatable on its own guard and holds no platform
             *    permission whatsoever -- refused outright rather than allowed
             *    to fall through to a policy that would reject it with a
             *    TypeError.
             */
            if (! $user instanceof User) {
                return false;
            }

            // The permission package's guard convention: `can('x', 'web')`.
            if (is_string($arguments[0] ?? null) && ! class_exists($arguments[0])) {
                $guard = array_shift($arguments);
            }

            /*
             * 1. The catalogue and the central stock it counts, refused to
             *    anybody who trades on the platform (§12, §19). First, because
             *    either check below would otherwise
             *    answer yes before any policy is asked: a partner who has been
             *    handed a catalogue permission or a platform role, by mistake or
             *    on purpose, still does not author the catalogue they sell from.
             */
            if ((CatalogPolicy::isCatalogueAbility($ability, $arguments) || InventoryPolicy::isInventoryAbility($ability, $arguments))
                && CatalogPolicy::isBusinessIdentity($user)) {
                return false;
            }

            /*
             * 1b. Platform order administration, refused the same way (§18.5,
             *     §31.3). An account sees its own orders through the order
             *     policy; `order.view` would be every account's orders, and a
             *     partner handed it must not read another business's sales.
             */
            if (OrderPolicy::isOrderAdministrationAbility($ability) && CatalogPolicy::isBusinessIdentity($user)) {
                return false;
            }

            /*
             * 1b-ii. Return, exchange and damage case administration (D35),
             *     refused the same way. A Partner reads their own cases through
             *     the case policy's account scoping; `return.view` would be
             *     every Partner's returns.
             */
            if (ReturnCasePolicy::isCaseAdministrationAbility($ability) && CatalogPolicy::isBusinessIdentity($user)) {
                return false;
            }

            // 1b-iii. Fraud protection sees customers across every shop (D47).
            if (FraudProtectionPolicy::isFraudAbility($ability) && CatalogPolicy::isBusinessIdentity($user)) {
                return false;
            }

            /*
             * 1c. Platform website administration, the same (§16.3, §17.3).
             *     A partner runs their own storefront through the website
             *     policy; `website.view` would be every partner's storefront,
             *     and one handed it must not read another's credentials,
             *     customers or sales.
             */
            if (WebsitePolicy::isWebsiteAdministrationAbility($ability) && CatalogPolicy::isBusinessIdentity($user)) {
                return false;
            }

            // 2. A permission this person holds — the package's own check, unchanged.
            if ($user->checkPermissionTo($ability, $guard ?? null)) {
                return true;
            }

            // 3. Super Admin, for everything else -- never for somebody who
            //    trades on the platform. A business identity that has been
            //    handed the role (by mistake or on purpose) still gets no
            //    platform-wide grant through this hook.
            if (CatalogPolicy::isBusinessIdentity($user)) {
                return null;
            }

            return $user->hasRole(PlatformRole::SuperAdmin->value) ? true : null;
        });
    }
}
