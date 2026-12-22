<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Order\Models\Order;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\Support\SupportTicketActivity;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A partner's support tickets: opening one (routed by category), following the
 * conversation, replying, closing, reopening and rating. Everything is scoped
 * to the partner's own account, and an internal note never reaches them.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
    Storage::fake('private');

    $this->account = testBusinessAccount();
    $this->owner = $this->account->owner;
});

function supportTestCategory(string $key = 'orders_delivery'): SupportCategory
{
    return SupportCategory::query()->where('key', $key)->firstOrFail();
}

function supportTestOpen(User $partner, array $overrides = [], array $files = []): SupportTicket
{
    test()->actingAs($partner)
        ->post(route('support.store'), [
            'category' => supportTestCategory()->public_id,
            'subject' => 'Order not delivered',
            'description' => 'My customer has not received the parcel after five days.',
            ...$overrides,
            ...($files === [] ? [] : ['attachments' => $files]),
        ])
        ->assertSessionHasNoErrors();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

function supportTestDepartmentMember(string $key = 'operations', PlatformRole $role = PlatformRole::OrderManager): User
{
    $agent = testPlatformStaff($role);
    SupportDepartment::query()->where('key', $key)->firstOrFail()->members()->attach($agent->id);

    return $agent;
}

it('opens a ticket routed to its category\'s department, gives it to an agent there and acknowledges the partner', function () {
    Notification::fake();
    $agent = supportTestDepartmentMember();
    $outsider = supportTestDepartmentMember('technical', PlatformRole::SystemAdministrator);

    $ticket = supportTestOpen($this->owner);

    expect($ticket->status)->toBe(SupportTicketStatus::Open)
        ->and($ticket->business_account_id)->toBe($this->account->id)
        ->and($ticket->created_by)->toBe($this->owner->id)
        ->and($ticket->department?->key)->toBe('operations')
        ->and($ticket->assigned_to)->toBe($agent->id)
        ->and($ticket->reference)->toStartWith('TKT')
        ->and($ticket->messages()->count())->toBe(1);

    Notification::assertSentTo($agent, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.opened');
    Notification::assertSentTo($this->owner, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.received');
    Notification::assertNotSentTo($outsider, SupportTicketActivity::class);
});

it('still opens a ticket when nobody is in the department', function () {
    $ticket = supportTestOpen($this->owner);

    expect($ticket->support_department_id)->not->toBeNull()
        ->and($ticket->assigned_to)->toBeNull();
});

it('takes the account from the session, never the form', function () {
    $other = testBusinessAccount();

    $ticket = supportTestOpen($this->owner, ['business_account_id' => $other->id]);

    expect($ticket->business_account_id)->toBe($this->account->id);
});

it('only lets a partner point a ticket at their own order', function () {
    $mine = Order::factory()->create(['business_account_id' => $this->account->id]);
    $theirs = Order::factory()->create(['business_account_id' => testBusinessAccount()->id]);

    $this->actingAs($this->owner)
        ->post(route('support.store'), [
            'category' => supportTestCategory()->public_id,
            'subject' => 'Order not delivered',
            'description' => 'My customer has not received the parcel after five days.',
            'related_kind' => 'order',
            'related_id' => $theirs->public_id,
        ])
        ->assertSessionHasErrors('related_id');

    $ticket = supportTestOpen($this->owner, ['related_kind' => 'order', 'related_id' => $mine->public_id]);

    expect($ticket->related_id)->toBe($mine->public_id)
        ->and($ticket->related_label)->toBe($mine->reference);
});

it('is closed to a member of staff without support access, and open to a manager', function () {
    $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();
    $manager = User::factory()->staffOf($this->account, AccountRole::Manager)->create();

    $this->actingAs($staff)->get(route('support.index'))->assertForbidden();
    $this->actingAs($staff)->post(route('support.store'), [])->assertForbidden();
    $this->actingAs($manager)->get(route('support.index'))->assertOk();
});

it('narrows the partner\'s tickets by category, priority, date and unread, keeping the filters', function () {
    $other = SupportCategory::query()->where('key', '!=', 'orders_delivery')->where('is_active', true)->firstOrFail();
    $first = supportTestOpen($this->owner, ['subject' => 'Parcel late']);
    $second = supportTestOpen($this->owner, ['subject' => 'Wallet question', 'category' => $other->public_id]);
    $second->forceFill(['priority' => SupportTicketPriority::Urgent])->save();

    $this->actingAs($this->owner)
        ->get(route('support.index', ['category' => $other->public_id]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('tickets.data', 1)
            ->where('tickets.data.0.id', $second->public_id)
            ->where('filters.category', $other->public_id)
            ->has('categories')
            ->has('priorities', count(SupportTicketPriority::cases())));

    $this->actingAs($this->owner)
        ->get(route('support.index', ['priority' => 'urgent']))
        ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 1)->where('tickets.data.0.id', $second->public_id));

    // Nothing in the range, or no unread reply from Banij: an empty list, the filters still there.
    $this->actingAs($this->owner)
        ->get(route('support.index', ['from' => now()->addDay()->toDateString()]))
        ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 0)->where('filters.from', now()->addDay()->toDateString()));

    $this->actingAs($this->owner)
        ->get(route('support.index', ['unread' => '1']))
        ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 0)->where('filters.unread', true));

    expect($first->public_id)->not->toBe($second->public_id);
});

it('finds a ticket by its reference without dashes or its subject in any order, and staff find it by the partner\'s mobile', function () {
    $first = supportTestOpen($this->owner, ['subject' => 'Parcel arrived late']);
    $second = supportTestOpen($this->owner, ['subject' => 'Wallet question']);

    foreach ([strtolower(str_replace('-', '', $first->reference)), 'late parcel'] as $search) {
        $this->actingAs($this->owner)
            ->get(route('support.index', ['search' => $search]))
            ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 1)->where('tickets.data.0.id', $first->public_id));
    }

    DB::table('users')->where('id', $this->owner->id)->update(['mobile' => '+8801712345678']);
    supportTestOpen(testBusinessAccount()->owner);

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->get(route('admin.support.index', ['search' => '01712-345678']))
        ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 2)->where('tickets.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$first->public_id, $second->public_id])->sort()->values()->all()));
});

it('is reachable before the business is activated', function () {
    $pending = testBusinessAccount(AccountStatus::KycPending);

    $this->actingAs($pending->owner)->get(route('support.index'))->assertOk();
});

it('never shows a partner another business\'s ticket or its files', function () {
    $file = UploadedFile::fake()->image('proof.png', 20, 20);
    $theirs = supportTestOpen(testBusinessAccount()->owner, files: [$file]);
    $attachment = $theirs->messages()->first()->attachments()->first();

    $this->actingAs($this->owner)->get(route('support.show', $theirs->public_id))->assertNotFound();
    $this->actingAs($this->owner)->post(route('support.replies.store', $theirs->public_id), ['body' => 'Hello'])->assertNotFound();
    $this->actingAs($this->owner)->get(route('support.attachments.show', [$theirs->public_id, $attachment->public_id]))->assertNotFound();

    $this->actingAs($this->owner)
        ->get(route('support.index'))
        ->assertInertia(fn (Assert $page) => $page->has('tickets.data', 0));
});

it('keeps internal notes, and their files, away from the partner', function () {
    $ticket = supportTestOpen($this->owner);
    $agent = supportTestDepartmentMember();

    Notification::fake();

    $this->actingAs($agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), [
            'body' => 'Courier says the address is wrong. Do not tell the partner yet.',
            'internal' => true,
            'attachments' => [UploadedFile::fake()->image('courier.png', 20, 20)],
        ])
        ->assertSessionHasNoErrors();

    $note = SupportTicketMessage::query()->where('visibility', 'internal')->sole();
    $noteFile = $note->attachments()->sole();

    Notification::assertNotSentTo($this->owner, SupportTicketActivity::class);

    $this->actingAs($this->owner)
        ->get(route('support.show', $ticket->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages', 1)
            ->where('messages.0.from', 'partner'))
        ->assertDontSee('Do not tell the partner');

    $this->actingAs($this->owner)
        ->get(route('support.attachments.show', [$ticket->public_id, $noteFile->public_id]))
        ->assertNotFound();
});

it('moves an awaiting ticket back to in progress when the partner replies, and tells the agent', function () {
    $agent = supportTestDepartmentMember();
    $ticket = supportTestOpen($this->owner);

    $this->actingAs($agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Which customer was it?', 'then' => 'awaiting_reply'])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->status)->toBe(SupportTicketStatus::AwaitingReply);

    Notification::fake();

    $this->actingAs($this->owner)
        ->post(route('support.replies.store', $ticket->public_id), ['body' => 'Rahim, order from Monday.'])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->status)->toBe(SupportTicketStatus::InProgress);
    Notification::assertSentTo($agent, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.partner_replied');
});

it('lets the partner close with a reason, reopen within the window, and not after it', function () {
    $ticket = supportTestOpen($this->owner);

    $this->actingAs($this->owner)->post(route('support.close', $ticket->public_id), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->owner)->post(route('support.close', $ticket->public_id), ['reason' => 'Fixed it myself'])->assertSessionHasNoErrors();

    expect($ticket->fresh()->status)->toBe(SupportTicketStatus::Closed);

    $this->actingAs($this->owner)->post(route('support.replies.store', $ticket->public_id), ['body' => 'Hello?'])->assertSessionHasErrors('body');

    $this->actingAs($this->owner)->post(route('support.reopen', $ticket->public_id))->assertSessionHasNoErrors();

    $reopened = $ticket->fresh();
    expect($reopened->status)->toBe(SupportTicketStatus::Open)
        ->and($reopened->resolution_cycle)->toBe(2);

    $this->actingAs($this->owner)->post(route('support.close', $ticket->public_id), ['reason' => 'Done'])->assertSessionHasNoErrors();
    $this->travel(config('support.reopen_window_days') + 1)->days();

    $this->actingAs($this->owner)->post(route('support.reopen', $ticket->public_id))->assertSessionHasErrors('reason');
});

it('lets the partner rate a resolution once', function () {
    $agent = supportTestDepartmentMember();
    $ticket = supportTestOpen($this->owner);

    $this->actingAs($this->owner)->post(route('support.rating.store', $ticket->public_id), ['rating' => 5])->assertSessionHasErrors('rating');

    $this->actingAs($agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'The parcel was re-sent today.', 'then' => 'resolved'])
        ->assertSessionHasNoErrors();

    expect($ticket->fresh()->status)->toBe(SupportTicketStatus::Resolved)
        ->and($ticket->fresh()->resolution_summary)->toBe('The parcel was re-sent today.');

    $this->actingAs($this->owner)->post(route('support.rating.store', $ticket->public_id), ['rating' => 4, 'comment' => 'Quick'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('support.rating.store', $ticket->public_id), ['rating' => 1])->assertSessionHasErrors('rating');

    expect($ticket->feedback()->count())->toBe(1);
});

it('accepts images and PDFs, refuses anything else, and serves a file only to its own partner', function () {
    $ticket = supportTestOpen($this->owner, files: [UploadedFile::fake()->image('screen.png', 30, 30)]);
    $attachment = $ticket->messages()->first()->attachments()->sole();

    $this->actingAs($this->owner)
        ->get(route('support.attachments.show', [$ticket->public_id, $attachment->public_id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $this->actingAs($this->owner)
        ->post(route('support.replies.store', $ticket->public_id), [
            'body' => 'Here is the installer',
            'attachments' => [UploadedFile::fake()->createWithContent('setup.exe', "MZ\x90\x00binary")],
        ])
        ->assertSessionHasErrors('attachments');

    $this->actingAs($this->owner)
        ->post(route('support.replies.store', $ticket->public_id), [
            'body' => 'Too many',
            'attachments' => array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.png", 10, 10), range(1, 6)),
        ])
        ->assertSessionHasErrors('attachments');
});

it('marks a ticket unread for the partner only until they open it', function () {
    $agent = supportTestDepartmentMember();
    $manager = User::factory()->staffOf($this->account, AccountRole::Manager)->create();
    $ticket = supportTestOpen($this->owner);

    $this->travel(1)->minutes();
    $this->actingAs($agent)->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Looking into it.']);

    $unread = fn (User $reader) => $this->actingAs($reader)->get(route('support.index'))
        ->viewData('page')['props']['tickets']['data'][0]['unread'];

    expect($unread($this->owner))->toBeTrue()
        ->and($unread($manager))->toBeTrue();

    $this->actingAs($this->owner)->get(route('support.show', $ticket->public_id))->assertOk();

    expect($unread($this->owner))->toBeFalse()
        ->and($unread($manager))->toBeTrue();
});

it('shows the newest message under each ticket in both lists, and a note only to staff', function () {
    $ticket = supportTestOpen($this->owner);
    $agent = supportTestDepartmentMember();

    $this->actingAs($agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => "Checking with   the courier\nnow."])
        ->assertSessionHasNoErrors();
    $this->actingAs($agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Rider lost the parcel. Do not tell the partner yet.', 'internal' => true])
        ->assertSessionHasNoErrors();

    // The partner's line is the last message they may read, run together on one line.
    $this->actingAs($this->owner)
        ->get(route('support.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('tickets.data.0.preview', 'Checking with the courier now.')
            ->where('tickets.data.0.preview_from', 'staff')
            ->where('tickets.data.0.preview_internal', false))
        ->assertDontSee('Rider lost the parcel');

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.support.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('tickets.data.0.preview', 'Rider lost the parcel. Do not tell the partner yet.')
            ->where('tickets.data.0.preview_internal', true));
});
