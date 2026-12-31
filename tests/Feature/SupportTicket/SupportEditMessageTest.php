<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * An agent changes the words of a message they sent (D157): their own only,
 * marked as edited for everybody, with the old words in the audit log.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->partner = testBusinessAccount()->owner;
    $this->agent = testPlatformStaff(PlatformRole::OrderManager);
    SupportDepartment::query()->where('key', 'operations')->firstOrFail()->members()->attach($this->agent->id);

    $this->actingAs($this->partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', 'orders_delivery')->value('public_id'),
        'subject' => 'Something is wrong',
        'description' => 'A long enough description of what is wrong here.',
    ])->assertSessionHasNoErrors();
    $this->ticket = SupportTicket::query()->sole();
});

function editSupportReply(array $payload = []): SupportTicketMessage
{
    test()->actingAs(test()->agent)
        ->post(route('admin.support.replies.store', test()->ticket->public_id), ['body' => 'It ships on Mnday.', ...$payload])
        ->assertSessionHasNoErrors();

    return SupportTicketMessage::query()->latest('id')->firstOrFail();
}

function editSupportPut(SupportTicketMessage $message, ?string $body): TestResponse
{
    return test()->put(route('admin.support.messages.update', [test()->ticket->public_id, $message->public_id]), ['body' => $body]);
}

it('changes an agent\'s own reply, shows it as edited to the partner, and tells nobody again', function () {
    $reply = editSupportReply();
    $activity = $this->ticket->refresh()->last_activity_at;
    Notification::fake();

    $this->travel(5)->minutes();
    $this->actingAs($this->agent);
    editSupportPut($reply, '  It ships on Monday.  ')->assertSessionHasNoErrors()->assertRedirect();

    Notification::assertNothingSent();
    expect($this->ticket->refresh()->last_activity_at->equalTo($activity))->toBeTrue();

    $this->actingAs($this->partner)
        ->get(route('support.show', $this->ticket->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('messages.0.edited_at', null)
            ->where('messages.1.body', 'It ships on Monday.')
            ->whereNot('messages.1.edited_at', null)
            ->missing('messages.1.can_edit'));

    $entry = AuditLog::query()->where('action', 'support.message_edited')->sole();

    expect($entry->before)->toBe(['body' => 'It ships on Mnday.'])
        ->and($entry->after['body'])->toBe('It ships on Monday.');
});

it('keeps an edited internal note from the partner', function () {
    $note = editSupportReply(['internal' => true]);

    $this->actingAs($this->agent);
    editSupportPut($note, 'Rider lost it.')->assertSessionHasNoErrors();

    expect($note->refresh()->isInternal())->toBeTrue()
        ->and($note->body)->toBe('Rider lost it.');

    $this->actingAs($this->partner)
        ->get(route('support.show', $this->ticket->public_id))
        ->assertInertia(fn (Assert $page) => $page->has('messages', 1));
});

it('lets nobody change what somebody else wrote, a supervisor included', function () {
    $reply = editSupportReply();
    $opening = SupportTicketMessage::query()->oldest('id')->firstOrFail();
    $supervisor = testPlatformStaff(PlatformRole::Admin);

    $this->actingAs($this->agent);
    editSupportPut($opening, 'Never mind.')->assertForbidden();

    $this->get(route('admin.support.show', $this->ticket->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('messages.0.can_edit', false)
            ->where('messages.1.can_edit', true));

    $this->actingAs($supervisor);
    editSupportPut($reply, 'Changed.')->assertForbidden();

    $this->actingAs($this->partner);
    editSupportPut($reply, 'Changed.')->assertForbidden();

    expect($reply->refresh()->body)->toBe('It ships on Mnday.')
        ->and($reply->edited_at)->toBeNull();
});

it('finds a message only through its own ticket', function () {
    $reply = editSupportReply();
    $first = $this->ticket;

    $this->actingAs($this->partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', 'orders_delivery')->value('public_id'),
        'subject' => 'Another thing',
        'description' => 'A long enough description of another thing.',
    ]);
    $this->ticket = SupportTicket::query()->whereKeyNot($first->id)->sole();

    $this->actingAs($this->agent);
    editSupportPut($reply, 'Changed.')->assertNotFound();
});

it('refuses to empty a message, and leaves one saved unchanged unmarked', function () {
    $reply = editSupportReply();

    $this->actingAs($this->agent);
    editSupportPut($reply, '   ')->assertSessionHasErrors('body');
    editSupportPut($reply, 'It ships on Mnday.')->assertSessionHasNoErrors();

    expect($reply->refresh()->edited_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'support.message_edited')->count())->toBe(0);
});

it('corrects the resolution with the reply that resolved the ticket, and no other', function () {
    $earlier = editSupportReply(['body' => 'Looking into it.']);
    $resolving = editSupportReply(['body' => 'Refund sent tody.', 'then' => 'resolved']);

    $this->actingAs($this->agent);
    editSupportPut($earlier, 'We are looking into it.')->assertSessionHasNoErrors();
    expect($this->ticket->refresh()->resolution_summary)->toBe('Refund sent tody.');

    editSupportPut($resolving, 'Refund sent today.')->assertSessionHasNoErrors();
    expect($this->ticket->refresh()->resolution_summary)->toBe('Refund sent today.');
});
