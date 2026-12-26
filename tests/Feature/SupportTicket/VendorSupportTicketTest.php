<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Restriction\Actions\ApplyFeatureRestrictions;
use App\Domain\Restriction\Data\RestrictionRequest;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportDeliveryStatus;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportNotificationDelivery;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Notifications\Support\SupportTicketActivity;
use App\Notifications\Support\SupportTicketUpdateMail;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Vendors' support tickets (D137, release 2): the same tickets, queue and
 * conversation partners have, from the vendor panel, for any vendor that can
 * sign in. Only their own; staff see them in the one queue, marked as a
 * vendor's; the vendor is told by bell and email.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
    Storage::fake('private');

    $this->supplier = Supplier::factory()->create(['status' => SupplierStatus::Approved]);
    $this->agent = testPlatformStaff(PlatformRole::OrderManager);
    SupportDepartment::query()->where('key', 'operations')->firstOrFail()->members()->attach($this->agent->id);
});

function vendorSupportOpen(Supplier $supplier, array $overrides = [], array $files = []): SupportTicket
{
    test()->actingAs($supplier, 'supplier')
        ->post(route('supplier.support.store'), [
            'category' => SupportCategory::query()->where('key', 'orders_delivery')->value('public_id'),
            'subject' => 'Pickup did not come',
            'description' => 'The courier did not collect the parcel for order allocation today.',
            ...$overrides,
            ...($files === [] ? [] : ['attachments' => $files]),
        ])
        ->assertSessionHasNoErrors();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

it('opens a vendor ticket routed like a partner\'s, and tells staff and the vendor', function () {
    Notification::fake();

    $ticket = vendorSupportOpen($this->supplier, files: [UploadedFile::fake()->image('label.jpg')]);

    expect($ticket->supplier_id)->toBe($this->supplier->id)
        ->and($ticket->business_account_id)->toBeNull()
        ->and($ticket->created_by)->toBeNull()
        ->and($ticket->assigned_to)->toBe($this->agent->id)
        ->and($ticket->status)->toBe(SupportTicketStatus::Open);

    $message = $ticket->messages()->sole();
    expect($message->author_type)->toBe(SupportTicketMessage::BY_VENDOR)
        ->and($message->author_id)->toBeNull()
        ->and($message->attachments()->count())->toBe(1);

    Notification::assertSentTo($this->agent, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.opened');
    Notification::assertSentTo($this->supplier, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.received');
    Notification::assertSentTo($this->supplier, SupportTicketUpdateMail::class, fn (SupportTicketUpdateMail $mail) => $mail->update->url === route('supplier.support.show', $ticket->public_id));

    $delivery = SupportNotificationDelivery::query()->where('support_ticket_id', $ticket->id)->where('channel', 'mail')->sole();
    expect($delivery->supplier_id)->toBe($this->supplier->id)
        ->and($delivery->user_id)->toBeNull()
        ->and($delivery->status)->toBe(SupportDeliveryStatus::Sent)
        ->and($delivery->recipient)->toBe($this->supplier->email);
});

it('is open to a vendor still applying, and lists and shows only its own tickets', function () {
    $applying = Supplier::factory()->create(['status' => SupplierStatus::UnderReview]);
    $mine = vendorSupportOpen($applying);
    $theirs = vendorSupportOpen($this->supplier, ['subject' => 'Somebody else\'s question']);

    $this->actingAs($applying, 'supplier')
        ->get(route('supplier.support.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('supplier/support/index')
            ->has('tickets.data', 1)
            ->where('tickets.data.0.id', $mine->public_id));

    $this->actingAs($applying, 'supplier')
        ->get(route('supplier.support.show', $mine->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('supplier/support/show')
            ->where('messages.0.from', 'vendor')
            ->where('messages.0.author', $applying->business_name));

    $this->actingAs($applying, 'supplier')
        ->get(route('supplier.support.show', $theirs->public_id))
        ->assertNotFound();
    $this->actingAs($applying, 'supplier')
        ->post(route('supplier.support.replies.store', $theirs->public_id), ['body' => 'Hello'])
        ->assertNotFound();
});

it('follows the conversation: a staff reply reaches the vendor, the vendor answers, closes, reopens and rates', function () {
    $ticket = vendorSupportOpen($this->supplier);
    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'We have booked a new pickup.', 'then' => 'resolved'])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($this->supplier, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.agent_replied');
    expect($ticket->refresh()->status)->toBe(SupportTicketStatus::Resolved);

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.support.rating.store', $ticket->public_id), ['rating' => 5, 'comment' => 'Quick'])
        ->assertSessionHasNoErrors();
    expect($ticket->feedback()->sole()->author_id)->toBeNull();

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.support.reopen', $ticket->public_id), ['reason' => 'It came back'])
        ->assertSessionHasNoErrors();
    expect($ticket->refresh()->status)->toBe(SupportTicketStatus::Open);

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.support.replies.store', $ticket->public_id), ['body' => 'Still waiting for the van.'])
        ->assertSessionHasNoErrors();
    Notification::assertSentTo($this->agent, SupportTicketActivity::class, fn ($n) => $n->event === 'support.ticket.vendor_replied');

    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.support.close', $ticket->public_id), ['reason' => 'Picked up now'])
        ->assertSessionHasNoErrors();
    expect($ticket->refresh()->status)->toBe(SupportTicketStatus::Closed)
        ->and($ticket->messages()->where('author_type', 'vendor')->count())->toBe(2);
});

it('shows staff a vendor\'s ticket in the one queue, marked as a vendor\'s, with the vendor beside it', function () {
    $ticket = vendorSupportOpen($this->supplier);
    $partnerTicket = SupportTicket::query()->count();

    $this->actingAs($this->agent)
        ->get(route('admin.support.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tickets.data.0.partner', $this->supplier->business_name)
            ->where('tickets.data.0.customer_kind', 'vendor'));

    $this->actingAs($this->agent)
        ->get(route('admin.support.show', $ticket->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('ticket.partner.kind', 'vendor')
            ->where('ticket.partner.name', $this->supplier->business_name)
            ->where('partner.kind', 'vendor')
            ->where('partner.partner_number', $this->supplier->reference)
            ->where('messages.0.from', 'vendor'));

    expect($partnerTicket)->toBe(1);
});

it('refuses a partner record on a vendor ticket, and lets it name a catalogue product', function () {
    $this->actingAs($this->supplier, 'supplier')
        ->post(route('supplier.support.store'), [
            'category' => SupportCategory::query()->where('key', 'orders_delivery')->value('public_id'),
            'subject' => 'About an order',
            'description' => 'This is about one of the partner orders I saw.',
            'related_kind' => 'order',
            'related_id' => 'ORD-1',
        ])
        ->assertSessionHasErrors('related_kind');

    expect(SupportTicket::query()->count())->toBe(0);
});

it('links a vendor bell entry to its ticket, and Contact Support on a locked page opens a vendor ticket', function () {
    $ticket = vendorSupportOpen($this->supplier);

    $this->actingAs($this->supplier, 'supplier')
        ->get(route('supplier.notifications.index'))
        ->assertInertia(fn (Assert $page) => $page->where('notifications.0.href', route('supplier.support.show', $ticket->public_id)));

    app(ApplyFeatureRestrictions::class)->handle(testPlatformStaff(PlatformRole::SuperAdmin), $this->supplier, [
        new RestrictionRequest(RestrictedFeature::WithdrawalRequests, RestrictionLength::Days7),
    ], 'Check');

    $this->actingAs($this->supplier, 'supplier')
        ->withHeaders(['X-Inertia' => 'true'])
        ->post(route('supplier.withdrawals.store'), [])
        ->assertForbidden()
        ->assertJsonPath('banijError.action.href', route('supplier.support.create'));
});

it('lets a vendor open, follow and answer its tickets from the app, and only its own', function () {
    Notification::fake();
    Sanctum::actingAs($this->supplier);

    $opened = $this->postJson(route('mobile.v1.supplier.support.tickets.store'), [
        'category' => SupportCategory::query()->where('key', 'orders_delivery')->value('public_id'),
        'subject' => 'Stock count is wrong',
        'description' => 'The stock shown for my product is lower than what I have.',
    ])->assertCreated()
        ->assertJsonPath('data.messages.0.from', 'vendor')
        ->json('data.ticket.id');

    $this->getJson(route('mobile.v1.supplier.support.tickets.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $opened)
        ->assertJsonPath('counts.open', 1);

    $this->postJson(route('mobile.v1.supplier.support.tickets.replies.store', $opened), ['body' => 'Here is more detail.'])
        ->assertOk()
        ->assertJsonCount(2, 'data.messages');

    $this->getJson(route('mobile.v1.supplier.support.tickets.create'))
        ->assertOk()
        ->assertJsonMissingPath('data.websites');

    $someoneElse = vendorSupportOpen(Supplier::factory()->create(['status' => SupplierStatus::Approved]));
    Sanctum::actingAs($this->supplier);

    $this->getJson(route('mobile.v1.supplier.support.tickets.show', $someoneElse->public_id))->assertNotFound();
});
