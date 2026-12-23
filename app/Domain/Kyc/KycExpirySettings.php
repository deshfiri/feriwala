<?php

namespace App\Domain\Kyc;

use App\Domain\Settings\SettingsRepository;

/**
 * Whether Banij asks for a document again once it expires, and for which
 * documents (Project Owner, 2026-12-23; D111).
 *
 * On by default for the three documents that carry an expiry date: passport,
 * driving licence and trade licence. Staff switch it off, or leave a document
 * out, under Settings → KYC.
 */
class KycExpirySettings
{
    public const ASKS_AGAIN = 'kyc.expired_documents_ask_again';

    public const DOCUMENTS = 'kyc.expired_documents';

    /** The documents that can expire, as {@see IdentityDocuments} names them. */
    public const EXPIRING = [
        IdentityDocuments::PASSPORT,
        IdentityDocuments::DRIVING_LICENCE,
        IdentityDocuments::TRADE_LICENCE,
    ];

    public function __construct(
        protected SettingsRepository $settings,
    ) {}

    public function asksAgain(): bool
    {
        $value = $this->settings->get(self::ASKS_AGAIN);

        return $value === null ? true : (bool) $value;
    }

    /**
     * The documents asked for again when they expire.
     *
     * @return list<string>
     */
    public function documents(): array
    {
        $value = $this->settings->get(self::DOCUMENTS);

        if (! is_array($value)) {
            return self::EXPIRING;
        }

        return array_values(array_intersect(self::EXPIRING, $value));
    }

    /** Whether one document is asked for again once it expires. */
    public function covers(string $document): bool
    {
        return $this->asksAgain() && in_array($document, $this->documents(), true);
    }
}
