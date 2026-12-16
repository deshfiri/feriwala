<?php

namespace App\Domain\Storage\Actions;

use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Data\DirectUpload;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\R2StorageSettings;
use App\Integrations\Storage\R2Manager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Finds out whether a browser on this site can send a file straight to the R2
 * bucket, and remembers the answer (D73).
 *
 * By doing it, from end to end, with a file of its own: ask for an address, ask
 * R2's leave as a browser does, send the file, read it back, give it a place and
 * take it away again. And by doing it wrong: R2 has to refuse another type or
 * another length than the address was signed for, and a file that changed after
 * it was read. Nothing is taken from what R2 is said to support.
 *
 * R2 takes a file from a web page only when the bucket says that page's site may
 * send one (its CORS policy). When that is what is missing, the rule is added,
 * where Banij's R2 key may; where it may not, Storage settings shows the rule to
 * paste into Cloudflare.
 *
 * Until the answer is yes nothing is refused: files reach R2 through the server.
 */
class CheckDirectUploads
{
    private const OK = 'ok';

    /** The bucket does not let this site's pages send files. */
    public const NOT_ALLOWED = 'not_allowed';

    /** R2 did not do one of the things straight uploads rest on. */
    private const NOT_ACCEPTED = 'not_accepted';

    /** R2 could not be asked, which says nothing about the bucket. */
    private const UNREACHABLE = 'unreachable';

    /** The smallest PNG there is: a file like those people send. */
    private const PICTURE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function __construct(
        protected DirectUploads $uploads,
        protected ManagedStorage $storage,
        protected R2StorageSettings $r2Settings,
        protected R2Manager $r2,
        protected SettingsRepository $settings,
        protected Http $http,
    ) {}

    /**
     * @param  int  $waitSeconds  between tries after the rule was added: R2 takes a moment to follow it
     * @param  int  $tries  how many
     * @return array{ok: bool, reason: string|null, rule_added: bool}
     */
    public function handle(int $waitSeconds = 3, int $tries = 5): array
    {
        if (! $this->r2Settings->isAvailable()) {
            return ['ok' => false, 'reason' => self::say('r2_off'), 'rule_added' => false];
        }

        $origin = DirectUploads::origin();
        [$outcome, $sized] = $this->look($origin);
        $added = false;

        if ($outcome === self::NOT_ALLOWED) {
            $added = $this->r2->allowUploadsFrom($this->r2Settings->toR2ManagerCredentials(), $origin);

            for ($try = 0; $added && $outcome !== self::OK && $try < $tries; $try++) {
                if ($waitSeconds > 0) {
                    sleep($waitSeconds);
                }

                [$outcome, $sized] = $this->look($origin);
            }
        }

        // R2 could not be asked just now: what was seen of this bucket stands.
        if ($outcome !== self::UNREACHABLE || ! $this->uploads->isReady()) {
            $this->settings->define(DirectUploads::SETTING, 'storage', SettingType::Json, label: 'Files go from the browser straight to R2');
            $this->settings->set(DirectUploads::SETTING, [
                'for' => $this->uploads->subject(),
                'ok' => $outcome === self::OK,
                'sized' => $sized,
                // The word for it, not the sentence: it is read in the reader's language.
                'reason' => $outcome === self::OK ? null : $outcome,
                'rule_added' => $added,
                'checked_at' => now()->toIso8601String(),
            ]);
        }

        return ['ok' => $this->uploads->isReady(), 'reason' => self::say($outcome, $added), 'rule_added' => $added];
    }

    /**
     * With the file's length in the signature, and only if R2 will not have that,
     * without it: the length is checked again when the file is read back.
     *
     * @return array{0: string, 1: bool}
     */
    protected function look(string $origin): array
    {
        $outcome = $this->rehearse($origin, sized: true);

        return $outcome === self::NOT_ACCEPTED
            ? [$this->rehearse($origin, sized: false), false]
            : [$outcome, true];
    }

    protected function rehearse(string $origin, bool $sized): string
    {
        $bytes = (string) base64_decode(self::PICTURE);
        $session = Str::random(40);
        $received = null;
        $kept = DirectUploads::folder().'/check-'.Str::random(16).'.png';
        $waiting = [];

        try {
            $address = $this->uploads->accept('check.png', 'image/png', strlen($bytes), $session, $sized);
            $waiting[] = $this->uploads->describe($address['receipt'])['key'] ?? null;

            // What a browser asks first.
            $leave = $this->http->timeout(15)->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'PUT',
                'Access-Control-Request-Headers' => implode(',', array_map(strtolower(...), array_keys($address['headers']))),
            ])->send('OPTIONS', $address['url']);

            if ($leave->serverError()) {
                return self::UNREACHABLE;
            }

            if (! $leave->successful() || ! $this->permits($leave, $origin) || ! $this->grants($leave, array_keys($address['headers']))) {
                return self::NOT_ALLOWED;
            }

            // Another type, and another length, than it was signed for.
            $wrong = [$this->send($address['url'], [...$address['headers'], 'Content-Type' => 'text/html'], $bytes, $origin)];

            if ($sized) {
                $wrong[] = $this->send($address['url'], $address['headers'], $bytes.'and more', $origin);
            }

            foreach ($wrong as $answer) {
                if ($answer->serverError()) {
                    return self::UNREACHABLE;
                }

                if ($answer->successful()) {
                    return self::NOT_ACCEPTED;
                }
            }

            $sent = $this->send($address['url'], $address['headers'], $bytes, $origin);

            if (! $sent->successful()) {
                return $sent->serverError() ? self::UNREACHABLE : self::NOT_ACCEPTED;
            }

            if (! $this->permits($sent, $origin)) {
                return self::NOT_ALLOWED;
            }

            $received = $this->uploads->receive($address['receipt'], $session);
            $changed = new DirectUpload($received->getPathname(), 'check.png', 'image/png', $received->key, '"00000000000000000000000000000000"');
            $waiting[] = $kept;

            return ! $this->storage->moveWithin($changed, $kept) && $this->storage->moveWithin($received, $kept) && $this->storage->resolveNamedDisk('r2')->get($kept) === $bytes
                ? self::OK
                : self::NOT_ACCEPTED;
        } catch (DirectUploadRefused) {
            return self::NOT_ACCEPTED;
        } catch (ConnectionException $exception) {
            $this->note($exception);

            return self::UNREACHABLE;
        } catch (Throwable $exception) {
            $this->note($exception);

            return self::NOT_ACCEPTED;
        } finally {
            if ($received !== null) {
                @unlink($received->getPathname());
            }

            rescue(fn () => $this->storage->resolveNamedDisk('r2')->delete(array_filter($waiting)), report: false);
        }
    }

    /** @param  array<string, string>  $headers */
    protected function send(string $url, array $headers, string $bytes, string $origin): Response
    {
        return $this->http->timeout(15)
            ->withHeaders([...$headers, 'Origin' => $origin])
            ->withBody($bytes, $headers['Content-Type'])
            ->put($url);
    }

    protected function permits(Response $answer, string $origin): bool
    {
        $allowed = (string) $answer->header('Access-Control-Allow-Origin');

        return $allowed === '*' || rtrim($allowed, '/') === $origin;
    }

    /**
     * Whether what was asked first gives leave for the rest, as a browser reads
     * it: to send a file, with these headers.
     *
     * @param  list<string>  $headers
     */
    protected function grants(Response $answer, array $headers): bool
    {
        $words = fn (string $header): array => array_map(fn (string $word) => strtolower(trim($word)), explode(',', (string) $answer->header($header)));
        $methods = $words('Access-Control-Allow-Methods');
        $allowed = $words('Access-Control-Allow-Headers');

        return array_intersect(['put', '*'], $methods) !== []
            && (in_array('*', $allowed, true) || array_diff(array_map(strtolower(...), $headers), $allowed) === []);
    }

    /** Logged without the signed address, which holds the R2 key's ID. */
    protected function note(Throwable $exception): void
    {
        report(new RuntimeException('Checking straight uploads to R2 failed: '.class_basename($exception).': '.Str::limit(Str::before($exception->getMessage(), '?'), 300)));
    }

    /** What a check found, in the reader's language; null when there is nothing to say. */
    public static function say(?string $outcome, bool $ruleAdded = false): ?string
    {
        return match ($outcome) {
            null, self::OK => null,
            self::NOT_ALLOWED => trans_choice($ruleAdded ? 'uploads.check.rule_added' : 'uploads.check.not_allowed', 1),
            default => trans_choice("uploads.check.{$outcome}", 1),
        };
    }
}
