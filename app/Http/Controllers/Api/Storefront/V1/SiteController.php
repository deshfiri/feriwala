<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Order\WebsiteCouponDiscount;
use App\Domain\Website\BannerLink;
use App\Domain\Website\CheckoutVerification;
use App\Domain\Website\Enums\DomainRoutingStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteDomain;
use App\Domain\Website\Models\WebsiteSlide;
use App\Domain\Website\SocialLinks;
use App\Domain\Website\StorefrontPolicies;
use App\Domain\Website\Tracking\PublicTrackingConfig;
use App\Domain\Website\WebsiteAbout;
use App\Domain\Website\WebsiteImageStore;
use App\Support\Localization\Locale;
use App\Support\Money\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * How the storefront should present the calling website (D30, contract §5.4).
 *
 * The website is the credential's and nobody else's. What comes back is what
 * a customer could read on the shop anyway — its name and addresses, whether it
 * is open, its branding and public contact details, its locales and currency,
 * and how it takes payment — and nothing about the owner's account, package,
 * wallet, suppliers, other websites, or any secret.
 *
 * "Accepting orders" is the same answer order submission gives: a live website
 * whose owner is not barred from new orders. Why it is not accepting them is
 * deliberately not said (contract §6.1).
 */
class SiteController extends StorefrontController
{
    public function __construct(
        protected WebsiteImageStore $images,
        protected WebsiteCheckoutRules $checkout,
        protected CheckoutVerification $verification,
        protected StorefrontPolicies $policies,
        protected WebsiteCouponDiscount $coupons,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $website = $this->website($request);
        $currency = Currency::tryFrom($website->currency_code) ?? Currency::base();

        // The same answers checkout and order placement give (P2).
        try {
            $this->checkout->assertAcceptingOrders($website);
            $accepting = true;
        } catch (WebsiteOrderRefused) {
            $accepting = false;
        }

        $codEnabled = $this->checkout->codEnabled($website);
        $methods = $this->checkout->paymentMethods($website, $currency);

        return new JsonResponse([
            'data' => [
                'id' => $website->public_id,
                'name' => $website->name,
                'status' => $this->publicStatus($website->status),
                'accepting_orders' => $accepting,
                'maintenance_message' => $website->status === WebsiteStatus::Maintenance
                    ? $website->maintenance_message
                    : null,
                'hosts' => $this->hosts($website),
                'branding' => [
                    'theme' => $website->theme->value,
                    'primary_color' => $website->primary_color,
                    'secondary_color' => $website->secondary_color,
                    'logo_url' => $this->images->url($website->logo_path),
                    // The single banner is retired: the home page slider replaces it
                    // (owner, 2026-12-19). Kept in v1, always null, so a storefront
                    // that reads it simply shows no banner.
                    'banner_url' => null,
                    'banner_link_url' => null,
                    'tagline' => $website->tagline,
                    'about' => WebsiteAbout::text($website->about),
                    // Additive (v1): the same text with its formatting, as safe HTML.
                    'about_html' => WebsiteAbout::html($website->about),
                    // Additive (v1): the browser-tab icon; null for the storefront's own.
                    'favicon_url' => $this->images->url($website->favicon_path),
                    // Additive (v1): the home page slider, shown slides only, in the
                    // shop's order. Empty: the storefront shows banner_url as before.
                    'slides' => $this->slides($website),
                ],
                // Additive (v1): the policy pages, one wording for every website,
                // kept in Banij; each `{en, bn}`, plain text, with `:shop` and
                // `:contact` for the storefront to fill in. Null: its standard text.
                'pages' => [
                    'about' => WebsiteAbout::text($website->about),
                    ...$this->policies->all(),
                ],
                // Additive (v1): the public side of the shop's marketing and
                // conversion tracking — ids and switches only, never a token.
                'tracking' => PublicTrackingConfig::for($website),
                // Additive (v1): links to the shop's social media, by network.
                'social' => (object) SocialLinks::normalise($website->social_links ?? []),
                'contact' => [
                    'email' => $website->contact_email,
                    'phone' => $website->contact_phone,
                    'address' => $website->contact_address,
                ],
                'locale' => [
                    'default' => Locale::default()->value,
                    'available' => array_map(fn (Locale $locale) => $locale->value, Locale::cases()),
                ],
                'currency' => $currency->value,
                'checkout' => [
                    'payment_methods' => $methods,
                    // Additive (v1): the gateways behind "online", for the customer to pick.
                    'gateways' => $this->checkout->gatewayChoices($currency),
                    'cod' => [
                        'enabled' => $codEnabled,
                        'maximum' => $codEnabled ? $this->checkout->codMaximum($website, $currency)?->jsonSerialize() : null,
                    ],
                    'guest_checkout' => true,
                    // Additive (v1): whether to show a coupon box — this shop has a
                    // coupon a customer could use (D44). Never the codes.
                    'coupons' => $this->coupons->offeredOn($website),
                    // Whether a cash-on-delivery customer must confirm with an SMS
                    // code: the platform's policy, else this shop's own choice.
                    'sms_verification_required' => $this->verification->requiredFor($website),
                    // Additive (v1): whether the shop keeps what a shopper typed and
                    // did not send (D98). Only then may it be passed on, with the
                    // line that says so beside the mobile number.
                    'unfinished_orders' => $website->keeps_unfinished_orders,
                ],
            ],
        ]);
    }

    /**
     * Open, under maintenance, still being built, or unavailable — never the
     * internal reason a website is down.
     */
    protected function publicStatus(WebsiteStatus $status): string
    {
        return match (true) {
            $status->isLive() => 'open',
            $status === WebsiteStatus::Maintenance => 'maintenance',
            $status->isBeingBuilt() => 'preparing',
            default => 'unavailable',
        };
    }

    /**
     * Where the website answers: its subdomain always, and each of its active
     * custom domains, primary first.
     *
     * @return array{primary: string, subdomain: string, aliases: list<string>}
     */
    protected function hosts(Website $website): array
    {
        $subdomain = $website->subdomain.'.'.config('website.storefront_domain');

        $active = $website->domains()
            ->where('routing_status', DomainRoutingStatus::Active->value)
            ->get()
            ->filter(fn (WebsiteDomain $domain) => $domain->serves())
            ->pluck('domain')
            ->all();

        $primary = $website->domain !== null && in_array($website->domain, $active, true)
            ? $website->domain
            : ($active[0] ?? $subdomain);

        return [
            'primary' => $primary,
            'subdomain' => $subdomain,
            'aliases' => array_values(array_filter($active, fn (string $host) => $host !== $primary)),
        ];
    }

    /**
     * @return list<array{image_url: string|null, link_url: string|null, title: string|null}>
     */
    private function slides(Website $website): array
    {
        return array_values($website->slides()->where('is_active', true)->arranged()->get()
            ->map(fn (WebsiteSlide $slide): array => [
                'image_url' => $this->images->url($slide->image_path),
                // Only an address the ERP has already vetted, as for the banner.
                'link_url' => $slide->link_url !== null && BannerLink::isAcceptable($slide->link_url) ? $slide->link_url : null,
                'title' => $slide->title,
            ])
            ->all());
    }
}
