<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Order\Models\Order;
use App\Domain\SupportTicket\Actions\PostSupportMessage;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * A partner's support tickets over the mobile API: the web's tickets, rules and
 * actions, with files opened through the bearer token. Scoped to the partner's
 * own account, open before activation, and an internal note never reaches the app.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
    Storage::fake('private');

    $this->account = testBusinessAccount();
    $this->owner = $this->account->owner;
});

function mobileSupportOpen(User $partner, array $overrides = []): TestResponse
{
    Sanctum::actingAs($partner);

    return test()->post(route('mobile.v1.support.tickets.store'), [
        'category' => SupportCategory::query()->where('key', 'orders_delivery')->firstOrFail()->public_id,
        'subject' => 'Order not delivered',
        'description' => 'My customer has not received the parcel after five days.',
        ...$overrides,
    ], ['Accept' => 'application/json']);
}

function mobileSupportAgent(): User
{
    $agent = testPlatformStaff(PlatformRole::OrderManager);
    SupportDepartment::query()->where('key', 'operations')->firstOrFail()->members()->attach($agent->id);

    return $agent;
}

test('opens a ticket with a file, and the file opens with the token only for its own partner', function () {
    $response = mobileSupportOpen($this->owner, ['attachments' => [UploadedFile::fake()->image('proof.png', 20, 20)]])
        ->assertCreated()
        ->assertJsonPath('data.ticket.status', 'open')
        ->assertJsonPath('data.ticket.can.reply', true)
        ->assertJsonPath('data.messages.0.from', 'partner')
        ->assertJsonStructure(['message', 'limits' => ['max_files', 'accept']]);

    $ticket = SupportTicket::query()->sole();
    $file = $response->json('data.messages.0.attachments.0');

    expect($ticket->business_account_id)->toBe($this->account->id)
        ->and($ticket->department?->key)->toBe('operations')
        ->and($response->json('data.ticket.reference'))->toBe($ticket->reference)
        ->and($file['url'])->toBe(route('mobile.v1.support.tickets.attachments.show', [$ticket->public_id, $file['id']]));

    $this->get($file['url'])->assertOk()->assertHeader('Content-Type', 'image/png');

    Sanctum::actingAs(testBusinessAccount()->owner);

    $this->getJson(route('mobile.v1.support.tickets.show', $ticket->public_id))->assertNotFound();
    $this->getJson($file['url'])->assertNotFound();
    $this->postJson(route('mobile.v1.support.tickets.replies.store', $ticket->public_id), ['body' => 'Hello'])->assertNotFound();
    $this->getJson(route('mobile.v1.support.tickets.index'))->assertOk()->assertJsonCount(0, 'data');
});

test('refuses a bad form, a file type it does not take, and another account\'s order', function () {
    mobileSupportOpen($this->owner, ['subject' => 'Hi', 'description' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['subject', 'description']);

    mobileSupportOpen($this->owner, ['attachments' => [UploadedFile::fake()->createWithContent('setup.exe', "MZ\x90\x00binary")]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachments');

    $theirs = Order::factory()->create(['business_account_id' => testBusinessAccount()->id]);

    mobileSupportOpen($this->owner, ['related_kind' => 'order', 'related_id' => $theirs->public_id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('related_id');

    expect(SupportTicket::query()->count())->toBe(0);
});

test('is open before activation, closed to staff without support access, and says so on the website list', function () {
    $pending = testBusinessAccount(AccountStatus::KycPending);
    Sanctum::actingAs($pending->owner);

    $this->getJson(route('mobile.v1.support.tickets.create'))
        ->assertOk()
        ->assertJsonStructure(['data' => ['categories' => [['value', 'label', 'related_kinds']], 'websites', 'related', 'limits']]);
    mobileSupportOpen($pending->owner)->assertCreated();

    $this->getJson(route('mobile.v1.websites.index'))->assertForbidden();

    Sanctum::actingAs($this->owner);
    $this->getJson(route('mobile.v1.websites.index'))->assertOk()->assertJsonPath('can.contact_support', true);

    $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();
    Sanctum::actingAs($staff);

    $this->getJson(route('mobile.v1.websites.index'))->assertOk()->assertJsonPath('can.contact_support', false);
    $this->getJson(route('mobile.v1.support.tickets.index'))->assertForbidden();
    mobileSupportOpen($staff)->assertForbidden();
});

test('lists tickets with Banij\'s unread reply first, narrows them, and opening one marks it read', function () {
    $agent = mobileSupportAgent();
    mobileSupportOpen($this->owner, ['subject' => 'Parcel late'])->assertCreated();
    mobileSupportOpen($this->owner, ['subject' => 'Wallet question'])->assertCreated();
    $late = SupportTicket::query()->where('subject', 'Parcel late')->sole();

    $this->travel(1)->minutes();
    app(PostSupportMessage::class)->asStaff($agent, $late, 'Looking into it.', internal: false);

    Sanctum::actingAs($this->owner);

    $this->getJson(route('mobile.v1.support.tickets.index'))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $late->public_id)
        ->assertJsonPath('data.0.unread', true)
        ->assertJsonPath('data.0.preview', 'Looking into it.')
        ->assertJsonPath('counts.open', 1)
        ->assertJsonPath('counts.in_progress', 1)
        ->assertJsonStructure(['links', 'meta' => ['current_page', 'last_page', 'total'], 'statuses', 'categories', 'priorities']);

    $this->getJson(route('mobile.v1.support.tickets.index', ['search' => 'wallet']))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('filters.search', 'wallet');

    $this->getJson(route('mobile.v1.support.tickets.show', $late->public_id))->assertOk()->assertJsonCount(2, 'data.messages');

    $this->getJson(route('mobile.v1.support.tickets.index', ['unread' => 1]))->assertJsonCount(0, 'data');
});

test('keeps internal notes and their files away from the app', function () {
    mobileSupportOpen($this->owner)->assertCreated();
    $ticket = SupportTicket::query()->sole();

    $note = app(PostSupportMessage::class)->asStaff(
        mobileSupportAgent(),
        $ticket,
        'Courier says the address is wrong. Do not tell the partner yet.',
        internal: true,
        files: [UploadedFile::fake()->image('courier.png', 20, 20)],
    );

    Sanctum::actingAs($this->owner);

    $this->getJson(route('mobile.v1.support.tickets.show', $ticket->public_id))
        ->assertOk()
        ->assertJsonCount(1, 'data.messages')
        ->assertDontSee('Do not tell the partner');

    $this->getJson(route('mobile.v1.support.tickets.attachments.show', [$ticket->public_id, $note->attachments()->sole()->public_id]))
        ->assertNotFound();
});

test('replies, closes with a reason, reopens, and rates a resolution once', function () {
    $agent = mobileSupportAgent();
    mobileSupportOpen($this->owner)->assertCreated();
    $ticket = SupportTicket::query()->sole();
    Sanctum::actingAs($this->owner);

    $this->postJson(route('mobile.v1.support.tickets.replies.store', $ticket->public_id), ['body' => 'Rahim, order from Monday.'])
        ->assertOk()
        ->assertJsonCount(2, 'data.messages');

    $this->postJson(route('mobile.v1.support.tickets.close', $ticket->public_id), ['reason' => ''])->assertJsonValidationErrors('reason');
    $this->postJson(route('mobile.v1.support.tickets.close', $ticket->public_id), ['reason' => 'Fixed it myself'])
        ->assertOk()
        ->assertJsonPath('data.ticket.status', 'closed')
        ->assertJsonPath('data.ticket.can.reply', false)
        ->assertJsonPath('data.ticket.can.reopen', true);

    $this->postJson(route('mobile.v1.support.tickets.replies.store', $ticket->public_id), ['body' => 'Hello?'])->assertJsonValidationErrors('body');

    $this->postJson(route('mobile.v1.support.tickets.reopen', $ticket->public_id))->assertOk()->assertJsonPath('data.ticket.status', 'open');

    $this->postJson(route('mobile.v1.support.tickets.rating.store', $ticket->public_id), ['rating' => 5])->assertJsonValidationErrors('rating');

    app(PostSupportMessage::class)->asStaff($agent, $ticket->fresh(), 'The parcel was re-sent today.', internal: false, then: SupportTicketStatus::Resolved);

    $this->getJson(route('mobile.v1.support.tickets.show', $ticket->public_id))->assertJsonPath('data.ticket.can.rate', true);

    $this->postJson(route('mobile.v1.support.tickets.rating.store', $ticket->public_id), ['rating' => 4, 'comment' => 'Quick'])
        ->assertOk()
        ->assertJsonPath('data.ticket.feedback.rating', 4)
        ->assertJsonPath('data.ticket.can.rate', false);
    $this->postJson(route('mobile.v1.support.tickets.rating.store', $ticket->public_id), ['rating' => 1])->assertJsonValidationErrors('rating');
});
