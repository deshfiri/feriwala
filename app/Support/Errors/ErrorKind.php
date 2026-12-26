<?php

namespace App\Support\Errors;

/**
 * Why someone could not do or reach something, as the error pop-up explains
 * it. Each kind has its own title, reason and what-to-do in lang/{en,bn}/errors.php,
 * and may suggest one action ({@see ErrorAction}).
 */
enum ErrorKind: string
{
    // Restrictions: the request was understood and refused for a reason the person can act on.
    case PackageExpired = 'package_expired';
    case PackageFeature = 'package_feature';
    case PackageLimit = 'package_limit';
    case WrongAccount = 'wrong_account';
    case Permission = 'permission';
    // An administrator viewing a partner's dashboard: this browser is signed in as the partner.
    case ViewingAsPartner = 'viewing_as_partner';
    case AccountInactive = 'account_inactive';
    case AccountUnverified = 'account_unverified';
    case SupplierNotApproved = 'supplier_not_approved';
    // One feature staff stopped for this account (D137); the rest of the account works.
    case FeatureRestricted = 'feature_restricted';
    case InsufficientBalance = 'insufficient_balance';
    case WebsiteExpired = 'website_expired';
    case Kyc = 'kyc';
    case Payment = 'payment';
    case Integration = 'integration';
    case Refused = 'refused';
    case Validation = 'validation';

    // HTTP failures.
    case BadRequest = 'bad_request';
    case NotFound = 'not_found';
    case MethodNotAllowed = 'method_not_allowed';
    case SessionExpired = 'session_expired';
    case TooManyRequests = 'too_many_requests';
    case PayloadTooLarge = 'payload_too_large';
    case Server = 'server';
    case BadGateway = 'bad_gateway';
    case Unavailable = 'unavailable';
    case GatewayTimeout = 'gateway_timeout';
    case HttpVersion = 'http_version';

    /** A fault on our side: it gets a reference to quote and is written to the error log. */
    public function isTechnical(): bool
    {
        return in_array($this, [self::Server, self::BadGateway, self::Unavailable, self::GatewayTimeout, self::HttpVersion, self::Integration], true);
    }

    /** Whether trying the same thing again soon could work. */
    public function isRetryable(): bool
    {
        return $this->isTechnical() || in_array($this, [self::TooManyRequests, self::SessionExpired, self::Payment], true);
    }

    /** The icon family the pop-up shows: lock, wallet, warning, … */
    public function tone(): string
    {
        return match ($this) {
            self::PackageExpired, self::PackageFeature, self::PackageLimit => 'package',
            self::Permission, self::WrongAccount, self::ViewingAsPartner, self::FeatureRestricted => 'lock',
            self::AccountInactive, self::AccountUnverified, self::SupplierNotApproved, self::Kyc => 'account',
            self::InsufficientBalance, self::Payment => 'wallet',
            self::NotFound => 'search',
            self::SessionExpired, self::TooManyRequests => 'time',
            self::Validation, self::Refused, self::BadRequest, self::MethodNotAllowed, self::PayloadTooLarge, self::WebsiteExpired => 'warning',
            default => 'server',
        };
    }

    public static function forStatus(int $status): self
    {
        return match ($status) {
            400 => self::BadRequest,
            401, 403 => self::Permission,
            404, 410 => self::NotFound,
            405 => self::MethodNotAllowed,
            413 => self::PayloadTooLarge,
            419 => self::SessionExpired,
            422 => self::Validation,
            429 => self::TooManyRequests,
            502 => self::BadGateway,
            503 => self::Unavailable,
            504 => self::GatewayTimeout,
            505 => self::HttpVersion,
            default => $status >= 500 ? self::Server : self::BadRequest,
        };
    }
}
