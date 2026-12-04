<?php

namespace App\Integrations\Courier\Booking;

use RuntimeException;

/**
 * Why a courier did not book a parcel, as a fixed kind staff can read. Where
 * the courier explained (a field it refused), its own short words come along.
 *
 * Some failures leave the parcel's fate unknown: the request was sent and no
 * readable answer came back. Those are never treated as "not booked".
 */
class ParcelBookingFailed extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const CREDENTIALS = 'credentials';

    public const REFUSED = 'refused';

    public const AREA_NOT_FOUND = 'area_not_found';

    public const BUSY = 'busy';

    public const UNREACHABLE = 'unreachable';

    public const TIMEOUT = 'timeout';

    public const SERVER_ERROR = 'server_error';

    public const UNEXPECTED = 'unexpected';

    /** Sent, but no readable answer: the parcel may exist at the courier. */
    public const UNKNOWN_OUTCOME = [self::TIMEOUT, self::SERVER_ERROR, self::UNEXPECTED];

    public function __construct(public readonly string $kind, public readonly ?string $detail = null)
    {
        parent::__construct($kind);
    }

    public function outcomeIsUnknown(): bool
    {
        return in_array($this->kind, self::UNKNOWN_OUTCOME, true);
    }

    /** For staff: the fixed reason, then the courier's own words when it gave any. */
    public function label(): string
    {
        $reason = __('courier.parcels.errors.'.$this->kind);

        return $this->detail === null ? $reason : $reason.' '.$this->detail;
    }
}
