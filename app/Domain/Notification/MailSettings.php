<?php

namespace App\Domain\Notification;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Banij's own SMTP server (D42), set by an administrator on the Messaging
 * page beside SMS — for every email the platform sends: account emails,
 * website customer notifications, contact-form messages, staff alerts.
 *
 * Stored in settings with the password encrypted; never shown again, never
 * logged. Until it is switched on, mail goes out exactly as `.env` says.
 */
class MailSettings
{
    public const PREFIX = 'mail.smtp.';

    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::PREFIX.'enabled', false)
            && $this->value('host') !== ''
            && $this->value('from_address') !== '';
    }

    /** Point Laravel's mailer at these settings, when they are switched on. */
    public function apply(): void
    {
        if (! $this->enabled()) {
            return;
        }

        $encryption = $this->value('encryption');

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $this->value('host'),
            'mail.mailers.smtp.port' => (int) ($this->value('port') ?: 587),
            'mail.mailers.smtp.scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
            'mail.mailers.smtp.username' => $this->value('username') ?: null,
            'mail.mailers.smtp.password' => $this->value('password') ?: null,
            'mail.from.address' => $this->value('from_address'),
            'mail.from.name' => $this->value('from_name') ?: config('app.name'),
        ]);

        // A mailer resolved before this ran keeps the old transport.
        Mail::forgetMailers();
    }

    /**
     * @param  array{enabled: bool, host: string, port: int, encryption: string, username: string|null, password: string|null, from_address: string, from_name: string|null}  $input
     */
    public function save(User $actor, array $input): void
    {
        $this->define();

        foreach (['host', 'port', 'encryption', 'username', 'from_address', 'from_name'] as $key) {
            $this->settings->set(self::PREFIX.$key, (string) ($input[$key] ?? ''), $actor->id);
        }

        // An empty password field keeps the one already saved.
        if (is_string($input['password'] ?? null) && $input['password'] !== '') {
            $this->settings->set(self::PREFIX.'password', $input['password'], $actor->id);
        }

        $this->settings->set(self::PREFIX.'enabled', (bool) $input['enabled'], $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'mail.smtp_updated',
            actorId: $actor->id,
            auditableType: User::class,
            auditableId: $actor->id,
            after: ['enabled' => (bool) $input['enabled'], 'host' => $input['host'], 'port' => $input['port'], 'from_address' => $input['from_address']],
            module: 'notification',
        ));
    }

    /**
     * What the settings page shows: never the password, only whether one is set.
     *
     * @return array{enabled: bool, host: string, port: int, encryption: string, username: string, from_address: string, from_name: string, password_set: bool}
     */
    public function summary(): array
    {
        return [
            'enabled' => (bool) $this->settings->get(self::PREFIX.'enabled', false),
            'host' => $this->value('host'),
            'port' => (int) ($this->value('port') ?: 587),
            'encryption' => in_array($this->value('encryption'), self::ENCRYPTIONS, true) ? $this->value('encryption') : 'tls',
            'username' => $this->value('username'),
            'from_address' => $this->value('from_address'),
            'from_name' => $this->value('from_name'),
            'password_set' => $this->value('password') !== '',
        ];
    }

    /**
     * Send one test email through the saved settings.
     *
     * @return string|null null when it was sent, otherwise what went wrong (no secrets)
     */
    public function sendTest(string $to): ?string
    {
        $this->apply();

        try {
            Mail::raw((string) __('messaging.mail.test_body'), function ($message) use ($to): void {
                $message->to($to)->subject((string) __('messaging.mail.test_subject'));
            });
        } catch (Throwable $throwable) {
            return mb_substr(str_replace((string) $this->value('password'), '***', $throwable->getMessage()), 0, 300);
        }

        return null;
    }

    protected function value(string $key): string
    {
        $value = $this->settings->get(self::PREFIX.$key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    protected function define(): void
    {
        $this->settings->define(self::PREFIX.'enabled', 'mail', SettingType::Boolean, false, label: 'SMTP enabled');

        foreach (['host' => 'SMTP host', 'port' => 'SMTP port', 'encryption' => 'SMTP encryption', 'username' => 'SMTP username', 'from_address' => 'From address', 'from_name' => 'From name'] as $key => $label) {
            $this->settings->define(self::PREFIX.$key, 'mail', SettingType::String, null, label: $label);
        }

        $this->settings->define(self::PREFIX.'password', 'mail', SettingType::String, null, isEncrypted: true, label: 'SMTP password');
    }
}
