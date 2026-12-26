<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The support queue (owner, 2026-12-26): one change to many selected tickets
 * (status, agent, priority), each checked as on its own page; and how long each
 * partner has waited for Banij's reply.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount();
    $this->partner = $this->account->owner;
    $this->operations = SupportDepartment::query()->where('key', 'operations')->firstOrFail();

    $this->agent = testPlatformStaff(PlatformRole::OrderManager);
    $this->operations->members()->attach($this->agent->id);
    $this->supervisor = testPlatformStaff(PlatformRole::Admin);
});

function supportBulkTicket(User $partner, string $category = 'orders_delivery'): SupportTicket
{
    test()->actingAs($partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', $category)->value('public_id'),
        'subject' => 'Something is wrong',
        'description' => 'A long enough description of what is wrong here.',
    ])->assertSessionHasNoErrors();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

it('moves the selected tickets to a status, counting one already there, and says so in one notification', function () {
    $first = supportBulkTicket($this->partner);
    $second = supportBulkTicket($this->partner);
    $already = supportBulkTicket($this->partner);
    $already->forceFill(['status' => SupportTicketStatus::InProgress])->save();

    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), [
            'tickets' => [$first->public_id, $second->public_id, $already->public_id],
            'action' => 'status',
            'status' => 'in_progress',
        ])
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.type', 'success')
        ->assertInertiaFlash('toast.message', '2 tickets moved to In progress, 1 already there');

    expect($first->fresh()->status)->toBe(SupportTicketStatus::InProgress)
        ->and($second->fresh()->status)->toBe(SupportTicketStatus::InProgress)
        // Each one recorded in its own history, as on its own page.
        ->and($first->fresh()->events()->where('type', 'status')->where('to_value', 'in_progress')->exists())->toBeTrue();
});

it('asks once for the resolution when resolving several, and saves it on each', function () {
    $first = supportBulkTicket($this->partner);
    $second = supportBulkTicket($this->partner);

    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), ['tickets' => [$first->public_id, $second->public_id], 'action' => 'status', 'status' => 'resolved'])
        ->assertSessionHasErrors('resolution_summary');

    expect($first->fresh()->status)->toBe(SupportTicketStatus::Open);

    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), [
            'tickets' => [$first->public_id, $second->public_id],
            'action' => 'status',
            'status' => 'resolved',
            'resolution_summary' => 'Courier re-sent every parcel.',
        ])
        ->assertSessionHasNoErrors();

    expect($first->fresh()->status)->toBe(SupportTicketStatus::Resolved)
        ->and($second->fresh()->resolution_summary)->toBe('Courier re-sent every parcel.');
});

it('names a ticket the status rules refuse and still changes the others', function () {
    $open = supportBulkTicket($this->partner);
    $closed = supportBulkTicket($this->partner);
    $closed->forceFill(['status' => SupportTicketStatus::Closed, 'closed_at' => now()])->save();

    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), ['tickets' => [$open->public_id, $closed->public_id], 'action' => 'status', 'status' => 'awaiting_reply'])
        ->assertInertiaFlash('toast.type', 'warning')
        ->assertInertiaFlash('toast.details.0', $closed->reference.' — The ticket cannot move to that status from where it is now.');

    expect($open->fresh()->status)->toBe(SupportTicketStatus::AwaitingReply)
        ->and($closed->fresh()->status)->toBe(SupportTicketStatus::Closed);
});

it('refuses a ticket the agent cannot see as not found, never naming it', function () {
    $mine = supportBulkTicket($this->partner);
    $technical = supportBulkTicket($this->partner, 'technical_support');

    $this->actingAs($this->agent)
        ->post(route('admin.support.bulk'), ['tickets' => [$mine->public_id, $technical->public_id], 'action' => 'priority', 'priority' => 'urgent'])
        ->assertInertiaFlash('toast.details.0', 'Ticket not found.');

    expect($mine->fresh()->priority)->toBe(SupportTicketPriority::Urgent)
        ->and($technical->fresh()->priority)->toBe(SupportTicketPriority::Normal);
});

it('assigns the selected tickets to one agent, and unassigns them', function () {
    $first = supportBulkTicket($this->partner);
    $second = supportBulkTicket($this->partner);

    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), ['tickets' => [$first->public_id, $second->public_id], 'action' => 'assign', 'assigned_to' => $this->agent->public_id])
        ->assertSessionHasNoErrors();

    expect($first->fresh()->assigned_to)->toBe($this->agent->id)
        ->and($second->fresh()->assigned_to)->toBe($this->agent->id);

    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), ['tickets' => [$first->public_id, $second->public_id], 'action' => 'assign', 'assigned_to' => 'none'])
        ->assertSessionHasNoErrors();

    expect($first->fresh()->assigned_to)->toBeNull()
        ->and($second->fresh()->assigned_to)->toBeNull();

    // Only someone who works support tickets.
    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), ['tickets' => [$first->public_id], 'action' => 'assign', 'assigned_to' => 'nobody-like-this'])
        ->assertSessionHasErrors('assigned_to');
});

it('keeps bulk changes to staff, and to a page of tickets at most', function () {
    $ticket = supportBulkTicket($this->partner);

    $this->actingAs($this->partner)
        ->post(route('admin.support.bulk'), ['tickets' => [$ticket->public_id], 'action' => 'priority', 'priority' => 'low'])
        ->assertForbidden();

    $this->actingAs($this->supervisor)
        ->post(route('admin.support.bulk'), ['tickets' => array_fill(0, 101, $ticket->public_id), 'action' => 'priority', 'priority' => 'low'])
        ->assertSessionHasErrors('tickets');
});

it('shows how long the partner has waited for our reply, until an agent answers', function () {
    $ticket = supportBulkTicket($this->partner);
    $ticket->forceFill(['last_partner_message_at' => now()->subHours(3), 'last_agent_message_at' => null])->save();

    $this->actingAs($this->supervisor)
        ->get(route('admin.support.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('tickets.data.0.waiting_since', $ticket->fresh()->last_partner_message_at->toIso8601String())
            ->where('tickets.data.0.priority', 'normal'));

    $ticket->forceFill(['last_agent_message_at' => now()])->save();

    $this->actingAs($this->supervisor)
        ->get(route('admin.support.index'))
        ->assertInertia(fn (Assert $page) => $page->where('tickets.data.0.waiting_since', null));
});
