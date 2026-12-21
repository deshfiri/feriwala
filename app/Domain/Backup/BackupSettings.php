<?php

namespace App\Domain\Backup;

use App\Domain\Settings\SettingsRepository;

/**
 * Where the nightly copy of the database goes, as entered in Admin → Backups
 * (D97): a Cloudflare R2 bucket of its own, and the password every copy is
 * locked with.
 *
 * The keys and the password are encrypted at rest and never sent to a screen:
 * a controller asks whether they are set, not what they are.
 */
class BackupSettings
{
    public const ENABLED = 'backup.enabled';

    public const ENDPOINT = 'backup.r2.endpoint';

    public const BUCKET = 'backup.r2.bucket';

    public const ACCESS_KEY_ID = 'backup.r2.access_key_id';

    public const SECRET_ACCESS_KEY = 'backup.r2.secret_access_key';

    public const PASSWORD = 'backup.password';

    public const KEEP_DAYS = 'backup.keep_days';

    public function __construct(
        protected SettingsRepository $settings,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) $this->settings->get(self::ENABLED, false);
    }

    public function endpoint(): ?string
    {
        return $this->text(self::ENDPOINT);
    }

    public function bucket(): ?string
    {
        return $this->text(self::BUCKET);
    }

    public function accessKeyId(): ?string
    {
        return $this->text(self::ACCESS_KEY_ID);
    }

    public function secretAccessKey(): ?string
    {
        return $this->text(self::SECRET_ACCESS_KEY);
    }

    public function password(): ?string
    {
        return $this->text(self::PASSWORD);
    }

    /** How many days a copy stays in the bucket before it is deleted. */
    public function keepDays(): int
    {
        $days = $this->settings->get(self::KEEP_DAYS);

        return is_numeric($days)
            ? min((int) config('backup.keep_days.max'), max((int) config('backup.keep_days.min'), (int) $days))
            : (int) config('backup.keep_days.default');
    }

    public function isConfigured(): bool
    {
        return $this->endpoint() !== null
            && $this->bucket() !== null
            && $this->accessKeyId() !== null
            && $this->secretAccessKey() !== null
            && $this->password() !== null;
    }

    /** Whether a copy can be made and will be tonight. */
    public function isReady(): bool
    {
        return $this->isEnabled() && $this->isConfigured();
    }

    /**
     * The shape R2Manager builds a connection from. A field left blank on the
     * form keeps what is saved.
     *
     * @param  array<string, mixed>  $fields
     * @return array{account_id: ?string, access_key_id: ?string, secret_access_key: ?string, bucket: ?string, endpoint: ?string, region: string, public_domain: ?string, default_visibility: string}
     */
    public function connection(array $fields = []): array
    {
        $given = fn (string $name, ?string $saved): ?string => is_string($fields[$name] ?? null) && trim($fields[$name]) !== '' ? trim($fields[$name]) : $saved;

        return [
            'account_id' => null,
            'access_key_id' => $given('access_key_id', $this->accessKeyId()),
            'secret_access_key' => $given('secret_access_key', $this->secretAccessKey()),
            'bucket' => $given('bucket', $this->bucket()),
            'endpoint' => $given('endpoint', $this->endpoint()),
            'region' => 'auto',
            'public_domain' => null,
            'default_visibility' => 'private',
        ];
    }

    protected function text(string $key): ?string
    {
        $value = $this->settings->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
