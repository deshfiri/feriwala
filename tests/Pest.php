<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\AccountTypeRules;
use App\Domain\Account\Actions\ActivateAccount;
use App\Domain\Account\Actions\EvaluateActivationReadiness;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Account\Registration\RegistrationEmail;
use App\Domain\Account\VerificationCodes;
use App\Domain\Address\Actions\SaveSharedAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Address\Enums\SupplierAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Bank\Models\BdBank;
use App\Domain\Bank\Models\BdBankBranch;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Actions\ConfigurePartnerGatewayAvailability;
use App\Domain\Billing\Actions\SavePartnerGateway;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\PartnerGatewayConfigurationVersion;
use App\Domain\Billing\Models\Payment;
use App\Domain\Catalog\Enums\AccountScope;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\ExternalStore\Actions\RecordExternalOrder;
use App\Domain\ExternalStore\Enums\ExternalStoreStatus;
use App\Domain\ExternalStore\Enums\StorePlatform;
use App\Domain\ExternalStore\Models\ExternalOrder;
use App\Domain\ExternalStore\Models\ExternalStore;
use App\Domain\Inventory\Actions\ReceivePartnerPurchase;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Location\Actions\ImportAddressAreas;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Package\Actions\SelectPackage;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Referral\Actions\AttachReferrer;
use App\Domain\Referral\Actions\OpenReferralPlan;
use App\Domain\Referral\Data\ReferralPlanDraft;
use App\Domain\Referral\Data\RewardRule;
use App\Domain\Referral\Enums\CommissionBase;
use App\Domain\Referral\Enums\ReferralTrigger;
use App\Domain\Referral\Enums\RewardType;
use App\Domain\Referral\Models\ReferralPlan;
use App\Domain\Referral\ReferralSettings;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Supplier\Actions\SetSupplierOfferRates;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Enums\OfferStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierOfferPriceChange;
use App\Domain\Supplier\Models\SupplierProductListing;
use App\Domain\Supplier\Queries\ResolvePreferredOffer;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use App\Domain\Website\Actions\ManageWebsiteCredentials;
use App\Domain\Website\Api\RequestSignature;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCredential;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Wholesale\Models\WholesaleProfitRule;
use App\Domain\Wholesale\WholesaleProfitProtection;
use App\Integrations\Store\Contracts\HostResolver;
use App\Integrations\Store\Drivers\DfcommerceDriver;
use App\Integrations\Store\Support\ExactJson;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonInterface;
use Database\Seeders\RolesAndPermissionsSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

// Fixtures for the return, exchange and damage screens: shared by several test files.
require_once __DIR__.'/Support/BoughtGoodsFixtures.php';
require_once __DIR__.'/Support/CaseFixtures.php';
require_once __DIR__.'/Support/LabelFixtures.php';
require_once __DIR__.'/Support/PlatformFeeFixtures.php';
require_once __DIR__.'/Support/VendorPayFixtures.php';
require_once __DIR__.'/Support/WholesaleFeeFixtures.php';

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Test Groups
|--------------------------------------------------------------------------
|
| Groups let a slice be run on its own — `pest --group=wallet` while working on
| the ledger, rather than the whole suite. They are declared here so the names
| stay consistent instead of being invented per file.
|
| Several exist because requirements.txt §43 names them explicitly and they are
| the ones most likely to be skipped otherwise: concurrency, self-scoped data
| access, and the product creation restrictions of §12.
|
*/

// The wholesale minimum order rules (D116) are on out of the box. Tests that
// are not about them order a piece or two, so they run with the rules off;
// the minimum order tests switch them back on.
pest()->beforeEach(fn () => config()->set('wholesale.minimum_order_enabled_by_default', false))->in('Feature');

pest()->group('onboarding')->in('Feature/Onboarding');
pest()->group('kyc')->in('Feature/Kyc');
pest()->group('package')->in('Feature/Package');
// Banij's coupons on wholesale orders are off (D44); package coupons are on
// (D118). These tests of the engine run with wholesale codes on too.
pest()->beforeEach(fn () => config()->set('payment.platform_coupons', true))->in(
    'Feature/Payment/ActivationInvoiceTest.php',
    'Feature/Payment/CouponTest.php',
    'Feature/Payment/PaymentDeadlineTest.php',
    'Feature/Wholesale/WholesaleCheckoutChargesTest.php',
    'Feature/Wholesale/WholesaleCheckoutConfirmationTest.php',
    'Feature/Wholesale/WholesaleCouponTest.php',
    'Feature/Wholesale/WholesaleOrderPaymentTest.php',
);

pest()->group('payment')->in('Feature/Payment');
pest()->group('tax')->in('Feature/Tax');
pest()->group('wallet')->in('Feature/Wallet');
pest()->group('ledger')->in('Feature/Ledger');
pest()->group('commission')->in('Feature/Commission');
pest()->group('referral')->in('Feature/Referral');
pest()->group('withdrawal')->in('Feature/Withdrawal');
pest()->group('catalog')->in('Feature/Catalog');
pest()->group('product-restrictions')->in('Feature/ProductRestrictions');
pest()->group('inventory')->in('Feature/Inventory');
pest()->group('wholesale')->in('Feature/Wholesale');
pest()->group('partner_selling')->in('Feature/PartnerSelling');
pest()->group('website')->in('Feature/Website');
pest()->group('website-api')->in('Feature/WebsiteApi');
pest()->group('external-store')->in('Feature/ExternalStore');
pest()->group('orders')->in('Feature/Orders');
pest()->group('fulfillment')->in('Feature/Fulfillment');
pest()->group('courier')->in('Feature/Courier');
pest()->group('settlement')->in('Feature/Settlement');
pest()->group('reports')->in('Feature/Reports');
pest()->group('permissions')->in('Feature/Permissions');
pest()->group('self-scope')->in('Feature/SelfScope');
pest()->group('security')->in('Feature/Security');
pest()->group('concurrency')->in('Feature/Concurrency');
pest()->group('supplier')->in('Feature/Supplier');
pest()->group('database')->in('Feature/Database');
pest()->group('location')->in('Feature/Location');
pest()->group('address')->in('Feature/Address');
pest()->group('bank')->in('Feature/Bank');
pest()->group('payout')->in('Feature/Payout');
pest()->group('mobile')->in('Feature/Mobile');
pest()->group('platform-fee')->in('Feature/PlatformFee');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/*
 * Shared fixtures for the identity / business-account split (D23).
 *
 * These live here rather than in one test file because Pest loads every test
 * into a single global function namespace: a helper defined in one file and
 * called from another works only while both happen to be loaded, which breaks
 * the moment somebody runs that second file on its own.
 *
 * Named for what they build, not for the module that happens to use them first.
 */

/**
 * A business account sitting at `$status`, with an owner and a membership.
 *
 * Reach the person through `$account->owner`. The commercial lifecycle belongs
 * to the account, so tests about trading build one of these; tests about a
 * login build a `User` and give it no account at all.
 */
function testBusinessAccount(?AccountStatus $status = null): BusinessAccount
{
    $factory = BusinessAccount::factory();

    return ($status === null ? $factory : $factory->onboarding($status))->create();
}

/**
 * A package the partner has chosen and not yet paid for (§8.2): what the
 * checkout and the Payment step need to exist.
 */
function testPendingPackageChoice(BusinessAccount $account, ?int $assignedBy = null): UserPackage
{
    $package = Package::create([
        'slug' => 'choice-'.Str::lower(Str::random(8)),
        'name' => 'Chosen package',
        'fee' => Money::fromDecimal('5000.00'),
        'currency_code' => 'BDT',
        'is_active' => true,
        'is_public' => true,
    ]);

    return UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::PendingPayment,
        'paid_fee' => Money::fromDecimal('5000.00'),
        'currency_code' => 'BDT',
        'assigned_by' => $assignedBy,
    ]);
}

/**
 * An account still being set up that has chosen its package and paid for it
 * (D39, D109): identity verification and the application are open to it.
 * For a step past payment, a bare status is no longer enough.
 */
function testPaidOnboardingAccount(AccountStatus $status): BusinessAccount
{
    $account = testBusinessAccount($status);

    testPendingPackageChoice($account);

    Payment::create([
        'business_account_id' => $account->id,
        'purpose' => PaymentPurpose::Activation,
        'status' => PaymentStatus::Paid,
        'amount' => Money::fromDecimal('6000.00'),
        'currency_code' => 'BDT',
        'completed_at' => now(),
    ]);

    return $account->refresh();
}

/**
 * Give the account's owner the complete billing address every online payment
 * is made with, so a test about paying is not stopped by the address step.
 *
 * Chosen as a payer chooses it: the street and an area (Dhanmondi, Dhaka), whose
 * division and postcode come with it. `postcode` sets the area's own.
 *
 * @param  array{line_1?: string, postcode?: string}  $overrides
 */
function testBillingAddress(BusinessAccount $account, array $overrides = []): void
{
    app(CollectPayerAddress::class)->save($account, [
        'line_1' => $overrides['line_1'] ?? 'House 4, Road 7',
        'area_id' => testBillingArea(postcode: $overrides['postcode'] ?? '1209')->area_key,
    ]);
}

/**
 * An area of the address list a billing address can be chosen by: Dhanmondi,
 * in Dhaka district of Dhaka division, with its postcode.
 */
function testBillingArea(string $name = 'Dhanmondi', string $postcode = '1209'): AddressArea
{
    // The division the address takes is the address list's own (`division_en`).
    // The older list's division is only the district's required parent, kept
    // switched off so a test that lists the older divisions is not disturbed.
    $division = BdLocation::query()->firstOrCreate(
        ['type' => BdLocationType::Division, 'source_id' => 'billing-test-division'],
        ['source_parent_id' => null, 'name_en' => 'Dhaka', 'name_bn' => 'ঢাকা', 'is_active' => false],
    );

    $district = BdLocation::query()->firstOrCreate(
        ['type' => BdLocationType::District, 'source_id' => 'billing-test-district'],
        ['parent_id' => $division->id, 'source_parent_id' => $division->source_id, 'name_en' => 'Dhaka', 'name_bn' => 'ঢাকা', 'is_active' => true],
    );

    AddressDistrict::query()->firstOrCreate(
        ['district_id' => $district->id],
        ['name_en' => 'Dhaka', 'division_en' => 'Dhaka', 'zone' => DeliveryArea::InsideDhaka],
    );

    return AddressArea::query()->updateOrCreate(
        ['area_key' => ImportAddressAreas::key($district, ImportAddressAreas::plain($name))],
        ['district_id' => $district->id, 'name_en' => $name, 'postal_code' => $postcode, 'is_active' => true],
    );
}

/**
 * A vendor's address in the Banij format (D128), as the vendor forms post it:
 * an area of the address list and the detailed address.
 *
 * @return array{area_id: string, detailed_address: string}
 */
function testVendorPlace(string $detailed = '12 Motijheel'): array
{
    return ['area_id' => testBillingArea()->area_key, 'detailed_address' => $detailed];
}

/**
 * An account that has cleared every §5.1 condition and is waiting on us.
 *
 * Built through the real orchestration rather than by setting the columns:
 * only the clock is moved, so ordering tests exercise the column the
 * application actually writes.
 */
function testAccountReadyForActivation(int $readyDaysAgo = 0, ?Package $package = null): BusinessAccount
{
    $account = testBusinessAccount(AccountStatus::PaymentVerificationPending);

    // The package is chosen before it is paid for, and not after (D109).
    if ($package !== null) {
        app(SelectPackage::class)->handle($account, $package);
    }

    KycSubmission::create([
        'business_account_id' => $account->id,
        'status' => KycStatus::Approved,
        'round' => 1,
        'reviewed_at' => now()->subDays($readyDaysAgo + 1),
    ]);

    Payment::create([
        'business_account_id' => $account->id,
        'purpose' => PaymentPurpose::Activation,
        'status' => PaymentStatus::Paid,
        'amount' => Money::fromDecimal('6000.00'),
        'currency_code' => 'BDT',
        'completed_at' => now()->subDays($readyDaysAgo),
    ]);

    // The partner's application, completed and submitted (D39).
    $account->forceFill([
        'personal_details_completed_at' => now()->subDays($readyDaysAgo + 1),
        'business_setup_completed_at' => now()->subDays($readyDaysAgo + 1),
        'preferred_domain_name' => 'ready-shop',
        'preferred_domain_extension' => '.shop',
        'application_submitted_at' => now()->subDays($readyDaysAgo),
    ])->save();

    app(EvaluateActivationReadiness::class)->handle($account);

    if ($readyDaysAgo > 0) {
        $account->forceFill(['approval_pending_at' => now()->subDays($readyDaysAgo)])->save();
    }

    return $account->refresh();
}

/**
 * A Banij staff member: an active login holding `$role`, and **no business
 * account** — which is the whole point of D23.
 */
/**
 * A password the §6 policy accepts: twelve characters, mixed case, a digit and
 * a symbol.
 *
 * The factory's 'password' is fine for signing *in*, which is not
 * strength-checked. Anything that writes a password needs this, and needs it
 * from one place — a literal per test file is a policy change that has to be
 * chased through thirty payloads.
 */
function testStrongPassword(): string
{
    return 'Banij!Test#2026';
}

/**
 * Types the code from the email of the registration just sent from this browser,
 * which is what makes the account (D152).
 */
function testVerifyRegistration(string $email): TestResponse
{
    $registration = PendingRegistration::query()->waiting()->where('email', $email)->latest('id')->firstOrFail();

    return test()->post(route('verification.email.verify'), [
        'code' => app(VerificationCodes::class)->issue(RegistrationEmail::PURPOSE, $registration->public_id),
    ]);
}

function testPlatformStaff(PlatformRole $role): User
{
    $factory = User::factory()->staff();

    /*
     * §36 requires a second factor for sensitive roles and the admin panel
     * enforces it, so a fixture holding one of those roles has to have one —
     * otherwise every administration test quietly becomes a test of the
     * enrolment redirect. A test that is *about* the requirement builds its own
     * staff without it; see tests/Feature/Auth/TwoFactorRequirementTest.php.
     */
    if ($role->requiresTwoFactor()) {
        $factory = $factory->withTwoFactor();
    }

    $user = $factory->create();
    $user->assignRole($role->value);

    return $user;
}

/**
 * An active account on a package that allows `$staffLimit` staff (§8.1).
 *
 * Null means the package sets no cap; zero means it grants no staff at all —
 * two different answers that must not be conflated, which is why the fixture
 * writes the feature row for both rather than leaving one absent.
 *
 * Built through real package rows rather than by stubbing Entitlements: the
 * limit is read from a subscription in the tests exactly as it is in production,
 * so a package that has lapsed stops granting staff without anything else being
 * told about it.
 */
/**
 * An active account on a package granting the features it is handed (§8.1, §16).
 *
 * Built the same way as the staff fixture and for the same reason: the
 * entitlement is read from a real subscription, so a package that lapses stops
 * granting a website without anything else being told about it.
 *
 * Every feature is written as a row, including the limits — a **missing** row
 * is zero, not unlimited, and a website fixture that relied on absence would be
 * testing the default rather than the package.
 *
 * @param  array<string, int|string|null>  $features  keyed by PackageFeature value; null means unlimited
 */
function testAccountWithPackageFeatures(array $features, ?AccountStatus $status = null): BusinessAccount
{
    $account = $status === null
        ? BusinessAccount::factory()->create()
        : BusinessAccount::factory()->onboarding($status)->create();

    $package = Package::create([
        'slug' => 'features-'.Str::lower(Str::random(8)),
        'name' => 'Test package',
        'fee' => Money::fromDecimal('5000.00'),
        'currency_code' => 'BDT',
        'is_active' => true,
        'is_public' => true,
    ]);

    foreach ($features as $feature => $value) {
        $package->features()->create([
            'feature' => $feature,
            'value' => $value === null ? null : (string) $value,
        ]);
    }

    $userPackage = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'started_at' => now()->subDay(),
        'expires_at' => now()->addYear(),
        'paid_fee' => Money::fromDecimal('5000.00'),
        'currency_code' => 'BDT',
    ]);

    $account->forceFill(['current_user_package_id' => $userPackage->id])->save();

    return $account->refresh();
}

/**
 * Make a return one of those placed before the case workflow (D35), so a test of
 * the three-step flow they still follow (requested, approved, received, refunded)
 * keeps testing it. The case workflow has its own tests.
 */
function legacyReturnFlow(OrderReturn $return): OrderReturn
{
    $return->forceFill(['workflow_version' => 1])->save();

    return $return->refresh();
}

/**
 * An active account whose package includes `$limit` dedicated websites (§16).
 *
 * Here rather than in one website test file because Pest loads every test into
 * one global namespace: a helper defined in one file and called from another
 * works only while both happen to be loaded.
 *
 * @param  array<string, string|null>  $extra  further package features
 */
function websiteTestAccount(?int $limit = 1, bool $entitled = true, array $extra = []): BusinessAccount
{
    return testAccountWithPackageFeatures([
        PackageFeature::DedicatedWebsite->value => $entitled ? '1' : '0',
        PackageFeature::WebsiteLimit->value => $limit === null ? null : (string) $limit,
        ...$extra,
    ], AccountStatus::Active);
}

/**
 * What Banij charges for one of the website services, from today.
 *
 * `$minorUnits` keeps its old poisha-shorthand name so call sites do not all
 * need to change, but it is converted to exact Taka once, here, via bcmath —
 * never scaled at the column or the cast (D26).
 */
function websiteTestFee(FeeType $type, int $minorUnits): FeeRule
{
    return FeeRule::create([
        'fee_type' => $type->value,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal(bcdiv((string) $minorUnits, '100', 2)),
        'effective_from' => now()->subDay(),
    ]);
}

/**
 * An open wallet holding `$credit` Taka for the account.
 */
function websiteTestWallet(BusinessAccount $account, string $credit): Wallet
{
    $wallet = app(OpenWallet::class)->handle($account);
    $amount = Money::fromDecimal($credit, Currency::BDT);

    if ($amount->isPositive()) {
        app(WalletService::class)->credit(
            $wallet,
            LedgerTransactionType::TopUpCredit,
            $amount,
            new PostingContext(source: 'test', description: 'Opening'),
        );
    }

    return $wallet->refresh();
}

/**
 * Banij staff set a website up for the account from the admin panel, the only
 * way a website comes to be (D125): a partner never asks for one. Runs the same
 * action a partner's request once ran, so package limits, slots and charges are
 * exactly what they were. The request is made as a Super Admin; a test that goes
 * on as the partner signs them in again.
 */
function staffSetsUpWebsite(BusinessAccount $account, string $name, string $address): TestResponse
{
    if (! app(config('permission.models.role'))::query()->where('name', PlatformRole::SuperAdmin->value)->exists()) {
        test()->seed(RolesAndPermissionsSeeder::class);
    }

    return test()->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->post(route('admin.websites.store'), [
            'account' => $account->public_id,
            'name' => $name,
            'domain' => $address,
        ]);
}

/**
 * Lets every account take orders without the Conditional wallet-cover check.
 *
 * Only for tests whose subject comes after an order is taken (returns,
 * exchanges, damages, settlement), which set their own wallet amounts to test
 * the charges they make. The check itself is tested in
 * NonConditionalPublishingTest, WebsiteOrderIntakeTest and
 * PartnerPlacesOrderForCustomerTest.
 */
function waiveWalletCoverCheck(): void
{
    app()->instance(AccountTypeRules::class, new class(app(WholesalePriceResolver::class)) extends AccountTypeRules
    {
        public function requiresWalletCover(BusinessAccount $account): bool
        {
            return false;
        }
    });
}

/**
 * An active Partner Selling product in an available category, offered to every
 * package and account, with selling bounds of 2,000–4,000 taka and 2,500
 * suggested (§11.1).
 *
 * @param  array<string, mixed>  $attributes
 */
function websiteTestProduct(array $attributes = []): Product
{
    $category = Category::query()->where('is_active', true)->whereNull('parent_id')->first()
        ?? Category::create([
            'name' => 'Clothing',
            'slug' => 'clothing-'.Str::lower(Str::random(6)),
            'is_active' => true,
        ]);

    return Product::create([
        'name' => 'Cotton panjabi',
        'slug' => 'cotton-panjabi-'.Str::lower(Str::random(6)),
        'sku' => 'FW-'.Str::upper(Str::random(6)),
        'category_id' => $category->id,
        'brand_id' => null,
        'status' => ProductStatus::Active,
        'currency_code' => 'BDT',
        'base_cost' => Money::zero(Currency::BDT),
        'wholesale_price' => Money::fromDecimal('1500.00', Currency::BDT),
        'minimum_selling_price' => Money::fromDecimal('2000.00', Currency::BDT),
        'maximum_selling_price' => Money::fromDecimal('4000.00', Currency::BDT),
        'suggested_selling_price' => Money::fromDecimal('2500.00', Currency::BDT),
        'partner_selling_status' => ProductStatus::PartnerSellingEnabled,
        'wholesale_status' => ProductStatus::WholesaleEnabled,
        'package_scope' => PackageScope::AllPackages,
        'account_scope' => AccountScope::AnyAccount,
        ...$attributes,
    ]);
}

/**
 * The account has bought the product: a wholesale order with one line, paid unless
 * `$orderAttributes` says otherwise, for `$quantity` units of the exact variation.
 *
 * A paid, uncancelled purchase gives the account its units through the real
 * {@see ReceivePartnerPurchase}, exactly as a settled payment does — nothing here
 * writes a stock figure by hand. A website only sells what its account bought.
 *
 * @param  array<string, mixed>  $orderAttributes
 */
function websiteTestPurchase(
    BusinessAccount $account,
    Product $product,
    array $orderAttributes = [],
    int $quantity = 1,
    ?ProductVariant $variant = null,
): Order {
    $order = Order::factory()->create([
        'business_account_id' => $account->id,
        'paid_at' => now(),
        // Kept at Banij Warehouse: only such a purchase is the Partner's own stock.
        'wholesale_destination' => WholesaleDestination::Warehouse,
        ...$orderAttributes,
    ]);
    $unit = Money::fromDecimal('1500.00', Currency::BDT);
    $line = $unit->multipliedBy($quantity);

    $order->items()->create([
        'line_number' => 1,
        'product_id' => $product->id,
        'product_variant_id' => $variant?->id,
        'sku' => $variant->sku ?? $product->sku,
        'product_name' => $product->name,
        'quantity' => $quantity,
        'currency_code' => 'BDT',
        'unit_price' => $unit,
        'line_subtotal' => $line,
        'line_total' => $line,
    ]);

    app(ReceivePartnerPurchase::class)->handle($order->refresh());

    return $order;
}

/**
 * The account owns `$quantity` more units of a product (or one variation of it):
 * a paid wholesale purchase, so its storefront may sell them once it selects the
 * product.
 */
function websiteTestOwns(BusinessAccount $account, Product $product, int $quantity = 100, ?ProductVariant $variant = null): void
{
    websiteTestPurchase($account, $product, [], $quantity, $variant);
}

/**
 * The orders placed on websites — not the wholesale purchases that gave their
 * owners the units, which are also orders of the same accounts.
 *
 * @return Builder<Order>
 */
function websiteTestOrders(): Builder
{
    return Order::query()->where('source', OrderSource::Website);
}

/**
 * The units a selection's owner bought, so the selection has something to sell —
 * a paid wholesale purchase through the real credit, and the stock row it
 * created (D34).
 */
function websiteTestOwnsSelection(WebsiteProduct $selection, int $units): PartnerStockItem
{
    $account = BusinessAccount::query()->findOrFail($selection->business_account_id);

    websiteTestOwns($account, $selection->product, $units);

    return app(PartnerStock::class)->itemFor($account, $selection->product_id, null);
}

/**
 * Nothing left to sell: every available unit of the selection's product is
 * recorded as sold, so the owner still accounts for all of it but has none to
 * offer.
 */
function websiteTestSellOut(WebsiteProduct $selection): WebsiteProduct
{
    $account = BusinessAccount::query()->findOrFail($selection->business_account_id);
    $stock = app(PartnerStock::class);
    $item = $stock->itemFor($account, $selection->product_id, null);

    if ($item !== null && $item->available > 0) {
        $stock->move($item, StockBucket::Available, StockBucket::Sold, $item->available, PartnerStockMovementType::Adjustment);
    }

    return $selection;
}

/**
 * A storefront API call, signed the way the contract says (contract §3.2).
 *
 * Over HTTPS, because plain HTTP is refused. Every part of the signature can be
 * overridden, so a test about a bad timestamp or a replayed nonce changes only
 * that part and nothing else.
 *
 * @param  array<string, mixed>  $query
 * @param  array{timestamp?: string, nonce?: string, secret?: string, key_id?: string, authorization?: string|null, https?: bool, headers?: array<string, string>}  $overrides
 * @return TestResponse<Response>
 */
function storefrontCall(
    WebsiteCredential $credential,
    string $secret,
    string $path,
    array $query = [],
    string $method = 'GET',
    string $body = '',
    array $overrides = [],
): TestResponse {
    $timestamp = $overrides['timestamp'] ?? (string) now()->getTimestamp();
    $nonce = $overrides['nonce'] ?? (string) Str::uuid();
    $fullPath = '/api/storefront/v1/'.ltrim($path, '/');
    $rawQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

    $signature = RequestSignature::sign(
        $overrides['secret'] ?? $secret,
        RequestSignature::canonical($method, $fullPath, $rawQuery, $timestamp, $nonce, $body),
    );

    $headers = [
        'X-Banij-Timestamp' => $timestamp,
        'X-Banij-Nonce' => $nonce,
        'Accept' => 'application/json',
    ];

    $authorization = array_key_exists('authorization', $overrides)
        ? $overrides['authorization']
        : RequestSignature::authorization($overrides['key_id'] ?? $credential->key_id, $signature);

    if ($authorization !== null) {
        $headers['Authorization'] = $authorization;
    }

    // Anything the call needs besides the signature: an idempotency key, say.
    $headers = [...$headers, ...($overrides['headers'] ?? [])];

    $scheme = ($overrides['https'] ?? true) ? 'https' : 'http';
    $url = $scheme.'://localhost'.$fullPath.($rawQuery === '' ? '' : '?'.$rawQuery);

    $server = [];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    // The body's type is not an HTTP_ server variable: Symfony reads CONTENT_TYPE.
    if (isset($headers['Content-Type'])) {
        $server['CONTENT_TYPE'] = $headers['Content-Type'];
    }

    return test()->call($method, $url, [], [], [], $server, $body === '' ? null : $body);
}

/**
 * A credential for a website, with its plaintext secret.
 *
 * @param  array<int, CredentialScope>  $scopes
 * @return array{0: WebsiteCredential, 1: string}
 */
function storefrontCredential(Website $website, array $scopes = []): array
{
    $issued = app(ManageWebsiteCredentials::class)->issue(
        $website,
        $website->businessAccount->owner,
        'Storefront',
        $scopes === [] ? [CredentialScope::CatalogRead, CredentialScope::InventoryRead] : $scopes,
    );

    return [$issued->credential, $issued->secret];
}

function testAccountWithStaffLimit(?int $staffLimit, ?AccountStatus $status = null): BusinessAccount
{
    $account = $status === null
        ? BusinessAccount::factory()->create()
        : BusinessAccount::factory()->onboarding($status)->create();

    $package = Package::create([
        'slug' => 'staff-limit-'.Str::lower(Str::random(8)),
        'name' => 'Test package',
        'fee' => Money::fromDecimal('5000.00'),
        'currency_code' => 'BDT',
        'is_active' => true,
        'is_public' => true,
    ]);

    // The row is always written, including for unlimited. A **missing** row is
    // not "unlimited" — PackageFeature::default() makes it zero, so that a
    // package which forgets a feature under-delivers rather than handing out
    // free staff. Unlimited is a row whose value is null.
    $package->features()->create([
        'feature' => PackageFeature::StaffLimit->value,
        'value' => $staffLimit === null ? null : (string) $staffLimit,
    ]);

    $userPackage = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'started_at' => now()->subDay(),
        'expires_at' => now()->addYear(),
        'paid_fee' => Money::fromDecimal('5000.00'),
        'currency_code' => 'BDT',
    ]);

    $account->forceFill(['current_user_package_id' => $userPackage->id])->save();

    return $account->refresh();
}

/**
 * A multi-level plan version in force from an hour ago (D24).
 *
 * Each level is `[type, value]` or `[type, value, cap]`: a fixed amount as a
 * flat-Taka decimal string (D26; `'100.00'` is BDT 100.00), or a percentage
 * as text (`'10'`, `'2.5'`). Anything else a test needs to vary goes in
 * `$overrides`, keyed as the draft names it.
 *
 * @param  list<array{0: string, 1: int|string, 2?: int|null}>  $levels
 * @param  array<string, mixed>  $overrides
 */
function referralTestPlan(array $levels, array $overrides = []): ReferralPlan
{
    $rule = fn (array $level) => $level[0] === 'fixed'
        ? new RewardRule(RewardType::Fixed, amount: Money::fromDecimal((string) $level[1]), cap: isset($level[2]) ? Money::fromDecimal((string) $level[2]) : null)
        : new RewardRule(RewardType::Percentage, rateBps: RewardRule::basisPointsFromPercent((string) $level[1]), cap: isset($level[2]) ? Money::fromDecimal((string) $level[2]) : null);

    $draft = [
        'packageId' => null,
        'trigger' => ReferralTrigger::AccountActivation,
        'base' => CommissionBase::ActivationFees,
        'maxDepth' => count($levels),
        'levels' => array_map(fn (array $level, int $index) => [
            'level' => $index + 1,
            'rule' => $rule($level),
            'enabled' => true,
            'required_package_ids' => [],
            'min_active_direct_referrals' => 0,
        ], $levels, array_keys($levels)),
        'joiningReward' => null,
        'holdingDays' => 0,
        'minimumQualifyingPayment' => Money::zero(),
        'qualifiesSuspended' => false,
        'qualifiesRestricted' => false,
        'qualifiesPackageLapsed' => false,
        'qualifiesNotActive' => false,
        'effectiveFrom' => now()->subHour()->toImmutable(),
        'reason' => 'Plan for a test.',
        ...$overrides,
    ];

    return app(OpenReferralPlan::class)->handle(new ReferralPlanDraft(...$draft), User::factory()->create());
}

/**
 * `$count` active accounts, each referred by the one before: `[0]` is the top.
 *
 * @return list<BusinessAccount>
 */
function referralTestChain(int $count): array
{
    $accounts = [];

    for ($i = 0; $i < $count; $i++) {
        $account = testBusinessAccount(AccountStatus::Active);

        if ($i > 0) {
            app(AttachReferrer::class)->atRegistration($account, $accounts[$i - 1], null);
        }

        $accounts[] = $account;
    }

    return $accounts;
}

/**
 * The multi-level programme switched on, as an administrator would (D24).
 */
function referralTestSwitchOn(): void
{
    app(ReferralSettings::class)->switchTo(true, User::factory()->create(), 'Switched on for a test.');
}

/**
 * An account ready for activation under `$referrer`, its verified activation
 * payment itemised as a registration fee, a package fee and an optional
 * discount, and — when a package is named — a subscription waiting for it.
 */
function referralTestNewcomer(?BusinessAccount $referrer, ?Package $package = null, string $registration = '1500.00', string $packageFee = '5000.00', string $discount = '0.00'): BusinessAccount
{
    $account = testAccountReadyForActivation();

    if ($referrer !== null) {
        app(AttachReferrer::class)->atRegistration($account, $referrer, null);
    }

    if ($package !== null) {
        UserPackage::create([
            'business_account_id' => $account->id,
            'package_id' => $package->id,
            'status' => UserPackageStatus::PendingPayment,
            'paid_fee' => Money::fromDecimal($packageFee),
            'currency_code' => 'BDT',
        ]);
    }

    $payment = Payment::query()
        ->where('business_account_id', $account->id)
        ->where('purpose', PaymentPurpose::Activation)
        ->firstOrFail();

    $payment->allocations()->create(['type' => AllocationType::RegistrationFee, 'amount' => Money::fromDecimal($registration), 'currency_code' => 'BDT']);
    $payment->allocations()->create(['type' => AllocationType::PackageFee, 'amount' => Money::fromDecimal($packageFee), 'currency_code' => 'BDT']);

    if (Money::fromDecimal($discount)->isPositive()) {
        $payment->allocations()->create(['type' => AllocationType::Discount, 'amount' => Money::fromDecimal($discount), 'currency_code' => 'BDT']);
    }

    return $account;
}

/**
 * Activate through the real approval, as an administrator does.
 */
function referralTestActivate(BusinessAccount $account): BusinessAccount
{
    return app(ActivateAccount::class)->handle($account, User::factory()->create()->id);
}

/*
 * Shared fixtures for the Supplier account domain (D25). Prefixed
 * `supplierTest` so they cannot collide with anything else in Pest's single
 * global function namespace.
 */

/**
 * Signs a Supplier in on its own guard **without** `actingAs()`, which calls
 * `Auth::shouldUse()` and would make `supplier` the default guard for the
 * rest of the test — defeating the isolation these tests exist to prove.
 */
function supplierTestSignIn(Supplier $supplier): Supplier
{
    Auth::guard('supplier')->login($supplier);

    return $supplier;
}

/**
 * A listing request awaiting staff review, with `$items` proposed variations.
 *
 * @param  list<array<string, mixed>>  $items
 */
function supplierTestListing(Supplier $supplier, array $items = [[]], ListingStatus $status = ListingStatus::UnderReview): SupplierProductListing
{
    $listing = $supplier->listings()->create([
        'product_name' => 'Cotton panjabi',
        'description' => 'A supplier proposal.',
        'status' => $status,
        'submitted_at' => now(),
    ]);

    foreach ($items as $index => $item) {
        $listing->items()->create([
            'variant_label' => count($items) > 1 ? 'Size '.($index + 1) : null,
            'supplier_sku' => 'SUP-'.Str::upper(Str::random(6)),
            'supplier_rate' => Money::fromDecimal('1000.00', Currency::BDT),
            'currency_code' => 'BDT',
            'available_quantity' => 50,
            'minimum_supply_quantity' => 1,
            ...$item,
        ]);
    }

    return $listing->refresh();
}

/**
 * An active offer priced at 1,000 taka from the Supplier and 1,300 from the
 * platform, on a fresh Central Product (or the one given).
 *
 * Writes no price-history row — several existing tests assert an exact
 * history count from zero. A test that allocates an order line to this offer
 * needs one ({@see ResolvePreferredOffer} reads history, not the offer's own
 * denormalised figures) and adds it itself; see
 * {@see supplierTestOfferPriceVersion()}.
 */
/**
 * Put the vendor payables of an order line on the rule payables made before
 * D131 release 3 keep (delivered and paid for, then settled by staff), for
 * tests of that rule. The rule is locked once written, so the lock is lifted
 * for this one update only.
 */
function supplierTestOldEarningRule(OrderItem|int $line): void
{
    $id = $line instanceof OrderItem ? $line->id : $line;

    DB::statement('ALTER TABLE supplier_payables DISABLE TRIGGER supplier_payables_locked_columns');
    DB::table('supplier_payables')->where('order_item_id', $id)->update(['earning_rule' => 'delivery_and_payment']);
    DB::statement('ALTER TABLE supplier_payables ENABLE TRIGGER supplier_payables_locked_columns');
}

function supplierTestOffer(
    ?Supplier $supplier = null,
    ?Product $product = null,
    string $supplierRate = '1000.00',
    string $platformRate = '1300.00',
    bool $preferred = false,
): SupplierOffer {
    $supplier ??= Supplier::factory()->create();
    $product ??= websiteTestProduct();

    $offer = SupplierOffer::create([
        'supplier_id' => $supplier->id,
        'product_id' => $product->id,
        'status' => OfferStatus::Active,
        'is_preferred' => $preferred,
        'supplier_rate' => Money::fromDecimal($supplierRate, Currency::BDT),
        'platform_rate' => Money::fromDecimal($platformRate, Currency::BDT),
        'currency_code' => 'BDT',
        'wholesale_enabled' => true,
        'activated_at' => now(),
    ]);

    $offer->stock()->create(['quantity' => 10]);

    return $offer;
}

/**
 * The decision keys for connecting a listing to an existing product. Nothing
 * else is needed to approve: the Product may stay unique, and linking it as the
 * same as other Products is a separate, optional choice.
 *
 * @return array{connect_product_id: string}
 */
function supplierTestConnect(Product $product): array
{
    return ['connect_product_id' => $product->public_id];
}

/*
 * Shared fixtures for the Location Directory + Shared Address module.
 * Prefixed `addressTest`/`locationTest` so they cannot collide with anything
 * else in Pest's single global function namespace — see
 * tests/Feature/Location/ImportBdLocationsTest.php for `locationTestFixture()`,
 * a different (raw-JSON) fixture for the importer itself.
 */

/**
 * The district every fixture customer order is delivered to (D37): Outside
 * Dhaka, with an Outside Dhaka rate in force. The rate is an explicit ৳0 dated
 * a year back unless the test set its own (`websiteTestFee(WebsiteDelivery,
 * …)`), which wins as the later rule -- so fixtures keep the totals they always
 * had, and every order still carries a real, resolvable location.
 */
function deliveryTestLocation(): BdLocation
{
    deliveryTestRate(FeeType::WebsiteDelivery, '0.00', now()->subYear());

    /** @var BdLocation|null $existing */
    $existing = BdLocation::query()->ofType(BdLocationType::District)->where('source_id', 'delivery-test-district')->first();

    if ($existing !== null) {
        return $existing;
    }

    $division = BdLocation::create([
        'type' => BdLocationType::Division,
        'source_id' => 'delivery-test-division',
        'name_en' => 'Delivery Test Division',
        'name_bn' => 'ডেলিভারি টেস্ট বিভাগ',
        'is_active' => true,
    ]);

    return BdLocation::create([
        'type' => BdLocationType::District,
        'parent_id' => $division->id,
        'source_id' => 'delivery-test-district',
        'source_parent_id' => $division->source_id,
        'name_en' => 'Delivery Test District',
        'name_bn' => 'ডেলিভারি টেস্ট জেলা',
        'is_active' => true,
    ]);
}

/**
 * The storefront `area_id` of {@see deliveryTestLocation()}: what a storefront
 * sends as `shipping_address.area_id` or `delivery.area_id`.
 */
function deliveryTestAreaId(): string
{
    return DeliveryAreas::publicId(deliveryTestLocation());
}

/**
 * A global delivery rate in force, unless one already is (D37).
 */
function deliveryTestRate(FeeType $type, string $amount, ?CarbonInterface $from = null): void
{
    if (FeeRule::query()->where('fee_type', $type->value)->whereNull('package_id')->effectiveAt(now()->toImmutable())->exists()) {
        return;
    }

    FeeRule::create([
        'fee_type' => $type->value,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal($amount),
        'effective_from' => $from ?? now()->subDay(),
    ]);
}

/**
 * What a wholesale purchase needs to be delivered (D160): Mirpur in Dhaka, where
 * these tests' buyers live, on the address list, and the rate of its zone.
 */
function wholesaleTestDelivery(string $amount = '0.00'): void
{
    testBillingArea('Mirpur', '1216');
    deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, $amount);
}

/**
 * Real-shaped geography for the delivery zones (D37, D46): Dhaka division with
 * Dhaka district (natural key 26, put in the Inside Dhaka zone) and its Dhaka North City
 * Corporation upazila, Gazipur -- another district of Dhaka division -- and
 * Chattogram district in another division.
 *
 * @return array{dhaka_division: BdLocation, dhaka: BdLocation, dhaka_north: BdLocation, gazipur: BdLocation, chattogram_division: BdLocation, chattogram: BdLocation}
 */
function deliveryTestDhakaGeography(): array
{
    $place = fn (BdLocationType $type, string $source, string $name, ?BdLocation $parent) => BdLocation::create([
        'type' => $type,
        'parent_id' => $parent?->id,
        'source_id' => $source,
        'source_parent_id' => $parent?->source_id,
        'name_en' => $name,
        'name_bn' => $name,
        'is_active' => true,
    ]);

    $dhakaDivision = $place(BdLocationType::Division, '30', 'Dhaka', null);
    $dhaka = $place(BdLocationType::District, '26', 'Dhaka', $dhakaDivision);
    $chattogramDivision = $place(BdLocationType::Division, '20', 'Chattogram', null);

    AddressDistrict::query()->create(['district_id' => $dhaka->id, 'name_en' => 'Dhaka', 'name_bn' => 'ঢাকা', 'zone' => DeliveryArea::InsideDhaka]);

    return [
        'dhaka_division' => $dhakaDivision,
        'dhaka' => $dhaka,
        'dhaka_north' => $place(BdLocationType::Upazila, '493', 'Dhaka North City Corporation', $dhaka),
        'gazipur' => $place(BdLocationType::District, '41', 'Gazipur', $dhakaDivision),
        'chattogram_division' => $chattogramDivision,
        'chattogram' => $place(BdLocationType::District, '15', 'Chattogram', $chattogramDivision),
    ];
}

/**
 * A valid, saved four-level `BdLocation` chain, independent of every other
 * test's — each call mints its own random source ids, so tests may build as
 * many chains as they need without colliding.
 *
 * @return array{division: BdLocation, district: BdLocation, upazila: BdLocation, union: BdLocation}
 */
function addressTestLocationChain(): array
{
    $division = BdLocation::create([
        'type' => BdLocationType::Division,
        'source_id' => Str::random(8),
        'source_parent_id' => null,
        'name_en' => 'Test Division',
        'name_bn' => 'টেস্ট বিভাগ',
        'is_active' => true,
    ]);

    $district = BdLocation::create([
        'type' => BdLocationType::District,
        'parent_id' => $division->id,
        'source_id' => Str::random(8),
        'source_parent_id' => $division->source_id,
        'name_en' => 'Test District',
        'name_bn' => 'টেস্ট জেলা',
        'is_active' => true,
    ]);

    $upazila = BdLocation::create([
        'type' => BdLocationType::Upazila,
        'parent_id' => $district->id,
        'source_id' => Str::random(8),
        'source_parent_id' => $district->source_id,
        'name_en' => 'Test Upazila',
        'name_bn' => 'টেস্ট উপজেলা',
        'is_active' => true,
    ]);

    $union = BdLocation::create([
        'type' => BdLocationType::Union,
        'parent_id' => $upazila->id,
        'source_id' => Str::random(8),
        'source_parent_id' => $upazila->source_id,
        'name_en' => 'Test Union',
        'name_bn' => 'টেস্ট ইউনিয়ন',
        'is_active' => true,
    ]);

    return compact('division', 'district', 'upazila', 'union');
}

/**
 * A saved `SharedAddress` for `$ownerType`/`$ownerId`, through the real
 * {@see SaveSharedAddress} action (not `SharedAddress::create()`), so its
 * `location_snapshot` is resolved exactly as a real request would build it.
 *
 * @param  array<string, mixed>  $overrides  'type', 'contactName', 'contactMobile', 'makeDefault'
 */
function addressTestCreate(AddressOwnerType $ownerType, int $ownerId, array $overrides = []): SharedAddress
{
    $chain = addressTestLocationChain();

    $defaultType = $ownerType === AddressOwnerType::BusinessAccount
        ? ClientAddressType::Business->value
        : SupplierAddressType::Registered->value;

    return app(SaveSharedAddress::class)->handle(
        ownerType: $ownerType,
        ownerId: $ownerId,
        type: $overrides['type'] ?? $defaultType,
        contactName: $overrides['contactName'] ?? 'Test Contact',
        contactMobile: $overrides['contactMobile'] ?? '+8801700000000',
        divisionId: $chain['division']->id,
        districtId: $chain['district']->id,
        upazilaId: $chain['upazila']->id,
        unionId: $chain['union']->id,
        detailedAddress: 'House 1, Road 2',
        landmark: null,
        postcode: null,
        makeDefault: (bool) ($overrides['makeDefault'] ?? false),
    );
}

/*
 * Shared fixtures for the shared, owner-polymorphic Payout Method table
 * (D25, P13-24). Prefixed `payoutTest` so they cannot collide with anything
 * else in Pest's single global function namespace — moved here from
 * tests/Feature/Payout/PayoutMethodTest.php once a Withdrawal-directory test
 * started needing the same bank branch fixture and a narrow run of only that
 * directory couldn't see it (a defined-in-one-test-file function is only
 * visible to tests Pest loads alongside it in the same run).
 */

/**
 * A `BdBankBranch` (with its owning `BdBank`, created if missing) valid
 * enough to attach to a bank-account `PayoutMethod` in a test.
 */
function payoutTestBankBranch(string $bankCode = '001', string $routing = '001120100'): BdBankBranch
{
    $bank = BdBank::query()->firstOrCreate(
        ['bank_code' => $bankCode],
        ['name' => 'Test Bank '.$bankCode, 'slug' => 'test-bank-'.$bankCode, 'payable' => true, 'available_in_selector' => true, 'is_active' => true],
    );

    return BdBankBranch::create([
        'bank_id' => $bank->id,
        'routing_number' => $routing,
        'name' => 'Head Office',
        'slug' => 'head-office-'.$routing,
        'district_source_name' => 'Dhaka',
        'source' => 'test',
        'source_status' => 'legacy_unverified',
        'is_active' => true,
    ]);
}

/**
 * The price-change row {@see SetSupplierOfferRates} always leaves behind,
 * backdated so it is already effective — for a test that allocates an order
 * line to a {@see supplierTestOffer()} fixture and needs
 * {@see ResolvePreferredOffer} to find a price version for it (D25, P13-21).
 */
function supplierTestOfferPriceVersion(SupplierOffer $offer): SupplierOfferPriceChange
{
    return $offer->priceHistory()->create([
        'supplier_rate' => $offer->supplier_rate,
        'platform_rate' => $offer->platform_rate,
        'currency_code' => $offer->currency_code,
        'effective_from' => now()->subMinute(),
        'reason' => 'Fixture rate.',
        'created_at' => now(),
    ]);
}

/**
 * An active account whose package includes external stores (D29).
 */
function externalStoreAccount(?int $limit = 1, bool $entitled = true): BusinessAccount
{
    return testAccountWithPackageFeatures([
        PackageFeature::ExternalStoreAccess->value => $entitled ? '1' : '0',
        PackageFeature::ExternalStoreLimit->value => $limit === null ? null : (string) $limit,
    ], AccountStatus::Active);
}

/**
 * Point every store host at one public address, without the network.
 */
function externalStoreFakeDns(string $address = '93.184.216.34'): void
{
    app()->instance(HostResolver::class, new class($address) implements HostResolver
    {
        public function __construct(private readonly string $address) {}

        public function resolve(string $host): array
        {
            return [$this->address];
        }
    });
}

/**
 * One DFCOMMERCE order row, as its API returns it (OMS STOREFRONT_REQUIREMENTS §2).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function externalStoreOrderRow(array $overrides = []): array
{
    return array_replace_recursive([
        'id' => 12345,
        'order_number' => 'DF-2026-001234',
        'status' => 'confirmed',
        'payment_status' => 'unpaid',
        'payment_method' => 'cod',
        'currency' => 'BDT',
        'totals' => [
            'subtotal' => 1000,
            'discount' => 100,
            'coupon_code' => 'SAVE10',
            'shipping' => 60,
            'tax' => 0,
            'grand' => 960,
            'paid' => 0,
        ],
        'customer' => ['name' => 'Khalid Hasan', 'phone' => '01700000000', 'email' => 'khalid@example.test'],
        'customer_id' => 77,
        'shipping' => [
            'name' => 'Khalid Hasan', 'phone' => '01700000000', 'address' => '21 Road',
            'area' => 'Banani', 'city' => 'Dhaka', 'district' => 'Dhaka', 'postcode' => '1213', 'zone' => 'inside_dhaka',
        ],
        'items' => [
            ['id' => 1, 'product_id' => 5, 'sku' => 'DF-A1B2C3', 'name' => 'Cotton saree', 'variant' => 'Red', 'qty' => 2, 'unit_price' => 500, 'line_total' => 1000],
        ],
        'note' => 'Call before delivery',
        'placed_at' => '2026-10-01T10:00:00+06:00',
        'updated_at' => '2026-10-01T10:05:00+06:00',
    ], $overrides);
}

/**
 * A connected DFCOMMERCE store on `$account`, made directly so a test can start
 * from "already connected". Its webhook secret is `webhook-secret`.
 */
function externalStoreConnected(BusinessAccount $account, string $host = 'shop.example.com', ?ExternalStoreStatus $status = null): ExternalStore
{
    $status ??= ExternalStoreStatus::Connected;
    $disconnected = $status === ExternalStoreStatus::Disconnected;

    // A disconnected store has forgotten its credentials, as disconnecting does.
    return ExternalStore::create([
        'business_account_id' => $account->id,
        'platform' => StorePlatform::Dfcommerce,
        'name' => 'Khalid Fashion',
        'base_url' => 'https://'.$host,
        'normalized_host' => $host,
        'api_key' => $disconnected ? null : 'key-1234',
        'api_secret' => $disconnected ? null : 'secret-5678',
        'api_key_hint' => '1234',
        'webhook_secret' => $disconnected ? null : 'webhook-secret',
        'status' => $status,
        'connected_at' => now(),
        'disconnected_at' => $disconnected ? now() : null,
    ]);
}

/**
 * A DFCOMMERCE orders page, wrapped the way its API answers.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function externalStoreOrdersPage(array $rows, ?int $next = null): PromiseInterface
{
    return Http::response(['ok' => true, 'data' => $rows, 'paging' => ['next_since_id' => $next]]);
}

/**
 * Record one DFCOMMERCE order on `$store` through the real idempotent path,
 * read the way the driver reads it (numbers kept exact).
 *
 * @param  array<string, mixed>  $overrides
 */
function externalStoreRecordOrder(ExternalStore $store, array $overrides = []): ExternalOrder
{
    $row = externalStoreOrderRow($overrides);
    $payload = ExactJson::decode((string) json_encode(['event' => 'order.placed', 'data' => $row]));
    $webhook = app(DfcommerceDriver::class)->readWebhook($payload);

    app(RecordExternalOrder::class)->handle($store, $webhook->order);

    return ExternalOrder::query()
        ->where('external_store_id', $store->id)
        ->where('external_id', (string) $row['id'])
        ->firstOrFail();
}

/**
 * The `X-Webhook-Signature` value DFCOMMERCE sends for `$body`.
 */
function externalStoreSignature(string $body, string $secret = 'webhook-secret'): string
{
    return 'sha256='.hash_hmac('sha256', $body, $secret);
}

/*
|--------------------------------------------------------------------------
| Partner-owned gateway checkout (D36, Model B)
|--------------------------------------------------------------------------
|
| A Non-Conditional Partner selling from central stock, with their own SSLCommerz
| account switched on by Admin. The provider is faked and never contacted: it
| answers from `test()->provider`, and only when the request carries the very
| credentials the payment was started with — so a test that rotates or switches
| off the Partner's configuration proves a payment still resolves its frozen
| version, because the provider would refuse any other.
|
*/

/**
 * Sets `account`, `owner`, `website`, `product`, `selection`, `admin` and `provider`.
 *
 * Banij's own SSLCommerz credentials are `platform-store` / `platform-pass`;
 * the Partner's are `partner-store` / `partner-secret-pass`. Delivery is ৳60.
 */
function partnerCheckoutWorld(bool $withPartnerGateway = true): void
{
    test()->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'platform-store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'platform-pass', isEncrypted: true);
    websiteTestFee(FeeType::WebsiteDelivery, 6000);

    test()->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    test()->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    test()->owner = test()->account->owner;
    test()->website = Website::factory()->forAccount(test()->account)->active()->create();
    test()->product = websiteTestProduct();
    test()->selection = partnerCheckoutSelection(test()->product);

    $warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    StockItem::create(['warehouse_id' => $warehouse->id, 'product_id' => test()->product->id, 'available' => 50]);

    test()->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    test()->provider = new ArrayObject;
    test()->providerDown = false;

    partnerCheckoutFakeProviders();

    if ($withPartnerGateway) {
        partnerCheckoutEnable();
        partnerCheckoutConfigure();
    }
}

function partnerCheckoutSelection(Product $product, string $price = '2600.00'): WebsiteProduct
{
    return WebsiteProduct::create([
        'website_id' => test()->website->id,
        'business_account_id' => test()->account->id,
        'product_id' => $product->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal($price, Currency::BDT),
        'published_at' => now(),
    ]);
}

/**
 * @param  list<string>  $providers
 */
function partnerCheckoutEnable(array $providers = ['sslcommerz'], bool $enabled = true): void
{
    app(ConfigurePartnerGatewayAvailability::class)->handle(test()->admin, $enabled, $providers);
}

function partnerCheckoutConfigure(string $store = 'partner-store', string $password = 'partner-secret-pass', string $mode = 'sandbox'): PartnerGatewayConfigurationVersion
{
    return app(SavePartnerGateway::class)->handle(
        test()->owner,
        test()->website,
        'sslcommerz',
        $mode,
        ['store_id' => $store, 'store_password' => $password],
    );
}

/**
 * A website order for `$lines` (selection, quantity), placed the way a storefront places one.
 *
 * @param  list<array{0: WebsiteProduct, 1: int}>|null  $lines  two units of the default selection when null
 */
function partnerCheckoutPlace(string $method = 'online', ?string $gateway = null, ?array $lines = null, ?string $mobile = null): Order
{
    $lines ??= [[test()->selection, 2]];
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];
    test()->website->forceFill(['sms_verification_enabled' => false])->save();

    $subtotal = Money::zero(Currency::BDT);

    foreach ($lines as [$selection, $quantity]) {
        $subtotal = $subtotal->plus($selection->price->multipliedBy($quantity));
    }

    $shipping = Money::fromDecimal('60.00', Currency::BDT);

    [$order] = app(PlaceWebsiteOrder::class)->handle(test()->website, new WebsiteOrderSubmission(

        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-PC-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: $mobile ?? '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: array_map(fn (array $line) => ['sku' => $line[0]->product->sku, 'quantity' => $line[1]], $lines),
        claimedUnitPrices: array_map(fn (array $line) => $line[0]->price, $lines),
        claimedTotals: [
            'subtotal' => $subtotal,
            'discount' => Money::zero(Currency::BDT),
            'shipping' => $shipping,
            'tax' => Money::zero(Currency::BDT),
            'grand_total' => $subtotal->plus($shipping),
        ],
        paymentMethod: $method,
        gateway: $gateway,
    ));

    return $order->refresh();
}

/**
 * What the faked provider knows about, answered only to the credentials it was told.
 */
function partnerCheckoutFakeProviders(): void
{
    Http::fake([
        '*/gwprocess/v4/api.php' => fn () => test()->providerDown
            ? Http::response([], 503)
            : Http::response([
                'status' => 'SUCCESS',
                'GatewayPageURL' => 'https://pay.test/go/'.Str::random(6),
                'sessionkey' => 'sess-'.Str::random(6),
            ]),
        '*/validator/api/validationserverAPI.php*' => fn ($request) => Http::response(partnerCheckoutValidation($request)),
        '*/validator/api/merchantTransIDvalidationAPI.php*' => fn ($request) => Http::response(partnerCheckoutStatus($request)),
    ]);
}

/**
 * @return array<string, string>
 */
function partnerCheckoutQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    /** @var array<string, string> $query */
    return $query;
}

/**
 * @param  array<string, mixed>  $record
 * @param  array<string, string>  $query
 */
function partnerCheckoutAnswersTo(array $record, array $query): bool
{
    return ($record['store_id'] ?? null) === ($query['store_id'] ?? null)
        && ($record['store_passwd'] ?? null) === ($query['store_passwd'] ?? null);
}

/**
 * @return array<string, mixed>
 */
function partnerCheckoutValidation(Request $request): array
{
    $query = partnerCheckoutQuery($request);
    $record = test()->provider[$query['val_id'] ?? ''] ?? null;

    if ($record === null || ! partnerCheckoutAnswersTo($record, $query)) {
        return ['status' => 'INVALID_TRANSACTION'];
    }

    return [
        'status' => $record['status'],
        'tran_id' => $record['tran_id'],
        'currency_amount' => $record['amount'],
        'currency_type' => $record['currency'],
        'bank_tran_id' => $record['bank_tran_id'],
        'store_amount' => $record['amount'],
    ];
}

/**
 * @return array<string, mixed>
 */
function partnerCheckoutStatus(Request $request): array
{
    $query = partnerCheckoutQuery($request);
    $elements = [];

    foreach (test()->provider->getArrayCopy() as $valId => $record) {
        if ($record['tran_id'] === ($query['tran_id'] ?? null) && partnerCheckoutAnswersTo($record, $query)) {
            $elements[] = [
                'status' => $record['status'],
                'val_id' => $valId,
                'currency_amount' => $record['amount'],
                'currency_type' => $record['currency'],
                'bank_tran_id' => $record['bank_tran_id'],
            ];
        }
    }

    return ['APIConnect' => 'DONE', 'no_of_trans_found' => count($elements), 'element' => $elements];
}

/**
 * The customer pays at the provider: the provider now knows this transaction, and
 * will confirm it to the credentials the payment was started with.
 *
 * @param  array<string, mixed>  $overrides
 * @return string the provider's own transaction id
 */
function partnerCheckoutPays(Payment $payment, array $overrides = []): string
{
    $credentials = $payment->partnerGatewayVersion?->credentials ?? ['store_id' => 'platform-store', 'store_password' => 'platform-pass'];
    $valId = (string) ($overrides['val_id'] ?? 'VAL-'.Str::upper(Str::random(8)));

    test()->provider[$valId] = [
        'store_id' => $credentials['store_id'],
        'store_passwd' => $credentials['store_password'],
        'status' => 'VALID',
        'tran_id' => $payment->reference,
        'amount' => $payment->amount->toDecimal(),
        'currency' => 'BDT',
        'bank_tran_id' => 'BANK-'.Str::upper(Str::random(8)),
        ...$overrides,
    ];

    return $valId;
}

/**
 * An IPN as SSLCommerz signs it, with the store password of whoever signs it.
 *
 * @param  array<string, string>  $fields
 * @return array<string, string>
 */
function partnerCheckoutSigned(array $fields, string $password): array
{
    $pairs = [...$fields, 'store_passwd' => md5($password)];
    ksort($pairs);

    $built = [];

    foreach ($pairs as $key => $value) {
        $built[] = $key.'='.$value;
    }

    return [...$fields, 'verify_key' => implode(',', array_keys($fields)), 'verify_sign' => md5(implode('&', $built))];
}

/**
 * Every message a payment log channel was given, as one searchable string.
 */
function partnerCheckoutCaptureLogs(): TestHandler
{
    $handler = new TestHandler;

    foreach (['payment', 'wallet'] as $channel) {
        Log::channel($channel)->getLogger()->pushHandler($handler);
    }

    return $handler;
}

function partnerCheckoutLogText(TestHandler $handler): string
{
    return (string) json_encode(array_map(fn ($record) => [$record->message, $record->context], $handler->getRecords()));
}

/**
 * Whether a recorded provider request carried this store id, in its query or its form body.
 */
function partnerCheckoutSentStore(string $storeId): bool
{
    return Http::recorded()->contains(fn (array $pair) => ($pair[0]->data()['store_id'] ?? null) === $storeId
        || (partnerCheckoutQuery($pair[0])['store_id'] ?? null) === $storeId);
}

/**
 * For the concurrency tests, whose rows are committed: take back an account's
 * Partner-stock cost lots and their movements before its order lines, which
 * they reference. Both tables are append-only by trigger; the guards come off
 * for the cleanup and go straight back on.
 */
function concurrencyTestForgetCostLots(int $accountId): void
{
    $stockItems = DB::table('partner_stock_items')->where('business_account_id', $accountId)->pluck('id');

    // The Partner's Storefront profit on those orders, where that table exists.
    if (Schema::hasTable('partner_storefront_profits')) {
        $profits = DB::table('partner_storefront_profits')->where('business_account_id', $accountId)->pluck('id');
        $tables = [
            'partner_storefront_profit_corrections' => 'partner_storefront_profit_corrections_no_delete',
            'partner_storefront_profit_reversals' => 'partner_storefront_profit_reversals_no_delete',
            'partner_storefront_profit_top_ups' => 'partner_storefront_profit_top_ups_no_delete',
            'partner_storefront_profit_lines' => 'partner_storefront_profit_lines_no_delete',
            'partner_storefront_profits' => 'partner_storefront_profits_no_delete',
        ];

        foreach ($tables as $table => $trigger) {
            DB::statement("ALTER TABLE {$table} DISABLE TRIGGER {$trigger}");
            DB::table($table)->whereIn($table === 'partner_storefront_profits' ? 'id' : 'partner_storefront_profit_id', $profits)->delete();
            DB::statement("ALTER TABLE {$table} ENABLE TRIGGER {$trigger}");
        }
    }

    // The Platform fee those orders were placed under, and what was taken of it (D140).
    $fees = DB::table('platform_fees')->whereIn('order_id', DB::table('orders')->where('business_account_id', $accountId)->select('id'))->pluck('id');

    foreach (['platform_fee_entries' => 'platform_fee_id', 'platform_fees' => 'id'] as $table => $column) {
        DB::statement("ALTER TABLE {$table} DISABLE TRIGGER {$table}_no_delete");
        DB::table($table)->whereIn($column, $fees)->delete();
        DB::statement("ALTER TABLE {$table} ENABLE TRIGGER {$table}_no_delete");
    }

    DB::statement('ALTER TABLE partner_stock_lot_movements DISABLE TRIGGER partner_stock_lot_movements_no_delete');
    DB::statement('ALTER TABLE partner_stock_cost_lots DISABLE TRIGGER partner_stock_cost_lots_no_delete');

    DB::table('partner_stock_lot_movements')->whereIn('partner_stock_item_id', $stockItems)->delete();
    DB::table('partner_stock_cost_lots')->whereIn('partner_stock_item_id', $stockItems)->delete();

    DB::statement('ALTER TABLE partner_stock_lot_movements ENABLE TRIGGER partner_stock_lot_movements_no_delete');
    DB::statement('ALTER TABLE partner_stock_cost_lots ENABLE TRIGGER partner_stock_cost_lots_no_delete');
}

/**
 * A domain registry for the tests (D113): IANA's list names one RDAP server
 * for every ending, which knows only the domains given; every other domain is
 * free. Nothing reaches the internet.
 *
 * @param  list<string>  $registered
 */
function onboardingDomainRegistry(array $registered = []): void
{
    Cache::forget('domains:rdap-bootstrap');

    Http::fake([
        'data.iana.org/*' => Http::response(['services' => [[['com', 'shop', 'store', 'net'], ['https://rdap.test/']]]]),
        'rdap.test/domain/*' => function (Request $request) use ($registered) {
            $domain = rawurldecode(basename(parse_url($request->url(), PHP_URL_PATH) ?: ''));

            return in_array($domain, $registered, true)
                ? Http::response(['ldhName' => $domain])
                : Http::response(['errorCode' => 404], 404);
        },
    ]);
}

/**
 * The general wholesale profit rule (D124), without which no wholesale coupon
 * works: by default a product only has to cover what it cost.
 */
function testWholesaleProfitRule(string $minimumProfit = '0.00', string $operationalCost = '0.00', ?int $basisPoints = null): WholesaleProfitRule
{
    $rule = WholesaleProfitRule::query()->updateOrCreate(['scope' => 'global'], [
        'minimum_profit' => Money::fromDecimal($minimumProfit),
        'minimum_profit_basis_points' => $basisPoints,
        'operational_cost' => Money::fromDecimal($operationalCost),
        'coupons_allowed' => true,
    ]);

    app(WholesaleProfitProtection::class)->forget();

    return $rule;
}
