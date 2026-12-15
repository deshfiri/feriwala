<?php

namespace App\Domain\Storage\Actions;

use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\R2StorageSettings;
use App\Integrations\Storage\R2Manager;
use Illuminate\Http\Client\Factory as Http;
use Throwable;

/**
 * Finds out whether a browser on this site can send a file straight to the R2
 * bucket, and remembers the answer (D71).
 *
 * R2 takes a file from a web page only when the bucket says that page's site
 * may send one (its CORS policy). So this does what a browser would: asks for
 * leave, then sends a small file to a signed address, and looks for R2's
 * permission in both answers. When it is missing, the policy is added for the
 * person, where Banij's R2 key is allowed to; where it is not, the Storage
 * settings page shows the rule to paste into Cloudflare.
 *
 * Until the answer is yes nothing is refused: files reach R2 through the server.
 */
class CheckDirectUploads
{
    public function __construct(
        protected DirectUploads $uploads,
        protected ManagedStorage $storage,
        protected R2StorageSettings $r2Settings,
        protected R2Manager $r2,
        protected SettingsRepository $settings,
        protected Http $http,
    ) {}

    /**
     * @param  int  $waitSeconds  between tries after the policy was added: R2 takes a moment to follow it
     * @return array{ok: bool, reason: string|null, rule_added: bool}
     */
    public function handle(int $waitSeconds = 3): array
    {
        if (! $this->r2Settings->isAvailable()) {
            return ['ok' => false, 'reason' => $this->say('r2_off'), 'rule_added' => false];
        }

        $origin = DirectUploads::origin();
        $reason = $this->refusal($origin);
        $added = false;

        if ($reason !== null) {
            $added = $this->r2->allowUploadsFrom($this->r2Settings->toR2ManagerCredentials(), $origin);

            for ($try = 0; $added && $reason !== null && $try < 5; $try++) {
                if ($waitSeconds > 0) {
                    sleep($waitSeconds);
                }

                $reason = $this->refusal($origin);
            }
        }

        $this->settings->define(
            DirectUploads::SETTING,
            'storage',
            SettingType::Json,
            label: 'Files go from the browser straight to R2',
        );
        $this->settings->set(DirectUploads::SETTING, [
            'for' => $this->uploads->subject(),
            'ok' => $reason === null,
            'reason' => $reason,
            'checked_at' => now()->toIso8601String(),
        ]);

        return ['ok' => $reason === null, 'reason' => $reason, 'rule_added' => $added];
    }

    /** Why a browser could not send a file, or null when it can. */
    protected function refusal(string $origin): ?string
    {
        $key = DirectUploads::folder().'/check-'.bin2hex(random_bytes(8)).'.txt';
        $type = 'text/plain';

        try {
            $address = $this->uploads->addressFor($key, $type);

            $asked = $this->http->timeout(15)->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'PUT',
                'Access-Control-Request-Headers' => 'content-type',
            ])->send('OPTIONS', $address);

            if (! $asked->successful() || ! $this->permits((string) $asked->header('Access-Control-Allow-Origin'), $origin)) {
                return $this->say('not_allowed');
            }

            $sent = $this->http->timeout(15)
                ->withHeaders(['Origin' => $origin])
                ->withBody('Banij checks that files can be sent here.', $type)
                ->put($address);

            if (! $sent->successful()) {
                return $this->say('not_accepted', ['status' => $sent->status()]);
            }

            $this->storage->resolveNamedDisk('r2')->delete($key);

            return $this->permits((string) $sent->header('Access-Control-Allow-Origin'), $origin) ? null : $this->say('not_allowed');
        } catch (Throwable $exception) {
            report($exception);

            return $this->say('unreachable');
        }
    }

    /** @param  array<string, int|string>  $replace */
    protected function say(string $reason, array $replace = []): string
    {
        return trans_choice("uploads.check.{$reason}", 1, $replace);
    }

    protected function permits(string $allowed, string $origin): bool
    {
        return $allowed === '*' || rtrim($allowed, '/') === $origin;
    }
}
