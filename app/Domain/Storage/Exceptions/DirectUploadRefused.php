<?php

namespace App\Domain\Storage\Exceptions;

use RuntimeException;

/**
 * A file a form sends through Cloudflare R2 that Banij will not take (D71): it is
 * more than the form takes, it never arrived whole, it has waited too long, or it
 * is somebody else's.
 */
class DirectUploadRefused extends RuntimeException
{
    public const NOT_RECEIVED = 'not_received';

    public const TOO_LARGE = 'too_large';

    public const TOO_MANY = 'too_many';

    /** More than one form may bring, though each file would do. */
    public const TOO_MUCH = 'too_much';

    public const WRONG_TYPE = 'wrong_type';

    /** @param  int  $most  the number the sentence names: megabytes, or files */
    public function __construct(public readonly string $reason = self::NOT_RECEIVED, public readonly int $most = 0)
    {
        parent::__construct(trans_choice("uploads.{$reason}", $most, ['most' => $most]));
    }

    /** One refusal for a page's data, or back from it: only words this class knows. */
    public static function known(mixed $reason, mixed $most): self
    {
        return in_array($reason, [self::TOO_LARGE, self::TOO_MANY, self::TOO_MUCH, self::WRONG_TYPE], true)
            ? new self($reason, is_int($most) ? $most : 0)
            : new self;
    }
}
