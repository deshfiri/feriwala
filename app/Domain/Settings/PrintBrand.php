<?php

namespace App\Domain\Settings;

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Settings\Enums\BrandingAsset;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Website\Models\Website;
use finfo;
use Throwable;

/**
 * Whose name is on a printed invoice or label, and how it is drawn.
 *
 * **Two brands, never mixed.** A storefront order is the Partner's sale: their
 * shop's logo, name, address, phone and email head the page, and Banij appears
 * only in the "Powered by" line at the foot. Every other order — wholesale,
 * manual, API — is Banij's own: Banij's logo and contact details head it.
 *
 * Images are returned as data URIs: the print pages allow no image from
 * anywhere else. Anything unreadable gives no image, and the name stands in;
 * a page is never refused, and never shows a broken image, over a logo.
 */
class PrintBrand
{
    /** Logos above this are not inlined; the name stands in. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** @var list<string> */
    protected const TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/svg+xml'];

    /** @var array<string, string|null> one read per image per request, however many pages use it */
    protected array $images = [];

    public function __construct(
        protected Branding $branding,
        protected ManagedStorage $storage,
        protected CompanyProfile $company,
    ) {}

    /**
     * Whether the order is printed under its Partner's shop rather than Banij.
     */
    public static function isStoreOrder(Order $order): bool
    {
        return $order->source === OrderSource::Website && $order->website_id !== null;
    }

    /**
     * The brand at the head of an order's invoice.
     *
     * @return array{kind: 'store'|'banij', name: string, logo: string|null, address: string|null, phone: string|null, email: string|null, website: string|null, trading_as: string|null}
     */
    public function forOrder(Order $order): array
    {
        $order->loadMissing('website');

        return self::isStoreOrder($order) && $order->website instanceof Website
            ? $this->store($order->website)
            : $this->banij();
    }

    /**
     * A Partner's shop as its own settings describe it.
     *
     * @return array{kind: 'store', name: string, logo: string|null, address: string|null, phone: string|null, email: string|null, website: string|null, trading_as: string|null}
     */
    public function store(Website $website): array
    {
        return [
            'kind' => 'store',
            'name' => trim($website->name),
            'logo' => $this->publicImage($website->logo_path),
            'address' => $this->clean($website->contact_address),
            'phone' => $this->clean($website->contact_phone),
            'email' => $this->clean($website->contact_email),
            'website' => null,
            'trading_as' => null,
        ];
    }

    /**
     * Banij itself: its registered company name ("Trading as" the brand when
     * the two differ), the logo from Admin → Branding (or the shipped one), and
     * the contact lines from Admin → Settings → Company details
     * ({@see CompanyProfile}, which falls back to `config/company.php`).
     *
     * @return array{kind: 'banij', name: string, logo: string|null, address: string|null, phone: string|null, email: string|null, website: string|null, trading_as: string|null}
     */
    public function banij(): array
    {
        $company = $this->company->details();

        return [
            'kind' => 'banij',
            'name' => $company['legal_name'],
            'logo' => $this->banijLogo(),
            'address' => $company['address'],
            'phone' => $company['phone'],
            'email' => $company['email'],
            'website' => $company['website'],
            'trading_as' => strcasecmp($company['trading_name'], $company['legal_name']) === 0 ? null : $company['trading_name'],
        ];
    }

    /**
     * Banij's logo as a data URI: the uploaded one, else the shipped file.
     */
    public function banijLogo(): ?string
    {
        $stored = $this->branding->storedPath(BrandingAsset::Logo);

        if ($stored !== null) {
            $uploaded = $this->publicImage($stored);

            if ($uploaded !== null) {
                return $uploaded;
            }
        }

        return $this->images['default:logo'] ??= $this->inline(@file_get_contents(public_path(ltrim(BrandingAsset::Logo->defaultUrl(), '/'))) ?: null);
    }

    /**
     * A courier's logo as a data URI, by its code; null for a courier without
     * one (the manual courier) or a code Banij does not know.
     */
    public function courierLogo(?string $code): ?string
    {
        $path = $code === null ? null : CourierProviderCode::tryFrom($code)?->logoPath();

        if ($path === null) {
            return null;
        }

        return $this->images['courier:'.$code] ??= $this->inline(@file_get_contents(public_path(ltrim($path, '/'))) ?: null);
    }

    /**
     * Bytes of a recognised image as a data URI; null for anything else.
     */
    public function inline(?string $bytes): ?string
    {
        if ($bytes === null || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        // finfo names an SVG without its XML declaration as text.
        if (in_array($mime, ['text/plain', 'text/xml', 'application/xml'], true) && str_contains($bytes, '<svg')) {
            $mime = 'image/svg+xml';
        }

        return in_array($mime, self::TYPES, true) ? 'data:'.$mime.';base64,'.base64_encode($bytes) : null;
    }

    protected function publicImage(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        if (array_key_exists($path, $this->images)) {
            return $this->images[$path];
        }

        try {
            $bytes = $this->storage->diskForPath($path, StorageVisibility::Public)->get($path);
        } catch (Throwable) {
            $bytes = null;
        }

        return $this->images[$path] = $this->inline(is_string($bytes) ? $bytes : null);
    }

    protected function clean(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
