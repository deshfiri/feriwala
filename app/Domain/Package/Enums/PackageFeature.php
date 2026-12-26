<?php

namespace App\Domain\Package\Enums;

/**
 * The entitlements a package can grant (§8.1).
 *
 * A closed list rather than free-form key/value rows. Feature checks are
 * scattered across the whole ERP — "may this account publish another product",
 * "may it add another staff member" — and a typo in a string key would fail open
 * or closed silently. An enum makes the mistake a fatal one at the call site.
 *
 * Limits use null to mean **unlimited**, never 0 or -1. Zero is a real answer
 * (a package that grants no staff at all), so overloading it would make
 * "no staff allowed" and "unlimited staff" indistinguishable.
 */
enum PackageFeature: string
{
    // Dedicated website (§16)
    case DedicatedWebsite = 'dedicated_website';
    case DomainIncluded = 'domain_included';
    case HostingIncluded = 'hosting_included';

    /*
     * How long the package's domain and hosting run, in whole months, counted
     * from the moment the purchase is confirmed (§16.2). Null means the term
     * does not end. See {@see \App\Domain\Website\Actions\AllocatePackageWebsite}.
     */
    case DomainValidityMonths = 'domain_validity_months';
    case HostingValidityMonths = 'hosting_validity_months';

    /*
     * Connecting the partner's own stores on other platforms (D29), and how
     * many may be connected at once.
     */
    case ExternalStoreAccess = 'external_store_access';
    case ExternalStoreLimit = 'external_store_limit';

    // Limits (§8.1)
    case ProductPublishLimit = 'product_publish_limit';
    case OrderLimit = 'order_limit';
    case StaffLimit = 'staff_limit';
    case WebsiteLimit = 'website_limit';
    case SmsQuota = 'sms_quota';

    // Facilities
    case ApiAccess = 'api_access';
    case FulfillmentEnabled = 'fulfillment_enabled';
    case CourierEnabled = 'courier_enabled';
    case WholesaleEnabled = 'wholesale_enabled';
    case PartnerSellingEnabled = 'partner_selling_enabled';

    // Service levels
    case SupportLevel = 'support_level';
    case ReportAccess = 'report_access';

    /*
     * What Banij's people do for the account (D136): free product photos and
     * videos from the Content Library, premium and one-to-one support, a
     * business consultant of its own, and an ad budget in whole US dollars spent on
     * promoting the business. Each is a promise staff keep, recorded on the
     * package and captured on every subscription, so who is owed what can be
     * read from the account rather than remembered.
     */
    case ContentLibrary = 'content_library';
    case PremiumSupport = 'premium_support';
    case OneToOneSupport = 'one_to_one_support';
    case DedicatedConsultant = 'dedicated_consultant';
    case AdBudgetUsd = 'ad_budget_usd';

    public function type(): PackageFeatureType
    {
        return match ($this) {
            self::DedicatedWebsite,
            self::DomainIncluded,
            self::HostingIncluded,
            self::ExternalStoreAccess,
            self::ApiAccess,
            self::FulfillmentEnabled,
            self::CourierEnabled,
            self::WholesaleEnabled,
            self::PartnerSellingEnabled,
            self::ContentLibrary,
            self::PremiumSupport,
            self::OneToOneSupport,
            self::DedicatedConsultant => PackageFeatureType::Boolean,

            self::ProductPublishLimit,
            self::OrderLimit,
            self::StaffLimit,
            self::WebsiteLimit,
            self::SmsQuota,
            self::ExternalStoreLimit,
            self::DomainValidityMonths,
            self::HostingValidityMonths,
            self::AdBudgetUsd => PackageFeatureType::Limit,

            self::SupportLevel,
            self::ReportAccess => PackageFeatureType::Text,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::DedicatedWebsite => 'Dedicated website',
            self::DomainIncluded => 'Domain included',
            self::HostingIncluded => 'Hosting included',
            self::DomainValidityMonths => 'Domain validity (months)',
            self::HostingValidityMonths => 'Hosting validity (months)',
            self::ProductPublishLimit => 'Products that can be published',
            self::OrderLimit => 'Orders per month',
            self::StaffLimit => 'Staff members',
            self::WebsiteLimit => 'Websites',
            self::ExternalStoreAccess => 'Connect external stores',
            self::ExternalStoreLimit => 'External stores',
            self::SmsQuota => 'SMS per month',
            self::ApiAccess => 'API access',
            self::FulfillmentEnabled => 'Fulfillment service',
            self::CourierEnabled => 'Courier service',
            self::WholesaleEnabled => 'Bulk wholesale purchasing',
            self::PartnerSellingEnabled => 'Partner Selling',
            self::SupportLevel => 'Support level',
            self::ReportAccess => 'Report access',
            self::ContentLibrary => 'Free product photos and videos',
            self::PremiumSupport => 'Premium support',
            self::OneToOneSupport => 'One-to-one support',
            self::DedicatedConsultant => 'Dedicated business consultant',
            self::AdBudgetUsd => 'Ad budget (US dollars)',
        };
    }

    /**
     * The features the package editor offers, in the order it shows them
     * (D136): only those Banij actually checks somewhere.
     *
     * The rest stay in the enum, and in any package or subscription that
     * already holds them, but are not offered: SMS, courier, fulfilment and
     * report access are read nowhere; orders per month, API access and the
     * support level were only words on a card; and connecting outside stores
     * was closed to partners by D30. Offering a setting that does nothing is
     * how a package comes to promise what the software does not do.
     *
     * The services at the end are kept by Banij's people rather than checked
     * by the software, so they are offered: a package records what it
     * promises, and every account on it carries that promise.
     *
     * @return array<int, self>
     */
    public static function editable(): array
    {
        return [
            self::WholesaleEnabled,
            self::PartnerSellingEnabled,
            self::DedicatedWebsite,
            self::WebsiteLimit,
            self::DomainIncluded,
            self::DomainValidityMonths,
            self::HostingIncluded,
            self::HostingValidityMonths,
            self::ProductPublishLimit,
            self::StaffLimit,
            self::ContentLibrary,
            self::PremiumSupport,
            self::OneToOneSupport,
            self::DedicatedConsultant,
            self::AdBudgetUsd,
        ];
    }

    /**
     * Limits that are always a figure: an ad budget is so many dollars, never
     * "unlimited".
     */
    public function allowsUnlimited(): bool
    {
        return $this->type() === PackageFeatureType::Limit && $this !== self::AdBudgetUsd;
    }

    public function isEditable(): bool
    {
        return in_array($this, self::editable(), true);
    }

    /**
     * What an account gets when a package says nothing about this feature.
     *
     * Facilities default **off** and limits default to **zero**, so a package
     * that forgets to mention a feature grants nothing rather than everything.
     * A misconfigured package should under-deliver visibly, not hand out free
     * websites.
     *
     * The two exceptions are the business methods themselves: §10.3 says an
     * active account may use Partner Selling, wholesale, or both, so those are on
     * unless a package deliberately withdraws them.
     */
    public function default(): bool|int|string
    {
        return match ($this) {
            self::WholesaleEnabled, self::PartnerSellingEnabled => true,

            self::DedicatedWebsite,
            self::DomainIncluded,
            self::HostingIncluded,
            self::ExternalStoreAccess,
            self::ApiAccess,
            self::FulfillmentEnabled,
            self::CourierEnabled,
            self::ContentLibrary,
            self::PremiumSupport,
            self::OneToOneSupport,
            self::DedicatedConsultant => false,

            self::ProductPublishLimit,
            self::OrderLimit,
            self::StaffLimit,
            self::WebsiteLimit,
            self::ExternalStoreLimit,
            self::SmsQuota,
            self::AdBudgetUsd => 0,

            // A year, the length a domain registration and a hosting plan are
            // normally sold for. Only read when the package includes a website.
            self::DomainValidityMonths,
            self::HostingValidityMonths => 12,

            self::SupportLevel => 'standard',
            self::ReportAccess => 'basic',
        };
    }
}
