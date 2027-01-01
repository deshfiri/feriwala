<?php

namespace App\Domain\Billing\Enums;

/**
 * A fee an administrator can price by rule (§9).
 *
 * It is an enum rather than a bare string because a fee type
 * that nothing validates is a typo away from a rule that matches nothing —
 * silently, and only visibly wrong on somebody's invoice.
 */
enum FeeType: string
{
    /**
     * Charged once, when an account is created (§5.1, §9).
     *
     * The package fee is not here: it belongs to the package and is edited on
     * the package, where what it buys is also edited. Splitting it across two
     * screens would be two places to look and two places to disagree.
     */
    case Registration = 'registration';

    /**
     * The flat charge an ERP wholesale checkout had for delivery (§14, P4-7)
     * until it took the delivery zones' rates (D160). No rule of this type is
     * read or made any more ({@see priced()}); the old ones stay on record. The
     * value is still the tax scope wholesale delivery is taxed under. What
     * wholesale pays in a zone of its own accord is a type per zone, below (D166).
     */
    case WholesaleDelivery = 'wholesale_delivery';

    /**
     * The delivery charge for an address in the **Outside Dhaka** zone (D37, D46),
     * on a storefront order, one a Partner enters by hand, or a wholesale
     * purchase where wholesale has no charge of its own (D160, D166).
     *
     * The value is the original website delivery fee's, kept so the rule a
     * deployment already priced stays in force for the area it now names.
     * Banij is merchant of record and delivers the order (D12): the charge is
     * Banij's, from the global rule only, never a figure the storefront sends.
     */
    case WebsiteDelivery = 'website_delivery';

    /** The delivery charge for an address in the Inside Dhaka zone (D37, D46). */
    case CustomerDeliveryInsideDhaka = 'customer_delivery_inside_dhaka';

    /** The delivery charge for an address in the Sub-Dhaka zone (D46). */
    case CustomerDeliverySubDhaka = 'customer_delivery_sub_dhaka';

    /**
     * What a wholesale purchase pays for delivery in each zone, where staff set
     * it apart (D166). With no rule in force it pays the zone's normal charge.
     */
    case WholesaleDeliveryInsideDhaka = 'wholesale_delivery_inside_dhaka';
    case WholesaleDeliverySubDhaka = 'wholesale_delivery_sub_dhaka';
    case WholesaleDeliveryOutsideDhaka = 'wholesale_delivery_outside_dhaka';

    /**
     * What a dedicated website costs to build, to keep a domain for, to host,
     * and to have worked on afterwards (§16.2, §24, P5-10).
     *
     * Priced by rule like every other fee, so a plan can include a website at a
     * different setup charge without a second pricing mechanism. Each is
     * charged to the account's wallet when it falls due; none of them is a
     * package feature, because a package says *whether* a website is included,
     * not what it costs.
     */
    case WebsiteSetup = 'website_setup';
    case WebsiteDomain = 'website_domain';
    case WebsiteHosting = 'website_hosting';
    case WebsiteMaintenance = 'website_maintenance';

    /**
     * The fees a rule can price today.
     *
     * @return list<self>
     */
    public static function priced(): array
    {
        return array_values(array_filter(self::cases(), fn (self $type): bool => $type->isPriced()));
    }

    public function isPriced(): bool
    {
        return $this !== self::WholesaleDelivery;
    }

    public function label(): string
    {
        return match ($this) {
            self::Registration => 'Registration fee',
            self::WholesaleDelivery => 'Wholesale delivery charge',
            self::WebsiteDelivery => 'Delivery charge — Outside Dhaka',
            self::CustomerDeliveryInsideDhaka => 'Delivery charge — Inside Dhaka',
            self::CustomerDeliverySubDhaka => 'Delivery charge — Sub-Dhaka',
            self::WholesaleDeliveryInsideDhaka => 'Wholesale delivery charge — Inside Dhaka',
            self::WholesaleDeliverySubDhaka => 'Wholesale delivery charge — Sub-Dhaka',
            self::WholesaleDeliveryOutsideDhaka => 'Wholesale delivery charge — Outside Dhaka',
            self::WebsiteSetup => 'Website setup charge',
            self::WebsiteDomain => 'Domain charge',
            self::WebsiteHosting => 'Hosting charge',
            self::WebsiteMaintenance => 'Website maintenance charge',
        };
    }
}
