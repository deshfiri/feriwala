<?php

namespace App\Domain\Notification;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\MailServer;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Banij's two outgoing mail servers (D42), set by an administrator on the
 * Messaging page beside SMS:
 *
 *  - the platform server, for Banij's own mail — account emails, staff
 *    alerts, partner updates;
 *  - the storefront server, for what a partner's shop sends its shoppers —
 *    order updates, password resets, verification codes.
 *
 * Stored in settings with the passwords encrypted; never shown again, never
 * logged. The storefront server borrows the platform's until it is switched
 * on, and the platform's falls back to `.env` until it is.
 */
class MailSettings
{
    /** The platform server's keys, kept as they always were. */
    public const PREFIX = 'mail.smtp.';

    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    public function enabled(MailServer $server = MailServer::Platform): bool
    {
        return (bool) $this->settings->get($server->prefix().'enabled', false)
            && $this->value('host', $server) !== ''
            && $this->value('from_address', $server) !== '';
    }

    /**
     * Point Laravel's mailers at these settings: the platform server as the
     * default mailer when it is on, and the `storefront` mailer at its own
     * server when that is on — else at whatever the default now is.
     */
    public function apply(): void
    {
        $before = self::fingerprint();

        // Start from what `.env` gave, so a server switched off since the last
        // apply (in a long-running queue worker) really is off again.
        $this->restoreBaseline();

        if ($this->enabled(MailServer::Platform)) {
            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp' => [...(array) config('mail.mailers.smtp'), ...$this->transport(MailServer::Platform)],
                'mail.from.address' => $this->value('from_address', MailServer::Platform),
                'mail.from.name' => $this->value('from_name', MailServer::Platform) ?: config('app.name'),
            ]);
        }

        if ($this->enabled(MailServer::Storefront)) {
            // Its own server (below); otherwise the platform's, set in the else.
            config([
                'mail.mailers.storefront' => ['transport' => 'smtp', 'timeout' => config('mail.mailers.smtp.timeout'), ...$this->transport(MailServer::Storefront)],
                'mail.storefront_from.address' => $this->value('from_address', MailServer::Storefront),
            ]);
        } else {
            self::mirrorDefaultForStorefront();
        }

        /*
         * A mailer resolved before this ran keeps the old transport, so drop
         * it — but only when something changed. Queue workers run this before
         * every job; reconnecting each time for nothing would be waste.
         */
        if (self::fingerprint() !== $before) {
            Mail::forgetMailers();
        }
    }

    /** Everything about outgoing mail that apply() may change. */
    protected static function fingerprint(): string
    {
        return hash('sha256', serialize([
            config('mail.default'),
            config('mail.mailers.smtp'),
            config('mail.mailers.storefront'),
            config('mail.from'),
            config('mail.storefront_from'),
        ]));
    }

    /**
     * Whether mail through a server actually leaves the building, and how.
     * `log` and `array` only write it down: nobody receives it.
     *
     * @return array{transport: string, delivers: bool, from_settings: bool}
     */
    public function delivery(MailServer $server): array
    {
        $mailer = $server === MailServer::Platform ? (string) config('mail.default') : MailServer::Storefront->mailer();
        $transport = (string) (config('mail.mailers.'.$mailer.'.transport') ?? 'log');

        return [
            'transport' => $transport,
            'delivers' => ! in_array($transport, ['log', 'array'], true),
            'from_settings' => $this->enabled($server),
        ];
    }

    /**
     * Remember the mail configuration `.env` gave the first time this runs in
     * an application, and put it back on every later run.
     */
    protected function restoreBaseline(): void
    {
        $key = 'mail.settings.baseline';

        if (! app()->bound($key)) {
            app()->instance($key, [
                'mail.default' => config('mail.default'),
                'mail.mailers.smtp' => config('mail.mailers.smtp'),
                'mail.from' => config('mail.from'),
            ]);
        }

        config((array) app($key));
    }

    /**
     * Point the storefront mailer at whatever the default mailer is, with the
     * same sender address. Reads no settings and touches no database, so it is
     * safe to run at boot even when the database is unreachable — storefront
     * mail then simply goes out exactly as `.env` sends everything else.
     *
     * A default that names no configured mailer (a typo in MAIL_MAILER) falls
     * back to the log mailer rather than leaving storefront mail undefined.
     */
    public static function mirrorDefaultForStorefront(): void
    {
        self::guardDefaultMailer();

        $default = config('mail.mailers.'.config('mail.default'));

        config([
            'mail.mailers.storefront' => is_array($default) && isset($default['transport']) ? $default : ['transport' => 'log', 'channel' => config('mail.mailers.log.channel')],
            'mail.storefront_from.address' => config('mail.from.address'),
        ]);
    }

    /**
     * A blank or misspelt MAIL_MAILER in `.env` would make every email throw.
     * Mail goes to the log instead, with one warning saying why, so a bad
     * line in `.env` costs emails nobody saw rather than a crashed request.
     */
    protected static function guardDefaultMailer(): void
    {
        $name = config('mail.default');

        if (is_string($name) && $name !== '' && is_array(config('mail.mailers.'.$name))) {
            return;
        }

        config(['mail.default' => 'log']);

        try {
            Log::warning('MAIL_MAILER names no configured mailer; email is being written to the log instead.', ['mailer' => $name]);
        } catch (Throwable) {
            // Logging is not available yet: the fallback still holds.
        }
    }

    /**
     * The address a storefront email is sent from. The shop's own name goes
     * beside it; the address is the storefront server's, or the platform's.
     */
    public static function storefrontFromAddress(): string
    {
        return (string) (config('mail.storefront_from.address') ?: config('mail.from.address'));
    }

    /**
     * @param  array{enabled: bool, host: string, port: int, encryption: string, username: string|null, password: string|null, from_address: string, from_name: string|null}  $input
     */
    public function save(User $actor, array $input, MailServer $server = MailServer::Platform): void
    {
        $this->define($server);
        $prefix = $server->prefix();

        foreach (['host', 'port', 'encryption', 'username', 'from_address', 'from_name'] as $key) {
            $this->settings->set($prefix.$key, (string) ($input[$key] ?? ''), $actor->id);
        }

        // An empty password field keeps the one already saved.
        if (is_string($input['password'] ?? null) && $input['password'] !== '') {
            $this->settings->set($prefix.'password', $input['password'], $actor->id);
        }

        $this->settings->set($prefix.'enabled', (bool) $input['enabled'], $actor->id);

        $this->audit->handle(new AuditEntry(
            action: $server === MailServer::Platform ? 'mail.smtp_updated' : 'mail.storefront_smtp_updated',
            actorId: $actor->id,
            auditableType: User::class,
            auditableId: $actor->id,
            after: ['server' => $server->value, 'enabled' => (bool) $input['enabled'], 'host' => $input['host'], 'port' => $input['port'], 'from_address' => $input['from_address']],
            module: 'notification',
        ));
    }

    /**
     * What the settings page shows: never the password, only whether one is set.
     *
     * @return array{enabled: bool, host: string, port: int, encryption: string, username: string, from_address: string, from_name: string, password_set: bool}
     */
    public function summary(MailServer $server = MailServer::Platform): array
    {
        return [
            'enabled' => (bool) $this->settings->get($server->prefix().'enabled', false),
            'host' => $this->value('host', $server),
            'port' => (int) ($this->value('port', $server) ?: 587),
            'encryption' => in_array($this->value('encryption', $server), self::ENCRYPTIONS, true) ? $this->value('encryption', $server) : 'tls',
            'username' => $this->value('username', $server),
            'from_address' => $this->value('from_address', $server),
            'from_name' => $this->value('from_name', $server),
            'password_set' => $this->value('password', $server) !== '',
        ];
    }

    /**
     * Send one test email through a server's saved settings.
     *
     * @return string|null null when it was sent, otherwise what went wrong (no secrets)
     */
    public function sendTest(string $to, MailServer $server = MailServer::Platform): ?string
    {
        if (! $this->enabled($server)) {
            // Testing a server that is off would quietly test `.env` instead.
            return (string) __('messaging.mail.enable_first');
        }

        $this->apply();

        try {
            Mail::mailer($server->mailer())->raw((string) __('messaging.mail.test_body'), function ($message) use ($to, $server): void {
                $message->to($to)->subject((string) __('messaging.mail.test_subject'));

                if ($server === MailServer::Storefront) {
                    $message->from(self::storefrontFromAddress());
                }
            });
        } catch (Throwable $throwable) {
            return mb_substr(str_replace((string) $this->value('password', $server), '***', $throwable->getMessage()), 0, 300);
        }

        return null;
    }

    /**
     * The SMTP connection details Laravel's mailer reads.
     *
     * @return array{host: string, port: int, scheme: string, username: string|null, password: string|null}
     */
    protected function transport(MailServer $server): array
    {
        return [
            'host' => $this->value('host', $server),
            'port' => (int) ($this->value('port', $server) ?: 587),
            'scheme' => $this->value('encryption', $server) === 'ssl' ? 'smtps' : 'smtp',
            'username' => $this->value('username', $server) ?: null,
            'password' => $this->value('password', $server) ?: null,
        ];
    }

    protected function value(string $key, MailServer $server = MailServer::Platform): string
    {
        $value = $this->settings->get($server->prefix().$key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    protected function define(MailServer $server): void
    {
        $prefix = $server->prefix();
        $label = $server === MailServer::Platform ? 'SMTP' : 'Storefront SMTP';

        $this->settings->define($prefix.'enabled', 'mail', SettingType::Boolean, false, label: "{$label} enabled");

        foreach (['host' => 'host', 'port' => 'port', 'encryption' => 'encryption', 'username' => 'username', 'from_address' => 'from address', 'from_name' => 'from name'] as $key => $name) {
            $this->settings->define($prefix.$key, 'mail', SettingType::String, null, label: "{$label} {$name}");
        }

        $this->settings->define($prefix.'password', 'mail', SettingType::String, null, isEncrypted: true, label: "{$label} password");
    }
}
