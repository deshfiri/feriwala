<?php

namespace App\Domain\Backup\Actions;

use App\Domain\Access\Data\SensitiveActionRequest;
use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\SensitiveActionGuard;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Backup\BackupSettings;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\R2StorageSettings;
use App\Integrations\Storage\R2Manager;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Saves where the nightly copy goes and turns it on, or turns it off (D97).
 *
 * The bucket is tried first, by putting a file there and deleting it again, so
 * what is saved is known to work: a failed try leaves everything as it was. It
 * may not be the bucket the uploaded files are in, because then one lost
 * bucket, or one leaked key, would take both.
 */
class ConfigureDatabaseBackup
{
    public function __construct(
        protected BackupSettings $current,
        protected SettingsRepository $settings,
        protected R2StorageSettings $files,
        protected R2Manager $r2,
        protected SensitiveActionGuard $guard,
        protected RecordAuditLog $audit,
        protected RequestDatabaseBackup $request,
    ) {}

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    public function handle(User $actor, array $fields, bool $passwordConfirmed, bool $twoFactorEnabled, ?string $reason): void
    {
        $this->authorize($actor, $passwordConfirmed, $twoFactorEnabled, $reason);

        $connection = $this->current->connection($fields);
        $password = is_string($fields['password'] ?? null) && $fields['password'] !== '' ? $fields['password'] : $this->current->password();
        $required = [
            'endpoint' => $connection['endpoint'],
            'bucket' => $connection['bucket'],
            'access_key_id' => $connection['access_key_id'],
            'secret_access_key' => $connection['secret_access_key'],
            'password' => $password,
        ];

        foreach ($required as $field => $value) {
            if ($value === null) {
                throw ValidationException::withMessages([$field => __('backups.errors.required')]);
            }
        }

        if ($this->isTheFilesBucket($connection)) {
            throw ValidationException::withMessages(['bucket' => __('backups.errors.same_bucket')]);
        }

        $tried = $this->r2->testWriting($connection);

        if (! $tried->success) {
            throw ValidationException::withMessages(['bucket' => __('backups.errors.cannot_write', ['reason' => $tried->message])]);
        }

        $keepDays = (int) ($fields['keep_days'] ?? $this->current->keepDays());

        foreach ([
            BackupSettings::ENDPOINT => [SettingType::String, $connection['endpoint'], false, 'Backup R2 endpoint'],
            BackupSettings::BUCKET => [SettingType::String, $connection['bucket'], false, 'Backup R2 bucket'],
            BackupSettings::ACCESS_KEY_ID => [SettingType::String, $connection['access_key_id'], true, 'Backup R2 access key ID'],
            BackupSettings::SECRET_ACCESS_KEY => [SettingType::String, $connection['secret_access_key'], true, 'Backup R2 secret access key'],
            BackupSettings::PASSWORD => [SettingType::String, $password, true, 'Backup password'],
            BackupSettings::KEEP_DAYS => [SettingType::Integer, $keepDays, false, 'Days a backup is kept'],
            BackupSettings::ENABLED => [SettingType::Boolean, true, false, 'Nightly database backup'],
        ] as $key => [$type, $value, $encrypted, $label]) {
            $this->settings->define($key, 'backup', $type, isEncrypted: $encrypted, label: $label);
            $this->settings->set($key, $value, $actor->id);
        }

        $this->audit->handle(new AuditEntry(
            action: 'backup.configured',
            actorId: $actor->id,
            // Which secrets were entered, never what they are.
            after: [
                'bucket' => $connection['bucket'],
                'endpoint' => $connection['endpoint'],
                'keep_days' => $keepDays,
                'secrets_set' => array_values(array_filter(
                    ['access_key_id', 'secret_access_key', 'password'],
                    fn (string $field) => filled($fields[$field] ?? null),
                )),
            ],
            reason: $reason,
            module: 'backup',
            isSensitive: true,
        ));

        // The first copy now rather than tonight, so it is known to work.
        $this->request->handle($actor);
    }

    public function turn(User $actor, bool $on, bool $passwordConfirmed, bool $twoFactorEnabled, ?string $reason): void
    {
        $this->authorize($actor, $passwordConfirmed, $twoFactorEnabled, $reason);

        if ($on && ! $this->current->isConfigured()) {
            throw ValidationException::withMessages(['enabled' => __('backups.errors.not_set_up')]);
        }

        $this->settings->define(BackupSettings::ENABLED, 'backup', SettingType::Boolean, false, label: 'Nightly database backup');
        $this->settings->set(BackupSettings::ENABLED, $on, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: $on ? 'backup.turned_on' : 'backup.turned_off',
            actorId: $actor->id,
            after: ['enabled' => $on],
            reason: $reason,
            module: 'backup',
            isSensitive: true,
        ));
    }

    protected function authorize(User $actor, bool $passwordConfirmed, bool $twoFactorEnabled, ?string $reason): void
    {
        $this->guard->authorize($actor, new SensitiveActionRequest(
            module: PermissionModule::Backup,
            action: PermissionAction::ManageBackups,
            reason: $reason,
            passwordConfirmed: $passwordConfirmed,
            twoFactorEnabled: $twoFactorEnabled,
        ));
    }

    /**
     * @param  array{bucket: ?string, endpoint: ?string, ...}  $connection
     */
    protected function isTheFilesBucket(array $connection): bool
    {
        $account = fn (?string $endpoint): string => strtolower((string) parse_url((string) $endpoint, PHP_URL_HOST));

        return $connection['bucket'] === $this->files->bucket()
            && $account($connection['endpoint']) === $account($this->files->endpoint());
    }
}
