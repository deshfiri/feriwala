<?php

namespace App\Domain\Risk\Courier;

use RuntimeException;

/**
 * A courier service that could not be asked, or did not answer sensibly. Says
 * why in one word and carries nothing the service sent.
 */
class CourierHistoryUnavailable extends RuntimeException
{
    public const CREDENTIALS = 'credentials';

    public const BUSY = 'busy';

    public const UNREACHABLE = 'unreachable';

    public const UNEXPECTED = 'unexpected';

    public function __construct(public readonly string $why)
    {
        parent::__construct('Courier history unavailable: '.$why);
    }

    public static function fromStatus(int $status): self
    {
        return new self(match (true) {
            in_array($status, [401, 403], true) => self::CREDENTIALS,
            $status === 429 => self::BUSY,
            $status >= 500 => self::UNREACHABLE,
            default => self::UNEXPECTED,
        });
    }

    public function label(): string
    {
        return __('fraud.courier.errors.'.$this->why);
    }
}
