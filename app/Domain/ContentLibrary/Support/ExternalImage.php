<?php

namespace App\Domain\ContentLibrary\Support;

use App\Integrations\Store\Exceptions\StorePlatformException;
use App\Integrations\Store\Support\OutboundAddressGuard;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * A picture released by its address on another website (D123).
 *
 * Banij keeps the address, never the picture: it is looked at when staff save
 * it, and fetched again for a Partner's download, a ZIP and the small picture of
 * a list. The address is typed in by staff, so every call goes only to a public
 * address checked just before it ({@see OutboundAddressGuard}), each redirect is
 * checked as a new address, and a picture is what its first bytes say it is,
 * never what its address or its server claims.
 */
class ExternalImage
{
    /** What a picture's link may give, and the ending its download is saved with. */
    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Larger than any poster needs, and no more than a worker should hold. */
    public const MOST_BYTES = 30 * 1024 * 1024;

    public const USER_AGENT = 'Banij-Content-Library/1.0 (+https://hub.banij.co)';

    private const REDIRECTS = 3;

    private const CHUNK = 65536;

    public function __construct(
        protected OutboundAddressGuard $guard,
        protected HttpFactory $http,
    ) {}

    /**
     * What the address gives now: its type, from no more than its first bytes.
     *
     * @throws InvalidArgumentException saying why not, for the person who typed it
     */
    public function check(string $url): string
    {
        [$mime, $body] = $this->open($url, 20);
        $body->close();

        return $mime;
    }

    /**
     * The picture copied to a file on this server, for as long as it is needed:
     * whoever asks for it deletes the file.
     *
     * @return array{path: string, mime: string}
     *
     * @throws InvalidArgumentException when the address gives no picture now
     */
    public function copy(string $url): array
    {
        [$mime, $body, $head] = $this->open($url, 120);
        $path = (string) tempnam(sys_get_temp_dir(), 'banij-link-');
        $to = fopen($path, 'wb');

        try {
            if ($to === false) {
                throw new InvalidArgumentException(self::why('unreachable', $url));
            }

            $taken = (int) fwrite($to, $head);

            while (! $body->eof()) {
                $chunk = $body->read(self::CHUNK);
                $taken += strlen($chunk);

                if ($taken > self::MOST_BYTES) {
                    throw new InvalidArgumentException(self::why('too_large', $url));
                }

                fwrite($to, $chunk);
            }
        } catch (Throwable $failure) {
            @unlink($path);

            throw $failure instanceof InvalidArgumentException ? $failure : new InvalidArgumentException(self::why('unreachable', $url), 0, $failure);
        } finally {
            if (is_resource($to)) {
                fclose($to);
            }

            $body->close();
        }

        return ['path' => $path, 'mime' => $mime];
    }

    /** The type of a picture from its first bytes; null for anything else. */
    public static function sniff(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            strlen($head) >= 12 && str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    /** The ending a picture of this type is saved with. */
    public static function extension(?string $mime): string
    {
        return self::TYPES[(string) $mime] ?? 'jpg';
    }

    /**
     * The answer, past its redirects, with the type its first bytes say and the
     * rest of it still to be read.
     *
     * @return array{0: string, 1: StreamInterface, 2: string}
     *
     * @throws InvalidArgumentException
     */
    protected function open(string $url, int $seconds): array
    {
        $at = $url;

        for ($hop = 0; ; $hop++) {
            $response = $this->ask($at, $url, $seconds);

            if (! $response->redirect()) {
                break;
            }

            $location = trim($response->header('Location'));
            $response->toPsrResponse()->getBody()->close();

            if ($hop >= self::REDIRECTS || $location === '') {
                throw new InvalidArgumentException(self::why('unreachable', $url));
            }

            $at = (string) UriResolver::resolve(new Uri($at), new Uri($location));
        }

        if (! $response->successful()) {
            $response->toPsrResponse()->getBody()->close();

            throw new InvalidArgumentException(self::why('unreachable', $url));
        }

        $length = $response->header('Content-Length');
        $body = $response->toPsrResponse()->getBody();

        if (is_numeric($length) && (int) $length > self::MOST_BYTES) {
            $body->close();

            throw new InvalidArgumentException(self::why('too_large', $url));
        }

        $head = '';

        try {
            while (strlen($head) < 12 && ! $body->eof()) {
                $head .= $body->read(12 - strlen($head));
            }
        } catch (Throwable $failure) {
            $body->close();

            throw new InvalidArgumentException(self::why('unreachable', $url), 0, $failure);
        }

        $mime = self::sniff($head);

        if ($mime === null) {
            $body->close();

            throw new InvalidArgumentException(self::why('not_image', $url));
        }

        return [$mime, $body, $head];
    }

    /** One call to one checked address, nothing followed. */
    protected function ask(string $at, string $typed, int $seconds): Response
    {
        $parts = parse_url($at);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException(self::why('unreachable', $typed));
        }

        try {
            $address = $this->guard->addressFor($host);
        } catch (StorePlatformException) {
            throw new InvalidArgumentException(self::why('unreachable', $typed));
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $pinned = $host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address);

        try {
            /*
             * Through cURL, never PHP's own streams: only cURL keeps to the
             * address that was checked (CURLOPT_RESOLVE), where a second lookup
             * of the name could be answered with this server's own network.
             * cURL also holds the whole call to the time allowed, and stops
             * reading past the most a picture may be.
             */
            return $this->http
                ->setHandler(new CurlHandler)
                ->connectTimeout(5)
                ->timeout($seconds)
                ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => 'image/webp,image/png,image/jpeg,image/*;q=0.8'])
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [
                        CURLOPT_RESOLVE => [$pinned],
                        CURLOPT_MAXFILESIZE_LARGE => self::MOST_BYTES,
                        CURLOPT_NOPROGRESS => false,
                        CURLOPT_XFERINFOFUNCTION => static fn ($handle, int $expected, int $received): int => $received > self::MOST_BYTES ? 1 : 0,
                    ],
                ])
                ->get($at);
        } catch (Throwable $failure) {
            throw new InvalidArgumentException(self::why(self::stoppedForSize($failure) ? 'too_large' : 'unreachable', $typed), 0, $failure);
        }
    }

    /** Whether cURL stopped the call because the picture is larger than allowed. */
    protected static function stoppedForSize(Throwable $failure): bool
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException || $cause instanceof ConnectException) {
                $errno = $cause->getHandlerContext()['errno'] ?? null;

                // CURLE_FILESIZE_EXCEEDED, or CURLE_ABORTED_BY_CALLBACK from the cap above.
                return in_array($errno, [63, 42], true);
            }
        }

        return false;
    }

    /** Why, with the address shortened enough to read in a message. */
    protected static function why(string $reason, string $url): string
    {
        return (string) __('content_library.errors.image_link_'.$reason, [
            'link' => Str::limit($url, 90),
            'size' => (int) (self::MOST_BYTES / 1024 / 1024).' MB',
        ]);
    }
}
