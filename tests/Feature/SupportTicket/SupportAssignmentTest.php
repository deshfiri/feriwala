<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\SupportAutoAssign;
use App\Models\User;
use App\Notifications\Support\SupportTicketActivity;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Who gets a ticket: the Customer Support role, automatic assignment to the
 * least busy agent, agents handing their own tickets on, and the partner shown
 * beside a ticket with a way into their account.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount();
    $this->partner = $this->account->owner;
    $this->operations = SupportDepartment::query()->where('key', 'operations')->firstOrFail();
    $this->technical = SupportDepartment::query()->where('key', 'technical')->firstOrFail();
});

function assignmentTicket(User $partner, string $category = 'orders_delivery'): SupportTicket
{
    test()->actingAs($partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', $category)->value('public_id'),
        'subject' => 'Something is wrong',
        'description' => 'A long enough description of what is wrong here.',
    ])->assertSessionHasNoErrors();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

function supportAgent(?SupportDepartment $department = null): User
{
    $agent = testPlatformStaff(PlatformRole::CustomerSupport);
    $department?->members()->attach($agent->id);

    return $agent;
}

it('gives the Customer Support role tickets to answer and the partner records to read, nothing more', function () {
    $permissions = PlatformRole::CustomerSupport->permissions();

    expect($permissions)->toContain('support.view', 'support.create', 'support.edit', 'account.view', 'order.view', 'website.view')
        ->not->toContain('support.assign', 'support.manage_settings', 'account.view_sensitive_data')
        ->and(PlatformRole::CustomerSupport->label())->toBe('Customer Support')
        ->and(PlatformRole::CustomerSupport->requiresTwoFactor())->toBeFalse();
});

it('gives a new ticket to the least busy agent of its department', function () {
    $busy = supportAgent($this->operations);
    $free = supportAgent($this->operations);

    $first = assignmentTicket($this->partner);
    expect($first->assigned_to)->toBe($busy->id); // a tie: the earlier agent

    $second = assignmentTicket($this->partner);
    expect($second->assigned_to)->toBe($free->id);

    expect($second->events()->where('type', 'assigned')->value('reason'))->toBe(__('support.assignment.automatic_reason'));
});

it('falls back to the Customer Support role when the department has nobody', function () {
    // An operations member, not in the Customer Support role.
    $operations = testPlatformStaff(PlatformRole::OrderManager);
    $this->operations->members()->attach($operations->id);
    $general = supportAgent();

    $ticket = assignmentTicket($this->partner, 'technical_support');

    expect($ticket->assigned_to)->toBe($general->id)
        ->and($ticket->assigned_to)->not->toBe($operations->id);
});

it('skips an agent who is away, and leaves tickets unassigned when it is switched off', function () {
    $away = supportAgent($this->operations);
    $present = supportAgent($this->operations);

    app(SupportAutoAssign::class)->save(true, [$away->public_id]);
    expect(assignmentTicket($this->partner)->assigned_to)->toBe($present->id);

    app(SupportAutoAssign::class)->save(false, []);
    expect(assignmentTicket($this->partner)->assigned_to)->toBeNull();
});

it('never hands a ticket to someone who cannot answer it', function () {
    // Sees support but cannot reply.
    $viewer = testPlatformStaff(PlatformRole::ReportViewer);
    $this->operations->members()->attach($viewer->id);

    expect(assignmentTicket($this->partner)->assigned_to)->toBeNull();
});

it('lets an agent hand their own ticket to a colleague, who is told', function () {
    $agent = supportAgent($this->operations);
    $colleague = supportAgent($this->technical);
    $ticket = assignmentTicket($this->partner);
    expect($ticket->assigned_to)->toBe($agent->id);

    Notification::fake();

    $this->actingAs($agent)
        ->put(route('admin.support.assignment.update', $ticket->public_id), [
            'department' => $this->technical->public_id,
            'assigned_to' => $colleague->public_id,
            'reason' => 'Website problem',
        ])
        ->assertSessionHasNoErrors();

    $fresh = $ticket->fresh();
    expect($fresh->assigned_to)->toBe($colleague->id)
        ->and($fresh->support_department_id)->toBe($this->technical->id);

    Notification::assertSentTo($colleague, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.assigned');

    // No longer theirs, and outside their department: out of their sight.
    $this->actingAs($agent)
        ->put(route('admin.support.assignment.update', $ticket->public_id), ['assigned_to' => $agent->public_id])
        ->assertNotFound();
});

it('sends a ticket moved to another department to that department\'s least busy agent', function () {
    $agent = supportAgent($this->operations);
    $technician = supportAgent($this->technical);
    $ticket = assignmentTicket($this->partner);

    $this->actingAs($agent)
        ->put(route('admin.support.assignment.update', $ticket->public_id), ['department' => $this->technical->public_id])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->assigned_to)->toBe($technician->id);
});

it('does not let an agent put a ticket back in the queue or hand it to someone who cannot answer', function () {
    $agent = supportAgent($this->operations);
    $viewer = testPlatformStaff(PlatformRole::ReportViewer);
    $ticket = assignmentTicket($this->partner);

    $this->actingAs($agent)
        ->put(route('admin.support.assignment.update', $ticket->public_id), [])
        ->assertSessionHasErrors('assigned_to');

    $this->actingAs($agent)
        ->put(route('admin.support.assignment.update', $ticket->public_id), ['assigned_to' => $viewer->public_id])
        ->assertSessionHasErrors('assigned_to');

    expect($ticket->fresh()->assigned_to)->toBe($agent->id);
});

it('lets an agent take an unclaimed ticket in their queue', function () {
    app(SupportAutoAssign::class)->save(false, []);
    $agent = supportAgent($this->operations);
    $ticket = assignmentTicket($this->partner);

    $this->actingAs($agent)
        ->put(route('admin.support.assignment.update', $ticket->public_id), ['assigned_to' => $agent->public_id])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->assigned_to)->toBe($agent->id);
});

it('shows the partner beside the ticket, with links only to what the agent may open', function () {
    $agent = supportAgent($this->operations);
    $ticket = assignmentTicket($this->partner);
    $other = assignmentTicket($this->partner);

    $this->actingAs($agent)
        ->get(route('admin.support.show', $ticket->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('partner.id', $this->account->public_id)
            ->where('partner.name', $this->account->name)
            ->where('partner.links.account', route('admin.accounts.show', $this->account->public_id))
            ->where('partner.links.orders', route('admin.orders.index', ['partner' => $this->account->public_id]))
            ->where('partner.links.wallet', null)
            ->where('partner.links.dashboard', null)
            ->has('partner.recent_tickets', 1)
            ->where('partner.recent_tickets.0.id', $other->public_id)
            ->where('can.transfer', true)
            ->where('can.assign', false));

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.support.show', $ticket->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->whereNot('partner.links.dashboard', null)
            ->where('can.assign', true));
});

it('keeps the agent pages open to Customer Support: the partner\'s account and orders', function () {
    $agent = supportAgent($this->operations);

    $this->actingAs($agent)->get(route('admin.accounts.show', $this->account->public_id))->assertOk();
    $this->actingAs($agent)->get(route('admin.orders.index', ['partner' => $this->account->public_id]))->assertOk();
});

it('saves automatic assignment and who is taking tickets', function () {
    $agent = supportAgent($this->operations);
    $other = supportAgent($this->operations);

    $this->actingAs($agent)
        ->put(route('admin.support.settings.assignment.update'), ['automatic' => true, 'taking' => []])
        ->assertForbidden();

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->put(route('admin.support.settings.assignment.update'), ['automatic' => true, 'taking' => [$other->public_id]])
        ->assertSessionHasNoErrors();

    $assign = app(SupportAutoAssign::class);
    expect($assign->enabled())->toBeTrue()
        ->and($assign->away())->toContain($agent->public_id)
        ->and($assign->away())->not->toContain($other->public_id);

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->get(route('admin.support.settings.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('assignment.automatic', true)
            ->where('agents', fn ($agents) => collect($agents)->firstWhere('value', $agent->public_id)['away'] === true));
});
