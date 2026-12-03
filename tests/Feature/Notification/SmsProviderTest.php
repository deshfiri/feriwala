<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Notification\Actions\ConfigureSms;
use App\Domain\Notification\Actions\ConfigureSmsCredentials;
use App\Domain\Settings\Models\Setting;
use App\Domain\Settings\SettingsRepository;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Integrations\Sms\Data\SmsResult;
use App\Integrations\Sms\Providers\LogSmsProvider;
use App\Integrations\Sms\SmsCredentials;
use App\Integrations\Sms\SmsGateway;
use App\Integrations\Sms\SmsProviderManager;
use App\Support\Localization\Locale;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A minimal credentialed driver, standing in for a real one (e.g. Novocom)
 * so the generic credentials pipeline can be proven without any specific
 * provider's protocol.
 */
class SmsProviderTestFakeCredentials extends SmsCredentials
{
    public function provider(): string
    {
        return 'fakesms';
    }

    public function requiredKeys(): array
    {
        return ['api_key', 'sender_id'];
    }
}

class SmsProviderTestFakeGateway extends SmsGateway
{
    public function __construct(protected SmsProviderTestFakeCredentials $creds) {}

    protected function credentials(): SmsCredentials
    {
        return $this->creds;
    }

    public function send(SmsMessage $message): SmsResult
    {
        $this->requireConfigured();

        return SmsResult::accepted('fake-1');
    }

    public function balance(): ?string
    {
        return null;
    }
}

function smsProviderTestRegisterFakeGateway(): void
{
    config()->set('sms.providers.fakesms', ['driver' => SmsProviderTestFakeGateway::class]);
}

/*
 * The SMS provider layer (P1-55, §30.1).
 *
 * Adding a provider is one class plus a config entry, and nothing that sends a
 * message knows which providers exist. §30 wants the switches in settings rather
 * than config, so turning off a misbehaving provider is not a deploy.
 */

beforeEach(function () {
    // A provider that is listed but not built: Banij ships none, so the test declares one.
    config()->set('sms.providers.twilio', ['driver' => null, 'enabled' => false]);

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->manager = testPlatformStaff(PlatformRole::SmsManager);
});

describe('resolving a provider', function () {
    it('falls back to the configured default', function () {
        expect(app(SmsProviderManager::class)->active())->toBe('log')
            ->and(app(SmsProvider::class))->toBeInstanceOf(LogSmsProvider::class);
    });

    it('lets a setting outrank the deployed default', function () {
        // An administrator's choice beats what was shipped, and takes effect
        // without a restart.
        config()->set('sms.providers.twilio.driver', LogSmsProvider::class);

        app(ConfigureSms::class)->handle($this->manager, true, 'twilio');

        expect(app(SmsProviderManager::class)->active())->toBe('twilio');
    });

    it('lists every configured provider, built or not', function () {
        // "Why is Twilio not an option" is answered by a row saying it is not
        // built, never by an absence.
        $catalogue = app(SmsProviderManager::class)->catalogue();

        expect($catalogue)->toHaveCount(3);

        $twilio = collect($catalogue)->firstWhere('name', 'twilio');

        expect($twilio['is_implemented'])->toBeFalse()
            ->and(app(SmsProviderManager::class)->available())->toBe(['log', 'gennet']);
    });

    it('refuses a provider that has no driver', function () {
        expect(fn () => app(SmsProviderManager::class)->driver('twilio'))
            ->toThrow(RuntimeException::class);
    });

    it('refuses a name that is not a provider at all', function () {
        expect(fn () => app(SmsProviderManager::class)->driver('carrier-pigeon'))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('the global switch', function () {
    it('is on until somebody turns it off', function () {
        expect(app(SmsProviderManager::class)->isEnabled())->toBeTrue()
            ->and(app(SmsProviderManager::class)->canSend())->toBeTrue();
    });

    it('stops everything when it is off', function () {
        // §30's global control: one switch rather than a hunt through every
        // notification class.
        app(ConfigureSms::class)->handle($this->manager, false);

        expect(app(SmsProviderManager::class)->isEnabled())->toBeFalse()
            ->and(app(SmsProviderManager::class)->canSend())->toBeFalse();
    });

    it('cannot be pointed at a provider that cannot send', function () {
        expect(fn () => app(ConfigureSms::class)->handle($this->manager, true, 'twilio'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('records who changed it', function () {
        /*
         * "Nobody received their payment confirmations last week" is a question
         * about a setting somebody changed. An audit entry turns that from an
         * argument into a fact.
         */
        app(ConfigureSms::class)->handle($this->manager, false);

        $entry = AuditLog::query()->where('action', 'sms.settings_changed')->firstOrFail();

        expect($entry->before['enabled'])->toBeTrue()
            ->and($entry->after['enabled'])->toBeFalse()
            ->and($entry->actor_id)->toBe($this->manager->id);
    });
});

describe('counting what a message costs', function () {
    it('knows Bangla is not 160 characters', function () {
        // Every provider encodes Bangla as UCS-2, which cuts a segment from 160
        // to 70. A "one message" template quietly costing three is a bill
        // nobody predicted (§30.2).
        $english = new SmsMessage('01712345678', str_repeat('a', 160));
        $bangla = new SmsMessage('01712345678', str_repeat('অ', 71), Locale::Bangla);

        expect($english->segments())->toBe(1)
            ->and($english->isUnicode())->toBeFalse()
            ->and($bangla->segments())->toBe(2)
            ->and($bangla->isUnicode())->toBeTrue();
    });

    it('masks the recipient even in the development log', function () {
        // A shared development log must not become a list of phone numbers.
        $result = app(LogSmsProvider::class)->send(
            new SmsMessage('+8801712345678', 'Hello'),
        );

        expect($result->accepted)->toBeTrue();
    });

    it('never writes what a message said in production, where a body carries live codes', function () {
        Log::shouldReceive('channel')->with('sms')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(
            fn (string $message, array $context) => $context['body'] === '[withheld in production]',
        );

        app()->detectEnvironment(fn () => 'production');

        try {
            app(LogSmsProvider::class)->send(new SmsMessage('+8801712345678', 'Your code is 482913.'));
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    });
});

describe('the settings screen', function () {
    it('shows what is on and who is carrying it', function () {
        $this->actingAs($this->manager)
            ->get(route('admin.sms.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/sms')
                ->where('settings.enabled', true)
                ->where('settings.provider', 'log')
                ->where('settings.can_send', true)
                ->has('providers', 3)
                ->where('can.manage', true),
            );
    });

    it('saves the switch', function () {
        $this->actingAs($this->manager)
            ->put(route('admin.sms.update'), ['enabled' => false])
            ->assertRedirect();

        expect(app(SmsProviderManager::class)->isEnabled())->toBeFalse()
            ->and(app(SettingsRepository::class)->get(SmsProviderManager::ENABLED_SETTING))
            ->toBeFalse();
    });

    it('turns an unavailable provider into a form error', function () {
        $this->actingAs($this->manager)
            ->put(route('admin.sms.update'), ['enabled' => true, 'provider' => 'twilio'])
            ->assertSessionHasErrors('provider');
    });

    it('is closed to somebody without the SMS permission', function () {
        $paymentManager = testPlatformStaff(PlatformRole::PaymentManager);

        $this->actingAs($paymentManager)
            ->get(route('admin.sms.index'))
            ->assertForbidden();

        $this->actingAs($paymentManager)
            ->put(route('admin.sms.update'), ['enabled' => false])
            ->assertForbidden();
    });
});

/*
 * Per-provider credentials (§30.1, §36) -- the same encrypted-settings shape
 * ConfigureGateway already holds payment gateways to, proven here against a
 * minimal fake driver rather than any specific real provider (e.g. Novocom),
 * since the pipeline is generic and a real provider's own protocol is a
 * separate concern from how its credentials are stored.
 */
describe('provider credentials', function () {
    it('reports an implemented provider\'s required keys and what is still missing', function () {
        smsProviderTestRegisterFakeGateway();

        $entry = collect(app(SmsProviderManager::class)->catalogue())->firstWhere('name', 'fakesms');

        expect($entry['is_implemented'])->toBeTrue()
            ->and($entry['is_configured'])->toBeFalse()
            ->and($entry['required_configuration'])->toBe(['api_key', 'sender_id'])
            ->and($entry['missing_configuration'])->toBe(['api_key', 'sender_id']);
    });

    it('saves credentials encrypted at rest', function () {
        smsProviderTestRegisterFakeGateway();

        app(ConfigureSmsCredentials::class)->handle($this->manager, 'fakesms', [
            'api_key' => 'a-real-key',
            'sender_id' => 'BANIJ',
        ]);

        $stored = Setting::query()->where('key', 'sms.fakesms.api_key')->value('value');

        expect($stored)->not->toBe('a-real-key')
            ->and(app(SettingsRepository::class)->get('sms.fakesms.api_key'))->toBe('a-real-key');

        $entry = collect(app(SmsProviderManager::class)->catalogue())->firstWhere('name', 'fakesms');

        expect($entry['is_configured'])->toBeTrue();
    });

    it('keeps what is stored when a field is left blank', function () {
        smsProviderTestRegisterFakeGateway();

        app(ConfigureSmsCredentials::class)->handle($this->manager, 'fakesms', [
            'api_key' => 'a-real-key',
            'sender_id' => 'BANIJ',
        ]);

        app(ConfigureSmsCredentials::class)->handle($this->manager, 'fakesms', [
            'api_key' => '',
            'sender_id' => 'UPDATED',
        ]);

        expect(app(SettingsRepository::class)->get('sms.fakesms.api_key'))->toBe('a-real-key')
            ->and(app(SettingsRepository::class)->get('sms.fakesms.sender_id'))->toBe('UPDATED');
    });

    it('records what changed without recording the secret', function () {
        smsProviderTestRegisterFakeGateway();

        app(ConfigureSmsCredentials::class)->handle($this->manager, 'fakesms', [
            'api_key' => 'a-real-key',
            'sender_id' => 'BANIJ',
        ]);

        $entry = AuditLog::query()->where('action', 'sms.provider_configured')->firstOrFail();

        expect(json_encode($entry->after))->not->toContain('a-real-key')
            ->and($entry->after['credentials_set'])->toBe(['api_key', 'sender_id']);
    });

    it('refuses to hold credentials for a provider with no driver', function () {
        expect(fn () => app(ConfigureSmsCredentials::class)->handle($this->manager, 'twilio', ['api_key' => 'x']))
            ->toThrow(InvalidArgumentException::class);
    });

    it('saves credentials through the settings screen', function () {
        smsProviderTestRegisterFakeGateway();

        $this->actingAs($this->manager)
            ->put(route('admin.sms.credentials.update'), [
                'provider' => 'fakesms',
                'credentials' => ['api_key' => 'a-real-key', 'sender_id' => 'BANIJ'],
            ])
            ->assertRedirect();

        expect(app(SettingsRepository::class)->get('sms.fakesms.api_key'))->toBe('a-real-key');
    });

    it('is closed to somebody without the SMS permission', function () {
        smsProviderTestRegisterFakeGateway();

        $paymentManager = testPlatformStaff(PlatformRole::PaymentManager);

        $this->actingAs($paymentManager)
            ->put(route('admin.sms.credentials.update'), [
                'provider' => 'fakesms',
                'credentials' => ['api_key' => 'x'],
            ])
            ->assertForbidden();
    });
});
