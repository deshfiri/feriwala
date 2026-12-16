<?php

namespace App\Integrations\Storage;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * Takes only so many bytes and then no more, which ends the transfer that is
 * writing to it. What somebody put in the bucket may unpack to far more than its
 * own length, so the length asked for is not enough to go by (D73).
 */
class CappedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private int $taken = 0;

    private bool $full = false;

    public function __construct(private StreamInterface $stream, private readonly int $most) {}

    /** Whether more was offered than it takes. */
    public function isFull(): bool
    {
        return $this->full;
    }

    public function write(string $string): int
    {
        if ($this->full = $this->full || $this->taken + strlen($string) > $this->most) {
            return 0;
        }

        $written = $this->stream->write($string);
        $this->taken += $written;

        return $written;
    }
}
