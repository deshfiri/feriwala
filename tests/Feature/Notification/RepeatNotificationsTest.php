<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Website\Actions\NotifyStaffAboutWebsite;
use App\Domain\Website\Models\Website;
use App\Notifications\Website\WebsiteNeedsAttention;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/*
 * The same notice sent twice (2026-12-18).
 *
 * Notification ids are made from what a notice is about and who it is for, so a
 * repeat is one bell row. The website notice had no guard, so a repeat failed
 * on the duplicate id and the failed jobs filled System health. These hold that
 * a repeat keeps the one row without failing, and that a deploy emptying the
 * cache does not email staff about a website a second time the same week.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('keeps the one bell row when the website notice is stored again, instead of failing the job', function () {
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $notification = new WebsiteNeedsAttention('Rahim Traders', '01JWEBSITE0000000000000000', NotifyStaffAboutWebsite::FAILING);
    $notification->id = '5f0c8a8e-3f0f-4f4e-9b43-1c1c5c1c5c1c';

    // The bell's own queued job, run a second time: the one that failed live.
    (new SendQueuedNotifications($staff, $notification, ['database']))->handle(app(ChannelManager::class));
    (new SendQueuedNotifications($staff, $notification, ['database']))->handle(app(ChannelManager::class));

    expect($staff->notifications()->count())->toBe(1);
});

it('does not email staff about a website again after a deploy empties the cache', function () {
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $website = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    $sent = collect();
    Event::listen(NotificationSent::class, fn (NotificationSent $event) => $sent->push($event->channel));

    app(NotifyStaffAboutWebsite::class)->handle($website, NotifyStaffAboutWebsite::FAILING);
    Cache::flush();
    app(NotifyStaffAboutWebsite::class)->handle($website, NotifyStaffAboutWebsite::FAILING);

    expect($sent->sort()->values()->all())->toBe(['database', 'mail'])
        ->and($staff->notifications()->count())->toBe(1);

    // A week on, still failing, is a new notice (once a week, Project Owner: only a major issue).
    $this->travel(NotifyStaffAboutWebsite::QUIET_DAYS)->days();
    app(NotifyStaffAboutWebsite::class)->handle($website, NotifyStaffAboutWebsite::FAILING);

    expect($staff->notifications()->count())->toBe(2);
});

/*
 * Weeks turn over at a fixed moment (Thursday 06:00 in Dhaka). A notice sent
 * just before it was sent again by the next deploy after it (2026-12-21).
 */
it('does not email staff again when a new week starts between the notice and the deploy', function () {
    $week = NotifyStaffAboutWebsite::QUIET_DAYS * 86400;
    $this->travelTo(CarbonImmutable::createFromTimestamp((intdiv(now()->getTimestamp(), $week) + 1) * $week)->subHour());

    $staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $website = Website::factory()->forAccount(websiteTestAccount())->active()->create();

    app(NotifyStaffAboutWebsite::class)->handle($website, NotifyStaffAboutWebsite::FAILING);
    $this->travel(1)->days();
    Cache::flush();
    app(NotifyStaffAboutWebsite::class)->handle($website, NotifyStaffAboutWebsite::FAILING);

    expect($staff->notifications()->count())->toBe(1);
});

it('still tells staff again a week later when the bell row was written a little after the notice', function () {
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $website = Website::factory()->forAccount(websiteTestAccount())->active()->create();

    app(NotifyStaffAboutWebsite::class)->handle($website, NotifyStaffAboutWebsite::FAILING);
    $staff->notifications()->update(['created_at' => now()->addMinutes(10)]);
    $this->travel(NotifyStaffAboutWebsite::QUIET_DAYS)->days();
    app(NotifyStaffAboutWebsite::class)->handle($website, NotifyStaffAboutWebsite::FAILING);

    expect($staff->notifications()->count())->toBe(2);
});
