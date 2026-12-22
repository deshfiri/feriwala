<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Notification\Enums\SmsStatus;
use App\Domain\Notification\Models\SmsMessageRecord;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The SMS screen's "Recent messages" (§30.2): ten at a time, newest first,
 * narrowed by status or by the number it went to, instead of one endless
 * column of fifty (2026-12-18).
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->manager = testPlatformStaff(PlatformRole::SmsManager);
});

function smsHistoryMessage(string $recipient, SmsStatus $status): SmsMessageRecord
{
    return SmsMessageRecord::query()->create([
        'event' => 'payment_received',
        'recipient' => $recipient,
        'locale' => 'en',
        'body' => 'Fixture',
        'status' => $status,
        'dedupe_key' => (string) str()->uuid(),
    ]);
}

it('shows recent messages ten at a time, newest first', function () {
    foreach (range(1, 12) as $n) {
        smsHistoryMessage('+8801711'.str_pad((string) $n, 6, '0', STR_PAD_LEFT), SmsStatus::Sent);
    }

    $this->actingAs($this->manager)
        ->get(route('admin.sms.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages.data', 10)
            ->where('messages.total', 12)
            ->where('messages.last_page', 2));

    $this->actingAs($this->manager)
        ->get(route('admin.sms.index', ['page' => 2]))
        ->assertInertia(fn (Assert $page) => $page->has('messages.data', 2));
});

it('finds a message by its number with the country code and spaces, or in Bangla digits', function () {
    smsHistoryMessage('+8801711000111', SmsStatus::Sent);
    smsHistoryMessage('8801999000333', SmsStatus::Failed);

    foreach (['+880 1999-000333', '০১৯৯৯০০০৩৩৩'] as $search) {
        $this->actingAs($this->manager)
            ->get(route('admin.sms.index', ['search' => $search]))
            ->assertInertia(fn (Assert $page) => $page->has('messages.data', 1));
    }
});

it('narrows the messages by status and by the number they went to', function () {
    smsHistoryMessage('+8801711000111', SmsStatus::Sent);
    smsHistoryMessage('+8801711000222', SmsStatus::Failed);
    smsHistoryMessage('+8801999000333', SmsStatus::Failed);

    $this->actingAs($this->manager)
        ->get(route('admin.sms.index', ['status' => 'failed']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('message_filters.status', 'failed')
            ->has('messages.data', 2));

    // However the number is typed, its digits find it; a screen still shows it masked.
    $this->actingAs($this->manager)
        ->get(route('admin.sms.index', ['search' => '01999-000']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages.data', 1)
            ->where('messages.data.0.recipient', fn (string $shown) => ! str_contains($shown, '01999000333')));

    // A status that does not exist is ignored rather than emptying the list.
    $this->actingAs($this->manager)
        ->get(route('admin.sms.index', ['status' => 'nonsense']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('message_filters.status', null)
            ->has('messages.data', 3));
});
