<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Notification\Actions\PublishAnnouncement;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Enums\AnnouncementStatus;
use App\Domain\Notification\MailFonts;
use App\Domain\Notification\Models\Announcement;
use App\Domain\Notification\Models\AnnouncementDelivery;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Supplier\Models\Supplier;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Admin → Notifications: Partner Notifications and Vendor Notifications, each
 * kept on its own, written as a draft, scheduled or published at once, and
 * archived out of the bell afterwards (owner, 2026-12-18).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/**
 * @return array<string, mixed>
 */
function adminNotificationsPayload(array $overrides = []): array
{
    return [
        'intent' => 'publish',
        'locale' => 'en',
        'kind' => 'announcement',
        'channels' => ['bell'],
        'audience' => 'all',
        'email_subject' => 'Eid holiday hours',
        ...$overrides,
    ];
}

describe('vendor notifications', function () {
    it('reaches active vendors by email, SMS and the bell, and no partner', function () {
        $active = Supplier::factory()->create();
        $applying = Supplier::factory()->draft()->create();
        $partner = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'vendors'), adminNotificationsPayload([
                'kind' => 'notice',
                'channels' => ['email', 'sms', 'bell'],
                'audience' => 'activated',
                'email_body' => '<p>Payouts move to Thursday.</p>',
                'sms_body' => 'Banij: payouts move to Thursday.',
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $notification = Announcement::query()->sole();
        $delivered = AnnouncementDelivery::query()->where('announcement_id', $notification->id);

        expect($notification->panel)->toBe(AnnouncementPanel::Vendor)
            ->and($notification->status)->toBe(AnnouncementStatus::Sent)
            ->and($notification->recipients)->toBe(1)
            ->and((clone $delivered)->where('supplier_id', $active->id)->where('status', 'sent')->count())->toBe(3)
            ->and((clone $delivered)->where('supplier_id', $applying->id)->count())->toBe(0)
            ->and((clone $delivered)->whereNotNull('business_account_id')->count())->toBe(0)
            ->and(SmsMessageRecord::query()->where('event', 'vendor_announcement')->pluck('recipient')->all())->toBe([$active->mobile])
            ->and($active->notifications()->sole()->data)->toMatchArray(['event' => 'notice.published', 'note' => 'Eid holiday hours'])
            ->and($partner->owner->notifications()->count())->toBe(0);

        // The vendor reads it in their own notifications, subject and all.
        $this->actingAs($active, 'supplier')
            ->get(route('supplier.notifications.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('notifications.0.title', 'Important notice from Banij')
                ->where('notifications.0.note', 'Eid holiday hours'));
    });

    it('keeps each list to its own side', function () {
        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'vendors'), adminNotificationsPayload(['intent' => 'draft']));
        $vendorOne = Announcement::query()->sole();

        $this->actingAs($this->admin)
            ->get(route('admin.notifications.index', 'partners'))
            ->assertInertia(fn (Assert $page) => $page->where('items.total', 0));

        $this->actingAs($this->admin)->get(route('admin.notifications.show', ['partners', $vendorOne]))->assertNotFound();
        $this->actingAs($this->admin)->get('/admin/notifications/customers')->assertNotFound();
    });

    it('finds vendors to pick by name', function () {
        Supplier::factory()->create(['business_name' => 'Rahman Traders']);
        Supplier::factory()->create(['business_name' => 'Karim Foods']);

        $this->actingAs($this->admin)
            ->getJson(route('admin.notifications.recipients', ['vendors', 'search' => 'rahman']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Rahman Traders');
    });
});

describe('finding whom to send to', function () {
    it('finds a vendor by a mobile written another way, and a partner by their ID\'s last six digits', function () {
        Supplier::factory()->create(['business_name' => 'Rahman Traders', 'mobile' => '+8801912345678']);
        Supplier::factory()->create(['business_name' => 'Karim Foods']);
        $partner = testBusinessAccount(AccountStatus::Active);
        testBusinessAccount(AccountStatus::Active);
        $serial = substr((string) DB::table('business_accounts')->where('id', $partner->id)->value('partner_number'), -6);

        $this->actingAs($this->admin)
            ->getJson(route('admin.notifications.recipients', ['vendors', 'search' => '01912-345678']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Rahman Traders');

        $this->actingAs($this->admin)
            ->getJson(route('admin.notifications.recipients', ['partners', 'search' => $serial]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $partner->public_id);
    });
});

describe('drafts, scheduling and archiving', function () {
    it('keeps an unfinished draft without sending it, and lists it first', function () {
        testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload([
            'intent' => 'publish', 'email_subject' => 'Sent earlier',
        ]));
        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload([
                'intent' => 'draft', 'channels' => ['email', 'sms'], 'email_subject' => null,
            ]))
            ->assertSessionHasNoErrors();

        $draft = Announcement::query()->where('status', 'draft')->sole();

        expect(AnnouncementDelivery::query()->where('announcement_id', $draft->id)->count())->toBe(0);

        $this->actingAs($this->admin)
            ->get(route('admin.notifications.index', 'partners'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/notifications/index')
                ->where('items.data.0.id', $draft->public_id)
                ->where('items.data.0.editable', true)
                ->where('items.data.1.status.value', 'sent'));
    });

    it('changes a draft, then refuses to publish it until it is complete', function () {
        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload([
            'intent' => 'draft', 'channels' => ['email'], 'email_subject' => 'Draft subject',
        ]));
        $draft = Announcement::query()->sole();

        $this->actingAs($this->admin)
            ->put(route('admin.notifications.update', ['partners', $draft]), adminNotificationsPayload([
                'intent' => 'draft', 'kind' => 'general', 'channels' => ['email'], 'email_subject' => 'Better subject',
            ]))
            ->assertSessionHasNoErrors();

        expect($draft->refresh()->email_subject)->toBe('Better subject')
            ->and($draft->kind->value)->toBe('general');

        // Email chosen, but no message written yet.
        $this->actingAs($this->admin)
            ->post(route('admin.notifications.publish', ['partners', $draft]))
            ->assertSessionHasErrors('intent');

        expect($draft->refresh()->status)->toBe(AnnouncementStatus::Draft);
    });

    it('schedules a notification and sends it by itself when its time comes', function () {
        $partner = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload([
                'intent' => 'schedule', 'scheduled_at' => now()->addHour()->toIso8601String(),
            ]))
            ->assertSessionHasNoErrors();

        $scheduled = Announcement::query()->sole();

        expect($scheduled->status)->toBe(AnnouncementStatus::Scheduled)
            ->and(app(PublishAnnouncement::class)->due())->toBe(0)
            ->and($partner->owner->notifications()->count())->toBe(0);

        $this->travel(61)->minutes();

        expect(app(PublishAnnouncement::class)->due())->toBe(1)
            ->and($scheduled->refresh()->status)->toBe(AnnouncementStatus::Sent)
            ->and($partner->owner->notifications()->count())->toBe(1);
    });

    it('will not schedule for a time already gone', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload([
                'intent' => 'schedule', 'scheduled_at' => now()->subMinute()->toIso8601String(),
            ]))
            ->assertSessionHasErrors('scheduled_at');

        expect(Announcement::query()->count())->toBe(0);
    });

    it('freezes a notification once it has gone out, and archives it out of every bell', function () {
        $partner = testBusinessAccount(AccountStatus::Active);

        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload());
        $sent = Announcement::query()->sole();

        expect($partner->owner->notifications()->count())->toBe(1);

        $this->actingAs($this->admin)
            ->get(route('admin.notifications.edit', ['partners', $sent]))
            ->assertRedirect(route('admin.notifications.show', ['partners', $sent]));
        $this->actingAs($this->admin)
            ->put(route('admin.notifications.update', ['partners', $sent]), adminNotificationsPayload(['intent' => 'draft', 'email_subject' => 'Changed']))
            ->assertSessionHasErrors('intent');
        $this->actingAs($this->admin)
            ->delete(route('admin.notifications.destroy', ['partners', $sent]))
            ->assertSessionHasErrors('intent');

        $this->actingAs($this->admin)
            ->post(route('admin.notifications.archive', ['partners', $sent]))
            ->assertRedirect();

        expect($sent->refresh()->status)->toBe(AnnouncementStatus::Archived)
            ->and($sent->email_subject)->toBe('Eid holiday hours')
            ->and($partner->owner->notifications()->count())->toBe(0);
    });

    it('deletes a draft for good', function () {
        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload(['intent' => 'draft']));
        $draft = Announcement::query()->sole();

        $this->actingAs($this->admin)
            ->delete(route('admin.notifications.destroy', ['partners', $draft]))
            ->assertRedirect(route('admin.notifications.index', 'partners'));

        expect(Announcement::query()->count())->toBe(0);
    });
});

it('sends the old Partner updates address to Partner Notifications', function () {
    $this->actingAs($this->admin)
        ->get('/admin/partner-updates')
        ->assertRedirect(route('admin.notifications.index', 'partners'));
});

it('lets staff who may only read open the lists but change nothing', function () {
    $reader = testPlatformStaff(PlatformRole::OrderManager);
    $reader->givePermissionTo('notification.view');

    $this->actingAs($reader)
        ->get(route('admin.notifications.index', 'vendors'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.write', false));

    $this->actingAs($reader)->get(route('admin.notifications.create', 'vendors'))->assertForbidden();
    $this->actingAs($reader)->post(route('admin.notifications.store', 'vendors'), adminNotificationsPayload())->assertForbidden();
});

describe('the language it is sent in (D157)', function () {
    /**
     * Publishes one to every channel and returns the email's HTML.
     */
    function adminNotificationsEmailIn(string $locale, string $panel, array $texts): string
    {
        $html = '';
        Event::listen(MessageSent::class, function (MessageSent $sent) use (&$html): void {
            $html = (string) $sent->message->getHtmlBody();
        });

        test()->actingAs(test()->admin)
            ->post(route('admin.notifications.store', $panel), adminNotificationsPayload([
                'locale' => $locale, 'kind' => 'notice', 'channels' => ['email', 'sms', 'bell'], ...$texts,
            ]))
            ->assertSessionHasNoErrors();

        return $html;
    }

    it('sends a Bangla one in Bangla from greeting to footer, though the partner reads Banij in English', function () {
        $partner = testBusinessAccount(AccountStatus::Active);
        $partner->owner->forceFill(['locale' => 'en', 'mobile' => '+8801712345678', 'mobile_verified_at' => now()])->save();

        $html = adminNotificationsEmailIn('bn', 'partners', [
            'email_subject' => 'ঈদের ছুটি', 'email_body' => '<p>শুক্রবার বন্ধ।</p>', 'sms_body' => 'শুক্রবার বন্ধ।',
        ]);

        expect($html)->toContain('<html xmlns="http://www.w3.org/1999/xhtml" lang="bn">')
            ->toContain('গুরুত্বপূর্ণ নোটিশ')
            ->toContain('প্রিয় '.$partner->owner->name)
            ->toContain('শুক্রবার বন্ধ।')
            ->toContain('শুভেচ্ছান্তে')
            ->toContain('সর্বস্বত্ব সংরক্ষিত।')
            ->toContain('font-family: '.MailFonts::BANGLA)
            ->not->toContain('Best regards')
            ->not->toContain('All rights reserved')
            ->and(SmsMessageRecord::query()->sole()->locale)->toBe('bn');

        // The bell's own title too, on the web and in the app.
        $this->actingAs($partner->owner)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('notifications.0.title', 'বণিজ থেকে গুরুত্বপূর্ণ নোটিশ')
                ->where('notifications.0.description', 'ঈদের ছুটি'));
    });

    it('sends an English one in English, though the vendor reads Banij in Bangla', function () {
        $vendor = Supplier::factory()->create(['locale' => 'bn']);

        $html = adminNotificationsEmailIn('en', 'vendors', [
            'email_subject' => 'Eid holiday', 'email_body' => '<p>Closed on Friday.</p>', 'sms_body' => 'Closed on Friday.',
        ]);

        expect($html)->toContain('Important notice')
            ->toContain('Best regards,')
            ->toContain('font-family: '.MailFonts::ENGLISH)
            ->not->toContain('শুভেচ্ছান্তে')
            ->and(SmsMessageRecord::query()->sole()->locale)->toBe('en');

        $this->actingAs($vendor, 'supplier')
            ->withSession(['locale' => 'bn'])
            ->get(route('supplier.notifications.index'))
            ->assertInertia(fn (Assert $page) => $page->where('notifications.0.title', 'Important notice from Banij'));
    });

    it('asks for a language, and keeps the one a draft was written in', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload(['intent' => 'draft', 'locale' => 'fr']))
            ->assertSessionHasErrors('locale');

        $this->actingAs($this->admin)->post(route('admin.notifications.store', 'partners'), adminNotificationsPayload(['intent' => 'draft', 'locale' => 'bn']));
        $draft = Announcement::query()->sole();

        $this->actingAs($this->admin)
            ->get(route('admin.notifications.edit', ['partners', $draft]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('notification.locale', 'bn')
                ->where('languages', [['value' => 'en', 'label' => 'English'], ['value' => 'bn', 'label' => 'বাংলা']]));

        $this->actingAs($this->admin)
            ->get(route('admin.notifications.show', ['partners', $draft]))
            ->assertInertia(fn (Assert $page) => $page->where('notification.locale.label', 'বাংলা'));
    });
});
