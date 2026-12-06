<?php

namespace App\Domain\Billing\Documents;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Settings\Branding;
use App\Domain\Settings\CompanyProfile;
use App\Domain\Settings\Enums\BrandingAsset;
use App\Domain\Settings\PrintBrand;
use Throwable;

/**
 * Who issued an invoice or receipt, and who it is addressed to.
 *
 * One answer for the screen and the PDF, so the two copies of a document can
 * never name different parties. The issuer is Banij's legal entity from
 * {@see CompanyProfile}; the customer is the business account, its owner as
 * the contact, and the billing address on file.
 */
class BillingParties
{
    public function __construct(
        protected CompanyProfile $company,
        protected Branding $branding,
        protected PrintBrand $print,
        protected CollectPayerAddress $payerAddress,
    ) {}

    /**
     * The issuer. `$embedLogo` gives the logo as a data URI, for a PDF that
     * may not load anything from anywhere; otherwise it is the public address.
     *
     * @return array{legal_name: string, trading_name: string, trading_as: string|null, address: string|null, phone: string|null, email: string|null, website: string|null, bin: string|null, tin: string|null, trade_licence: string|null, document_note: string|null, logo: string|null, accent: string}
     */
    public function issuer(bool $embedLogo = false): array
    {
        $details = $this->company->details();

        return [
            ...$details,

            // "Trading as" only says something when the two names differ.
            'trading_as' => strcasecmp($details['trading_name'], $details['legal_name']) === 0
                ? null
                : $details['trading_name'],
            'logo' => $embedLogo ? $this->print->banijLogo() : $this->branding->url(BrandingAsset::Logo),
            'accent' => $this->branding->accent()->hex(),
        ];
    }

    /**
     * The customer, as the document addresses them.
     *
     * @return array{name: string, contact: string|null, email: string|null, phone: string|null, address: list<string>}
     */
    public function customer(BusinessAccount $account): array
    {
        $account->loadMissing('owner');
        $owner = $account->owner;

        try {
            $address = $this->payerAddress->current($account);
        } catch (Throwable) {
            $address = [];
        }

        $contact = $owner?->name;

        return [
            'name' => $account->name,
            // The owner's name only when it adds something to the business's.
            'contact' => is_string($contact) && strcasecmp($contact, $account->name) !== 0 ? $contact : null,
            'email' => $account->business_email ?? $owner?->email,
            'phone' => $account->business_mobile ?? $owner?->mobile,
            'address' => array_values(array_filter([
                $address['line_1'] ?? null,
                implode(', ', array_filter([$address['area'] ?? null, $address['district'] ?? null])),
            ], fn (?string $line) => is_string($line) && trim($line) !== '')),
        ];
    }
}
