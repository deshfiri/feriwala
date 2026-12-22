<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\Website;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A website's dead-letter queue on its Integration screen: ten unresolved
 * failures at a time, newest first, on a page of their own in the address
 * (2026-12-18: a storefront down for a week left thousands in one column).
 * Staff's screen only since 2026-12-21: a partner sees no technical detail.
 */

beforeEach(function () {
    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);

    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
});

function integrationFailuresPagingFailure(Website $website, string $error, bool $resolved = false): SyncQueueFailure
{
    return SyncQueueFailure::query()->create([
        'website_id' => $website->id,
        'kind' => SyncQueueFailure::KIND_WEBHOOK,
        'error' => $error,
        'attempts' => 9,
        'failed_at' => now(),
        'resolved_at' => $resolved ? now() : null,
    ]);
}

it('shows the unresolved failures ten at a time, newest first', function () {
    $failures = collect(range(1, 12))
        ->map(fn (int $n) => integrationFailuresPagingFailure($this->website, "Failure {$n}"));

    integrationFailuresPagingFailure($this->website, 'Put right already', resolved: true);

    $this->actingAs($this->staff)
        ->get(route('admin.websites.integration.show', $this->website->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('websites/integration')
            ->has('failures.data', 10)
            ->where('failures.total', 12)
            ->where('failures.last_page', 2)
            ->where('failures.data.0.id', $failures->last()->public_id));

    $this->actingAs($this->staff)
        ->get(route('admin.websites.integration.show', [$this->website->public_id, 'failures_page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('failures.data', 2)
            ->where('failures.current_page', 2)
            ->where('failures.data.1.id', $failures->first()->public_id));
});

it('shows a website only its own failures, whichever page is asked for', function () {
    $other = Website::factory()->active()->create();

    foreach (range(1, 11) as $n) {
        integrationFailuresPagingFailure($other, "Not ours {$n}");
    }

    integrationFailuresPagingFailure($this->website, 'Ours');

    $this->actingAs($this->staff)
        ->get(route('admin.websites.integration.show', [$this->website->public_id, 'failures_page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('failures.data', 0)
            ->where('failures.total', 1));

    // Another business's website is not found, paged or not.
    $this->actingAs($this->account->owner)
        ->get(route('websites.integration.show', [$other->public_id, 'failures_page' => 2]))
        ->assertNotFound();
});
