<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\TrackingPlatform;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The marketing and tracking monitor's integrations: ten at a time, narrowed
 * by the shop's name or address, instead of one table of up to five hundred
 * rows (2026-12-18).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

function trackingMonitorIntegration(Website $website, TrackingPlatform $platform = TrackingPlatform::Meta): WebsiteTrackingIntegration
{
    return WebsiteTrackingIntegration::query()->create([
        'website_id' => $website->id,
        'platform' => $platform,
        'is_enabled' => true,
        'settings' => ['pixel_id' => '1234567890123'],
        'credentials' => [],
    ]);
}

it('shows the integrations ten at a time', function () {
    foreach (range(1, 12) as $n) {
        trackingMonitorIntegration(Website::factory()->active()->create());
    }

    $this->actingAs($this->staff)
        ->get(route('admin.marketing-tracking.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/marketing-tracking')
            ->has('integrations.data', 10)
            ->where('integrations.total', 12)
            ->where('integrations.last_page', 2));

    $this->actingAs($this->staff)
        ->get(route('admin.marketing-tracking.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('integrations.data', 2)
            ->where('integrations.current_page', 2));
});

it('counts the failed events of the integrations on the page', function () {
    $website = Website::factory()->active()->create();
    $integration = trackingMonitorIntegration($website);

    foreach (range(1, 3) as $n) {
        TrackedEvent::query()->create([
            'website_id' => $website->id,
            'integration_id' => $integration->id,
            'platform' => TrackingPlatform::Meta,
            'event' => 'purchase',
            'platform_event' => 'Purchase',
            'event_id' => (string) Str::uuid(),
            'source' => 'server',
            'payload' => [],
            'status' => TrackedEvent::FAILED,
        ]);
    }

    $this->actingAs($this->staff)
        ->get(route('admin.marketing-tracking.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('integrations.data.0.id', $integration->public_id)
            ->where('integrations.data.0.failed', 3));
});

it('narrows the integrations by the shop name or address', function () {
    trackingMonitorIntegration(Website::factory()->active()->create(['name' => 'Mitu Fashion']));
    trackingMonitorIntegration(Website::factory()->active()->create(['name' => 'Rahim Store', 'domain' => 'rahim-shop.com']));
    trackingMonitorIntegration(Website::factory()->active()->create(['name' => 'Karim Traders']));

    $this->actingAs($this->staff)
        ->get(route('admin.marketing-tracking.index', ['search' => 'mitu']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('integration_search', 'mitu')
            ->has('integrations.data', 1)
            ->where('integrations.data.0.website.name', 'Mitu Fashion'));

    $this->actingAs($this->staff)
        ->get(route('admin.marketing-tracking.index', ['search' => 'rahim-shop']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('integrations.data', 1)
            ->where('integrations.data.0.website.name', 'Rahim Store'));

    // An address typed without its dash, and words of the name in any order.
    foreach (['rahimshop', 'fashion mitu'] as $typed) {
        $this->actingAs($this->staff)
            ->get(route('admin.marketing-tracking.index', ['search' => $typed]))
            ->assertInertia(fn (Assert $page) => $page->has('integrations.data', 1));
    }

    // A wildcard typed into the box is a character, not "everything".
    $this->actingAs($this->staff)
        ->get(route('admin.marketing-tracking.index', ['search' => '%']))
        ->assertInertia(fn (Assert $page) => $page->has('integrations.data', 0));
});

it('still keeps the monitor from partners', function () {
    $account = websiteTestAccount();

    $this->actingAs($account->owner)
        ->get(route('admin.marketing-tracking.index', ['page' => 2]))
        ->assertForbidden();
});
