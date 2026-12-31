<?php

namespace App\Domain\Notification;

use App\Domain\Settings\Branding;
use App\Domain\Settings\CompanyProfile;
use App\Domain\Settings\Enums\BrandingAsset;
use App\Support\Localization\Locale;
use Throwable;

/**
 * How Banij dresses its own email: the logo and accent colour from Admin →
 * Branding at the top, and the company's registered details from Admin →
 * Settings → Company details at the foot. Read by the mail layout, so every
 * platform email — account, staff, partner updates — looks the same.
 *
 * In a Bangla email Banij is বণিজ (D101, D157), here as in every Bangla line. A
 * company registered under another name keeps it as it was typed.
 */
class BanijMailBrand
{
    /** The name Banij goes by, and how Bangla writes it. */
    protected const NAME = 'Banij';

    protected const BANGLA_NAME = 'বণিজ';

    public function __construct(
        protected Branding $branding,
        protected CompanyProfile $company,
    ) {}

    /**
     * @return array{name: string, logo_url: string|null, accent: string, legal_name: string, trading_as: string|null, address: string|null, contact: string|null, website: string|null}
     */
    public function details(): array
    {
        try {
            $company = $this->company->details();
        } catch (Throwable) {
            $company = [
                'legal_name' => (string) config('app.name'), 'trading_name' => (string) config('app.name'),
                'address' => null, 'phone' => null, 'email' => null, 'website' => null,
            ];
        }

        try {
            $accent = $this->branding->accent()->hex();
            $logo = $this->absolute($this->branding->url(BrandingAsset::Logo));
        } catch (Throwable) {
            $accent = '#ea7a30';
            $logo = null;
        }

        $contact = implode('  ·  ', array_filter([$company['phone'], $company['email']]));

        return [
            'name' => $this->named($company['trading_name']),
            'logo_url' => $logo,
            'accent' => $accent,
            'legal_name' => $this->named($company['legal_name']),
            'trading_as' => strcasecmp($company['trading_name'], $company['legal_name']) === 0 ? null : $this->named($company['trading_name']),
            'address' => $company['address'],
            'contact' => $contact === '' ? null : $contact,
            'website' => $company['website'],
        ];
    }

    /** A name as the email's language writes it. */
    protected function named(string $name): string
    {
        return app()->getLocale() === Locale::Bangla->value && strcasecmp(trim($name), self::NAME) === 0
            ? self::BANGLA_NAME
            : $name;
    }

    /** A logo email clients can load: an absolute http(s) address. */
    protected function absolute(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        return str_starts_with($url, 'http://') || str_starts_with($url, 'https://') ? $url : url($url);
    }
}
