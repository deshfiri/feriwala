<?php

namespace App\Domain\Notification\Website;

use App\Domain\Website\Models\Website;
use App\Domain\Website\StorefrontColour;
use App\Domain\Website\WebsiteAddresses;
use App\Domain\Website\WebsiteImageStore;
use Throwable;

/**
 * How a partner's shop dresses the email it sends its shoppers (D53): its own
 * logo, name and colour at the top, its address and contact lines at the
 * foot, and nothing of Banij. Read from the shop's own branding settings.
 */
class StorefrontMailBrand
{
    /** Used when a shop has no colour of its own, or one that is not a colour. */
    public const DEFAULT_COLOR = '#111827';

    public function __construct(
        protected WebsiteImageStore $images,
        protected WebsiteAddresses $addresses,
        protected StorefrontColour $colours,
    ) {}

    /**
     * @return array{name: string, logo_url: string|null, color: string, on_color: string, address: string|null, phone: string|null, email: string|null, home_url: string|null}
     */
    public function for(Website $website): array
    {
        try {
            $logo = $this->absolute($this->images->url($website->logo_path));
        } catch (Throwable) {
            $logo = null;
        }

        try {
            $home = $this->addresses->home($website);
        } catch (Throwable) {
            $home = null;
        }

        // The colour the shop's own pages wear: the one picked, else its logo's (D68).
        try {
            $color = $this->colours->primaryFor($website);
        } catch (Throwable) {
            $color = self::color($website->primary_color);
        }

        return [
            'name' => trim((string) $website->name),
            'logo_url' => $logo,
            'color' => $color,
            'on_color' => StorefrontColour::textOn($color),
            'address' => self::clean($website->contact_address),
            'phone' => self::clean($website->contact_phone),
            'email' => self::clean($website->contact_email),
            'home_url' => $home,
        ];
    }

    /**
     * The brand of the shop with this id, or its name alone when it is gone.
     *
     * @return array{name: string, logo_url: string|null, color: string, on_color: string, address: string|null, phone: string|null, email: string|null, home_url: string|null}
     */
    public static function forWebsiteId(?int $websiteId, string $shop): array
    {
        $website = $websiteId === null ? null : Website::query()->withManualChannel()->find($websiteId);

        return $website instanceof Website ? app(self::class)->for($website) : self::plain($shop);
    }

    /**
     * The shop's name alone, for a message sent without its website.
     *
     * @return array{name: string, logo_url: null, color: string, on_color: string, address: null, phone: null, email: null, home_url: null}
     */
    public static function plain(string $shop): array
    {
        return ['name' => $shop, 'logo_url' => null, 'color' => self::DEFAULT_COLOR, 'on_color' => '#ffffff', 'address' => null, 'phone' => null, 'email' => null, 'home_url' => null];
    }

    /** A `#rrggbb` colour, or the default. Email clients need a plain hex. */
    public static function color(?string $value): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? strtolower($value) : self::DEFAULT_COLOR;
    }

    /** A logo email clients can load: an absolute http(s) address. */
    protected function absolute(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return url($url);
    }

    protected static function clean(?string $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
