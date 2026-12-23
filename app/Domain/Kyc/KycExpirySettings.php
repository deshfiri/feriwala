<?php

namespace App\Domain\Kyc;

use App\Domain\Settings\SettingsRepository;

/**
 * When Banij asks a verified account to verify again, under Settings → KYC
 * (Project Owner, 2026-12-23):
 *
 *  - once a document expires, and for which documents (D111). On by default
 *    for the three that carry an expiry date: passport, driving licence and
 *    trade licence.
 *  - once a document or section becomes required that the account was not
 *    verified with (D114). On by default.
 */
class KycExpirySettings
{
    public const ASKS_AGAIN = 'kyc.expired_documents_ask_again';

    public const DOCUMENTS = 'kyc.expired_documents';

    public const NEWLY_REQUIRED = 'kyc.newly_required_ask_again';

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

    /** Whether a document made required is asked of accounts verified without it (D114). */
    public function asksForNewlyRequired(): bool
    {
        $value = $this->settings->get(self::NEWLY_REQUIRED);

        return $value === null ? true : (bool) $value;
    }

    /** Whether one document is asked for again once it expires. */
    public function covers(string $document): bool
    {
        return $this->asksAgain() && in_array($document, $this->documents(), true);
    }
}
