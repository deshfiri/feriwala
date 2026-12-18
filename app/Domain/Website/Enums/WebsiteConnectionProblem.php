<?php

namespace App\Domain\Website\Enums;

use App\Domain\Website\Data\WebhookAnswer;

/**
 * What is wrong with a store's webhook, in one word (D84): read from how the
 * store, or the road to it, answered an update.
 *
 * Some only a person can put right, and are shown as such at once rather than
 * after hours of retries: a secret that does not match, a store that moved or
 * is gone, hosting that blocks Banij, an address that points nowhere public, a
 * certificate that fails, or a store that cannot read its own orders from
 * Banij. The rest come and go (a timeout, a moment's server error) and only
 * count when they last.
 */
enum WebsiteConnectionProblem: string
{
    case SecretMismatch = 'secret_mismatch';
    case Moved = 'moved';
    case NotFound = 'not_found';
    case Blocked = 'blocked';
    case StoreReadBack = 'store_read_back';
    case AddressRefused = 'address_refused';
    case Tls = 'tls';
    case DnsLookup = 'dns_lookup';
    case Timeout = 'timeout';
    case Unreachable = 'unreachable';
    case ServerError = 'server_error';
    case Other = 'other';

    /** Problems only a person can put right. */
    public function needsAPerson(): bool
    {
        return in_array($this, [
            self::SecretMismatch, self::Moved, self::NotFound, self::Blocked,
            self::StoreReadBack, self::AddressRefused, self::Tls,
        ], true);
    }

    /**
     * What an answer that did not land says is wrong, or null when it landed or
     * there was nothing to send to.
     */
    public static function of(WebhookAnswer $answer, WebhookEvent $event): ?self
    {
        if ($answer->landed() || $answer->error === WebhookAnswer::NO_ENDPOINT) {
            return null;
        }

        $status = $answer->status;
        $text = strtolower((string) $answer->excerpt.' '.(string) $answer->error);

        return match (true) {
            $answer->error === WebhookAnswer::ADDRESS_REFUSED => self::AddressRefused,
            $answer->error === WebhookAnswer::DNS_LOOKUP_FAILED => self::DnsLookup,
            $answer->refusedSignature() => self::SecretMismatch,
            $status !== null && $status >= 300 && $status < 400 => self::Moved,
            $status === 404 || $status === 405 || $status === 410 => self::NotFound,
            $status === 503 && str_contains($text, 'try_again') && $event->concernsAnOrder() => self::StoreReadBack,
            // Refused on purpose; a host's own limits (429, 508) pass by themselves.
            in_array($status, [403, 406], true)
                || str_contains($text, 'mod_security') || str_contains($text, 'imunify')
                || str_contains($text, 'error code: 1020') => self::Blocked,
            $status === null && (str_contains($text, 'curl error 60') || str_contains($text, 'curl error 35')
                || str_contains($text, 'curl error 51')) => self::Tls,
            $status === null && (str_contains($text, 'curl error 28') || str_contains($text, 'timed out')) => self::Timeout,
            $status === null => self::Unreachable,
            $status >= 500 => self::ServerError,
            default => self::Other,
        };
    }
}
