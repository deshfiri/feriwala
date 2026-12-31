<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Notification\Enums\AnnouncementKind;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Enums\MailServer;
use App\Domain\Notification\Enums\WebsiteNotificationEvent;
use App\Domain\Notification\Jobs\DeliverAnnouncement;
use App\Domain\Notification\MailSettings;
use App\Domain\Notification\Models\Announcement;
use App\Domain\Notification\Models\AnnouncementDelivery;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Settings\CompanyProfile;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Models\Website;
use App\Notifications\Announcements\AnnouncementMessage;
use App\Notifications\Website\WebsiteOrderUpdate;
use App\Support\Localization\Locale;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Queue\Events\JobProcessing;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Two mail servers (Banij's own, and storefronts'), the two email designs
 * (Banij-branded, and each shop's own), and Admin → Notifications → Partner
 * Notifications, which grew out of Partner updates.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

function mailServersPayload(array $overrides = []): array
{
    return [
        'enabled' => '1', 'host' => 'smtp.platform.test', 'port' => 587, 'encryption' => 'tls',
        'username' => 'banij', 'password' => 'platform-secret', 'from_address' => 'no-reply@banij.test', 'from_name' => 'Banij',
        ...$overrides,
    ];
}

function partnerUpdatesAccount(string $mobile): BusinessAccount
{
    $account = testBusinessAccount(AccountStatus::Active);
    $account->owner->forceFill(['mobile' => $mobile, 'mobile_verified_at' => now()])->save();

    return $account;
}

describe('two mail servers', function () {
    it('keeps the storefront server apart from Banij\'s own, each with its own secret', function () {
        $this->actingAs($this->admin)->put(route('admin.sms.mail.update'), mailServersPayload())->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('admin.sms.mail.update'), mailServersPayload([
            'server' => 'storefront', 'host' => 'smtp.shops.test', 'password' => 'storefront-secret', 'from_address' => 'orders@shops.test',
        ]))->assertSessionHasNoErrors();

        $settings = app(MailSettings::class);
        $settings->apply();

        expect($settings->summary(MailServer::Platform)['host'])->toBe('smtp.platform.test')
            ->and($settings->summary(MailServer::Storefront)['host'])->toBe('smtp.shops.test')
            ->and(json_encode($settings->summary(MailServer::Storefront)))->not->toContain('storefront-secret')
            ->and(config('mail.mailers.smtp.host'))->toBe('smtp.platform.test')
            ->and(config('mail.mailers.storefront.host'))->toBe('smtp.shops.test')
            // Neither may wait for a silent server as long as the queue worker does.
            ->and(config('mail.mailers.smtp.timeout'))->toBe(45)
            ->and(config('mail.mailers.storefront.timeout'))->toBe(45)
            ->and(MailSettings::storefrontFromAddress())->toBe('orders@shops.test');

        $this->actingAs($this->admin)->get(route('admin.sms.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('mail.host', 'smtp.platform.test')
                ->where('storefront_mail.host', 'smtp.shops.test'));
    });

    it('sends storefront mail through Banij\'s server until its own is switched on', function () {
        $this->actingAs($this->admin)->put(route('admin.sms.mail.update'), mailServersPayload())->assertSessionHasNoErrors();

        app(MailSettings::class)->apply();

        expect(config('mail.mailers.storefront.host'))->toBe('smtp.platform.test')
            ->and(MailSettings::storefrontFromAddress())->toBe('no-reply@banij.test');
    });
});

describe('a broken .env', function () {
    it('writes mail to the log instead of crashing when MAIL_MAILER names no mailer', function () {
        config(['mail.default' => 'smpt']);

        MailSettings::mirrorDefaultForStorefront();

        expect(config('mail.default'))->toBe('log')
            ->and(config('mail.mailers.storefront.transport'))->toBe('log');
    });

    it('keeps storefront mail working when the database cannot be read at boot', function () {
        config(['mail.default' => 'array', 'mail.mailers.storefront' => ['transport' => 'failover']]);

        // What boot does before it reads any setting.
        MailSettings::mirrorDefaultForStorefront();

        expect(config('mail.mailers.storefront'))->toBe(config('mail.mailers.array'));
    });
});

describe('mail that actually goes out', function () {
    it('lets a long-running queue worker use a mail server saved after it started', function () {
        $settings = app(MailSettings::class);
        $settings->apply();
        // The worker has read the settings once, before any server was saved.
        app(SettingsRepository::class)->all();

        // Saved by an admin in another process: this one's copy is now stale.
        $settings->save($this->admin, [
            'enabled' => true, 'host' => 'smtp.later.test', 'port' => 587, 'encryption' => 'tls',
            'username' => null, 'password' => null, 'from_address' => 'no-reply@banij.test', 'from_name' => null,
        ]);
        app()->forgetInstance(SettingsRepository::class);

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('payload')->andReturn(['uuid' => 'test', 'displayName' => 'Test', 'data' => []]);
        $job->shouldIgnoreMissing();

        event(new JobProcessing('redis', $job));

        expect(config('mail.default'))->toBe('smtp')
            ->and(config('mail.mailers.smtp.host'))->toBe('smtp.later.test')
            ->and(config('mail.mailers.storefront.host'))->toBe('smtp.later.test');
    });

    it('goes back to .env when a server is switched off again', function () {
        $settings = app(MailSettings::class);
        $settings->apply();
        $before = config('mail.default');

        $this->actingAs($this->admin)->put(route('admin.sms.mail.update'), mailServersPayload())->assertSessionHasNoErrors();
        $settings->apply();
        expect(config('mail.default'))->toBe('smtp');

        $this->actingAs($this->admin)->put(route('admin.sms.mail.update'), mailServersPayload(['enabled' => '0']))->assertSessionHasNoErrors();
        $settings->apply();
        expect(config('mail.default'))->toBe($before);
    });

    it('says plainly when email is only being written down, not delivered', function () {
        $this->actingAs($this->admin)->get(route('admin.sms.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('mail_delivery.platform.delivers', false)
                ->where('mail_delivery.storefront.delivers', false));

        $this->actingAs($this->admin)->get(route('admin.notifications.create', 'partners'))
            ->assertInertia(fn (Assert $page) => $page->where('email_delivery.delivers', false));
    });

    it('will not test a server that is switched off', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.sms.mail.test'), ['test_email' => 'me@banij.test', 'server' => 'storefront'])
            ->assertSessionHasErrors('mail');
    });
});

describe('the storefront email design', function () {
    it('dresses an order update in the shop\'s own logo colour, contact lines and order', function () {
        $account = testBusinessAccount(AccountStatus::Active);
        $website = Website::factory()->forAccount($account)->active()->create([
            'name' => 'Nasrin Fashion',
            'primary_color' => '#0f766e',
            'contact_address' => 'House 5, Road 2, Dhanmondi, Dhaka',
            'contact_phone' => '01711000000',
            'contact_email' => 'hello@nasrin.test',
        ]);

        $mail = (new WebsiteOrderUpdate(
            event: WebsiteNotificationEvent::OrderConfirmed,
            shop: 'Nasrin Fashion',
            orderReference: 'SF-1001',
            orderPublicId: '01ORDER',
            customerName: 'Ayesha',
            trackingUrl: 'https://nasrin.test/track',
            channels: ['mail'],
            businessAccountId: $account->id,
            websiteId: $website->id,
            language: Locale::English,
            summary: [
                'lines' => [['name' => 'Silk Saree', 'variant' => 'Red', 'quantity' => 2, 'total' => '৳5,200.00']],
                'totals' => [
                    ['label' => 'subtotal', 'value' => '৳5,200.00', 'grand' => false],
                    ['label' => 'delivery', 'value' => '৳60.00', 'grand' => false],
                    ['label' => 'total', 'value' => '৳5,260.00', 'grand' => true],
                ],
                'address' => ['House 12, Road 5', 'Dhanmondi, Dhaka'],
                'payment' => 'cod',
            ],
        ))->toMail(new AnonymousNotifiable);

        $html = (string) $mail->render();

        expect($mail->mailer)->toBe('storefront')
            ->and($html)
            ->toContain('#0f766e')
            ->toContain('House 5, Road 2, Dhanmondi, Dhaka')
            ->toContain('hello@nasrin.test')
            ->toContain('Silk Saree')
            ->toContain('৳5,260.00')
            ->toContain('Order confirmed')
            ->toContain('Cash on delivery')
            ->not->toContain('Banij');
    });
});

describe('the Banij email design', function () {
    it('heads Banij\'s email with its logo and signs it with the company\'s details, never trusting HTML in the text', function () {
        app(CompanyProfile::class)->update([
            'legal_name' => 'Winter Technologies Limited',
            'trading_name' => 'Banij',
            'address' => 'House 12, Road 5, Dhanmondi',
            'phone' => '+8809600000000',
            'email' => 'hello@banij.test',
        ], $this->admin);

        $html = (string) (new AnnouncementMessage(
            announcementId: '01ANN',
            panel: AnnouncementPanel::Partner,
            kind: AnnouncementKind::Announcement,
            channel: 'mail',
            subject: 'New courier rates',
            body: "Rates change on Monday.\n\n<script>alert(1)</script>",
            smsBody: null,
        ))->toMail($this->admin)->render();

        expect($html)
            // The subject is the email's subject line, not repeated in the body.
            ->not->toContain('New courier rates')
            ->toContain('Rates change on Monday.')
            ->toContain('Best regards,')
            ->toContain('Winter Technologies Limited')
            ->toContain('Trading as Banij')
            ->toContain('hello@banij.test')
            ->toContain('logo')
            ->not->toContain('<script>alert(1)</script>');
    });
});

describe('partner notifications', function () {
    it('publishes a notification by email, SMS and the bell, texting only Bangladeshi mobiles', function () {
        $local = partnerUpdatesAccount('+8801712345678');
        $abroad = partnerUpdatesAccount('+447700900123');

        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'partners'), [
                'intent' => 'publish',
                'locale' => 'en',
                'kind' => 'announcement',
                'channels' => ['email', 'sms', 'bell'],
                'audience' => 'selected',
                'account_ids' => [$local->public_id, $abroad->public_id],
                'email_subject' => 'New courier rates',
                'email_body' => 'Courier rates change on Monday.',
                'sms_body' => 'Banij: courier rates change on Monday.',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $announcement = Announcement::query()->sole();
        $status = fn ($account, string $channel) => AnnouncementDelivery::query()
            ->where('announcement_id', $announcement->id)
            ->where('business_account_id', $account->id)
            ->where('channel', $channel)
            ->value('status');

        expect($announcement->recipients)->toBe(2)
            ->and($status($local, 'email'))->toBe('sent')
            ->and($status($local, 'sms'))->toBe('sent')
            ->and($status($local, 'bell'))->toBe('sent')
            ->and($status($abroad, 'email'))->toBe('sent')
            ->and($status($abroad, 'sms'))->toBe('skipped')
            ->and(SmsMessageRecord::query()->where('event', 'partner_announcement')->pluck('recipient')->all())->toBe(['+8801712345678'])
            ->and($local->owner->notifications()->get()->filter(fn ($notification) => ($notification->data['event'] ?? null) === 'announcement.published')->count())->toBe(1);
    });

    it('never sends the same partner the same notification twice when a batch is retried', function () {
        $local = partnerUpdatesAccount('+8801712345678');

        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), [
            'intent' => 'publish', 'locale' => 'en', 'kind' => 'general',
            'channels' => ['bell'], 'audience' => 'selected', 'account_ids' => [$local->public_id], 'email_subject' => 'Hello',
        ]);

        (new DeliverAnnouncement(Announcement::query()->sole()->id, [$local->id]))->handle();

        expect($local->owner->notifications()->count())->toBe(1);
    });

    it('keeps the editor\'s formatting but never its scripts', function () {
        $local = partnerUpdatesAccount('+8801712345678');

        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), [
            'intent' => 'publish', 'locale' => 'en', 'kind' => 'notice',
            'channels' => ['email'], 'audience' => 'selected', 'account_ids' => [$local->public_id],
            'email_subject' => 'Eid hours',
            'email_body' => '<h2>Eid hours</h2><p>We are <strong>closed</strong> on Monday.</p><script>alert(1)</script>',
        ])->assertSessionHasNoErrors();

        $body = (string) Announcement::query()->sole()->email_body;

        expect($body)->toContain('<strong>closed</strong>')->toContain('<h2>')->not->toContain('<script');
    });

    it('refuses an email that is only empty formatting', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'partners'), [
                'intent' => 'publish', 'locale' => 'en', 'kind' => 'announcement',
                'channels' => ['email'], 'audience' => 'all', 'email_subject' => 'Hello', 'email_body' => '<p><br></p>',
            ])
            ->assertSessionHasErrors('email_body');
    });

    it('needs the wording for every channel chosen', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'partners'), ['intent' => 'publish', 'locale' => 'en', 'kind' => 'announcement', 'channels' => ['email', 'sms'], 'audience' => 'all'])
            ->assertSessionHasErrors(['email_subject', 'email_body', 'sms_body']);

        expect(Announcement::query()->count())->toBe(0);
    });

    it('refuses staff who may not send notifications', function () {
        $orders = testPlatformStaff(PlatformRole::OrderManager);

        $this->actingAs($orders)->get(route('admin.notifications.index', 'partners'))->assertForbidden();
        $this->actingAs($orders)->post(route('admin.notifications.store', 'partners'), [
            'intent' => 'publish', 'locale' => 'en', 'kind' => 'announcement', 'channels' => ['bell'], 'audience' => 'all', 'email_subject' => 'Hello',
        ])->assertForbidden();
    });

    it('lists what was sent and how it went', function () {
        $local = partnerUpdatesAccount('+8801712345678');

        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), [
            'intent' => 'publish', 'locale' => 'en', 'kind' => 'announcement',
            'channels' => ['bell'], 'audience' => 'selected', 'account_ids' => [$local->public_id], 'email_subject' => 'Eid holiday hours',
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.notifications.index', 'partners'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/notifications/index')
                ->where('items.data.0.subject', 'Eid holiday hours')
                ->where('items.data.0.status.value', 'sent')
                ->where('items.data.0.results.bell.sent', 1)
                ->where('can.write', true));
    });
});
