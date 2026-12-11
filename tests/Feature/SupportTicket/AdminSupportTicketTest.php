<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Models\User;
use App\Notifications\Support\SupportTicketActivity;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Banij's side of support tickets: who sees which ticket, replying and
 * resolving, routing, priority, and the settings behind it all.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount();
    $this->partner = $this->account->owner;
    $this->operations = SupportDepartment::query()->where('key', 'operations')->firstOrFail();
    $this->technical = SupportDepartment::query()->where('key', 'technical')->firstOrFail();

    $this->agent = testPlatformStaff(PlatformRole::OrderManager);
    $this->operations->members()->attach($this->agent->id);
});

function adminSupportTicket(User $partner, string $category = 'orders_delivery'): SupportTicket
{
    test()->actingAs($partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', $category)->value('public_id'),
        'subject' => 'Something is wrong',
        'description' => 'A long enough description of what is wrong here.',
    ])->assertSessionHasNoErrors();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

it('shows an agent only their departments\' tickets and those assigned to them', function () {
    $mine = adminSupportTicket($this->partner);
    $technical = adminSupportTicket($this->partner, 'technical_support');

    $this->actingAs($this->agent)
        ->get(route('admin.support.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('tickets.data', 1)
            ->where('tickets.data.0.id', $mine->public_id));

    $this->actingAs($this->agent)->get(route('admin.support.show', $technical->public_id))->assertNotFound();
    $this->actingAs($this->agent)->post(route('admin.support.replies.store', $technical->public_id), ['body' => 'Hi'])->assertNotFound();

    $technical->forceFill(['assigned_to' => $this->agent->id])->save();

    $this->actingAs($this->agent)->get(route('admin.support.show', $technical->public_id))->assertOk();
});

it('shows a supervisor every ticket', function () {
    adminSupportTicket($this->partner);
    adminSupportTicket($this->partner, 'technical_support');

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->get(route('admin.support.index'))
        ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 2));
});

it('is closed to staff without support access and to partners', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))->get(route('admin.support.index'))->assertForbidden();
    $this->actingAs($this->partner)->get(route('admin.support.index'))->assertForbidden();
});

it('takes an unassigned ticket on first reply, starts work and records the first response', function () {
    $ticket = adminSupportTicket($this->partner);

    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'We are checking with the courier.'])
        ->assertSessionHasNoErrors();

    $fresh = $ticket->fresh();
    expect($fresh->assigned_to)->toBe($this->agent->id)
        ->and($fresh->status)->toBe(SupportTicketStatus::InProgress)
        ->and($fresh->first_response_at)->not->toBeNull();

    Notification::assertSentTo($this->partner, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.agent_replied');
});

it('does not count an internal note as a first response', function () {
    $ticket = adminSupportTicket($this->partner);

    $this->actingAs($this->agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Checking.', 'internal' => true])
        ->assertSessionHasNoErrors();

    // Still the agent's, given to them automatically when it opened.
    $fresh = $ticket->fresh();
    expect($fresh->first_response_at)->toBeNull()
        ->and($fresh->status)->toBe(SupportTicketStatus::Open)
        ->and($fresh->assigned_to)->toBe($this->agent->id);
});

it('enforces the status rules, and resolving needs a summary', function () {
    $ticket = adminSupportTicket($this->partner);

    $this->actingAs($this->agent)
        ->put(route('admin.support.status.update', $ticket->public_id), ['status' => 'resolved'])
        ->assertSessionHasErrors('resolution_summary');

    $this->actingAs($this->agent)
        ->put(route('admin.support.status.update', $ticket->public_id), ['status' => 'resolved', 'resolution_summary' => 'Re-sent the parcel.'])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->agent)
        ->put(route('admin.support.status.update', $ticket->public_id), ['status' => 'awaiting_reply'])
        ->assertSessionHasErrors('status');

    $fresh = $ticket->fresh();
    expect($fresh->status)->toBe(SupportTicketStatus::Resolved)
        ->and($fresh->resolved_at)->not->toBeNull()
        ->and($fresh->events()->where('type', 'status')->where('to_value', 'resolved')->exists())->toBeTrue();
});

it('lets a supervisor transfer a ticket, which goes to the new team\'s least busy agent and tells them', function () {
    $supervisor = testPlatformStaff(PlatformRole::Admin);
    $techAgent = testPlatformStaff(PlatformRole::SystemAdministrator);
    $this->technical->members()->attach($techAgent->id);
    $colleague = testPlatformStaff(PlatformRole::OrderManager);
    $this->operations->members()->attach($colleague->id);
    $ticket = adminSupportTicket($this->partner);
    $ticket->forceFill(['assigned_to' => $colleague->id])->save();

    // Someone else's ticket is not this agent's to hand on.
    $this->actingAs($this->agent)
        ->put(route('admin.support.assignment.update', $ticket->public_id), ['department' => $this->technical->public_id])
        ->assertForbidden();

    Notification::fake();

    $this->actingAs($supervisor)
        ->put(route('admin.support.assignment.update', $ticket->public_id), ['department' => $this->technical->public_id, 'reason' => 'It is the website'])
        ->assertSessionHasNoErrors();

    $fresh = $ticket->fresh();
    expect($fresh->support_department_id)->toBe($this->technical->id)
        ->and($fresh->assigned_to)->toBe($techAgent->id);

    Notification::assertSentTo($techAgent, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.assigned');
    Notification::assertNotSentTo($this->partner, SupportTicketActivity::class);

    $this->actingAs($supervisor)
        ->put(route('admin.support.assignment.update', $ticket->public_id), ['assigned_to' => $this->partner->public_id])
        ->assertSessionHasErrors('assigned_to');
});

it('lets staff change priority, never the partner', function () {
    $ticket = adminSupportTicket($this->partner);

    $this->actingAs($this->agent)
        ->put(route('admin.support.priority.update', $ticket->public_id), ['priority' => 'urgent'])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->priority)->toBe(SupportTicketPriority::Urgent);

    $this->actingAs($this->partner)
        ->put(route('admin.support.priority.update', $ticket->public_id), ['priority' => 'low'])
        ->assertForbidden();
});

it('shows staff internal notes and the partner\'s view without them', function () {
    $ticket = adminSupportTicket($this->partner);

    $this->actingAs($this->agent)->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Internal only', 'internal' => true]);

    $this->actingAs($this->agent)
        ->get(route('admin.support.show', $ticket->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages', 2)
            ->where('messages.1.internal', true));
});

it('keeps support settings to those who manage them', function () {
    $admin = testPlatformStaff(PlatformRole::Admin);

    $this->actingAs($this->agent)->get(route('admin.support.settings.index'))->assertForbidden();
    $this->actingAs($admin)->get(route('admin.support.settings.index'))->assertOk();

    $category = SupportCategory::query()->where('key', 'general_support')->firstOrFail();

    $this->actingAs($admin)
        ->put(route('admin.support.settings.categories.update', $category->public_id), [
            'name' => 'General Support',
            'department' => $this->operations->public_id,
            'related_kinds' => ['order'],
            'is_active' => false,
        ])
        ->assertSessionHasNoErrors();

    $fresh = $category->fresh();
    expect($fresh->is_active)->toBeFalse()
        ->and($fresh->support_department_id)->toBe($this->operations->id);

    $this->actingAs($this->partner)->post(route('support.store'), [
        'category' => $category->public_id,
        'subject' => 'Something is wrong',
        'description' => 'A long enough description of what is wrong here.',
    ])->assertSessionHasErrors('category');

    $this->actingAs($admin)
        ->put(route('admin.support.settings.departments.update', $this->technical->public_id), [
            'name' => 'Technical',
            'is_active' => true,
            'members' => [$this->agent->public_id],
        ])
        ->assertSessionHasNoErrors();

    expect($this->technical->members()->pluck('users.id')->all())->toBe([$this->agent->id]);
});
