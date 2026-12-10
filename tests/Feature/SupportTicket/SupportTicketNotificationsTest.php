<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\Notification\Models\ShortLink;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Notification\ShortLinks;
use App\Domain\SupportTicket\Actions\ComposeSupportTicketUpdate;
use App\Domain\SupportTicket\Actions\NotifySupportTicketPartners;
use App\Domain\SupportTicket\Enums\SupportDeliveryStatus;
use App\Domain\SupportTicket\Enums\SupportNotificationKind;
use App\Domain\SupportTicket\Jobs\DeliverSupportTicketNotification;
use App\Domain\SupportTicket\Models\SupportAgentSignature;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportDepartment;
use App\Domain\SupportTicket\Models\SupportNotificationDelivery;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\SupportNotificationSettings;
use App\Domain\SupportTicket\SupportSignatures;
use App\Models\User;
use App\Notifications\Support\SupportTicketUpdateMail;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * What the partner side is told about their support tickets: an email on
 * every update, always, in Banij's design and signed by the agent who acted;
 * a text as well when support SMS is switched on; and a log of each.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount();
    $this->partner = $this->account->owner;
    $this->partner->forceFill(['mobile' => '01712345678', 'mobile_verified_at' => now()])->save();

    $this->agent = testPlatformStaff(PlatformRole::OrderManager);
    $this->agent->forceFill(['name' => 'Rafi Ahmed'])->save();
    SupportDepartment::query()->where('key', 'operations')->firstOrFail()->members()->attach($this->agent->id);
});

function notifyTicket(User $partner): SupportTicket
{
    test()->actingAs($partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', 'orders_delivery')->value('public_id'),
        'subject' => 'Parcel never arrived',
        'description' => 'Order 1042 was marked delivered but the customer never got it.',
    ])->assertSessionHasNoErrors();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

/** @return Collection<int, SupportNotificationDelivery> */
function notifyDeliveries(SupportTicket $ticket, ?string $channel = null)
{
    return SupportNotificationDelivery::query()
        ->where('support_ticket_id', $ticket->id)
        ->when($channel, fn ($query) => $query->where('channel', $channel))
        ->orderBy('id')
        ->get();
}

it('emails the partner when a ticket is opened, and logs it as sent', function () {
    Notification::fake();

    $ticket = notifyTicket($this->partner);

    $mail = notifyDeliveries($ticket, 'mail');
    expect($mail)->toHaveCount(1)
        ->and($mail[0]->kind)->toBe(SupportNotificationKind::Created)
        ->and($mail[0]->status)->toBe(SupportDeliveryStatus::Sent)
        ->and($mail[0]->recipient)->toBe($this->partner->email)
        ->and($mail[0]->attempts)->toBe(1);

    Notification::assertSentTo($this->partner, SupportTicketUpdateMail::class, function (SupportTicketUpdateMail $n) use ($ticket) {
        return $n->update->kind === 'created'
            && str_contains($n->update->subjectLine, $ticket->reference)
            && $n->update->url === route('support.show', $ticket->public_id);
    });

    // SMS is off until switched on.
    expect(notifyDeliveries($ticket, 'sms'))->toHaveCount(0);
});

it('sends the agent\'s reply, the status, the date, the agent and a reply button', function () {
    $ticket = notifyTicket($this->partner);
    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => "We checked with the courier.\nA new parcel goes out today."])
        ->assertSessionHasNoErrors();

    $sent = null;
    Notification::assertSentTo($this->partner, SupportTicketUpdateMail::class, function (SupportTicketUpdateMail $n) use (&$sent) {
        $sent = $n;

        return true;
    });

    $update = $sent->update;
    expect($update->kind)->toBe('replied')
        ->and($update->body)->toBe("We checked with the courier.\nA new parcel goes out today.")
        ->and($update->status['label'])->toBe('In progress')
        ->and($update->agentName)->toBe('Rafi Ahmed')
        ->and($update->action)->toBe('View Ticket & Reply')
        ->and($update->signature)->toBe(['Best regards,', app(SupportNotificationSettings::class)->team()]);

    // The rendered email: Banij's layout, the facts, the reply kept as lines, the button.
    $html = (string) $sent->toMail($this->partner)->render();
    expect($html)
        ->toContain('#'.$ticket->reference)
        ->toContain('Parcel never arrived')
        ->toContain('In progress')
        ->toContain('Rafi Ahmed')
        ->toContain('We checked with the courier.<br>A new parcel goes out today.')
        ->toContain('View Ticket &amp; Reply')
        ->toContain(route('support.show', $ticket->public_id))
        ->toContain('banij-footer');
});

it('escapes what the agent wrote', function () {
    $ticket = notifyTicket($this->partner);
    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => '<script>alert(1)</script> fixed'])
        ->assertSessionHasNoErrors();

    Notification::assertSentTo($this->partner, SupportTicketUpdateMail::class, function (SupportTicketUpdateMail $n) {
        $html = (string) $n->toMail($this->partner)->render();

        return ! str_contains($html, '<script>alert(1)</script>') && str_contains($html, '&lt;script&gt;');
    });
});

it('signs with the agent\'s own signature, built or written, and names them', function () {
    $ticket = notifyTicket($this->partner);

    SupportAgentSignature::query()->create([
        'user_id' => $this->agent->id,
        'full_name' => 'Rafiul Ahmed',
        'designation' => 'Senior Support Executive',
        'department' => 'Partner Support',
    ]);

    Notification::fake();
    $this->actingAs($this->agent)->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'On it.']);

    Notification::assertSentTo($this->partner, SupportTicketUpdateMail::class, fn (SupportTicketUpdateMail $n) => $n->update->agentName === 'Rafiul Ahmed'
        && $n->update->signature === ['Best regards,', 'Rafiul Ahmed', 'Senior Support Executive', 'Partner Support', app(SupportNotificationSettings::class)->team()]);

    SupportAgentSignature::query()->where('user_id', $this->agent->id)->update(['custom_signature' => "Thanks,\nRafi from Support"]);

    expect(app(SupportSignatures::class)->for($this->agent))->toBe("Thanks,\nRafi from Support");
});

it('falls back to the company signature, the one written in settings when there is one', function () {
    $signatures = app(SupportSignatures::class);
    $settings = app(SupportNotificationSettings::class);

    expect($signatures->for($this->agent))->toBe($settings->builtInSignature())
        ->and($signatures->for(null))->toBe($settings->builtInSignature());

    // An empty row signs like no row.
    SupportAgentSignature::query()->create(['user_id' => $this->agent->id]);
    $settings->setCompanySignature("Warm regards,\nThe Support Desk");

    expect($signatures->for($this->agent))->toBe("Warm regards,\nThe Support Desk");
});

it('sends one email for a reply that also resolves the ticket', function () {
    $ticket = notifyTicket($this->partner);
    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Refunded the order.', 'then' => 'resolved'])
        ->assertSessionHasNoErrors();

    Notification::assertSentToTimes($this->partner, SupportTicketUpdateMail::class, 1);

    $mail = notifyDeliveries($ticket, 'mail')->where('kind', '!=', SupportNotificationKind::Created)->values();
    expect($mail)->toHaveCount(1)
        ->and($mail[0]->kind)->toBe(SupportNotificationKind::Replied)
        ->and($mail[0]->ticket_status->value)->toBe('resolved');
});

it('emails on every status change, with the resolution and who changed it', function () {
    $ticket = notifyTicket($this->partner);
    Notification::fake();

    $this->actingAs($this->agent)->put(route('admin.support.status.update', $ticket->public_id), ['status' => 'in_progress'])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->put(route('admin.support.status.update', $ticket->public_id), ['status' => 'awaiting_reply'])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->put(route('admin.support.status.update', $ticket->public_id), ['status' => 'resolved', 'resolution_summary' => 'Courier re-delivered it.'])->assertSessionHasNoErrors();
    $this->actingAs($this->partner)->post(route('support.reopen', $ticket->public_id))->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->put(route('admin.support.status.update', $ticket->public_id), ['status' => 'closed', 'reason' => 'Duplicate'])->assertSessionHasNoErrors();

    $kinds = notifyDeliveries($ticket, 'mail')->map(fn ($d) => $d->kind->value)->all();
    expect($kinds)->toBe(['created', 'in_progress', 'awaiting_reply', 'resolved', 'reopened', 'closed']);
    expect(notifyDeliveries($ticket, 'mail')->every(fn ($d) => $d->status === SupportDeliveryStatus::Sent))->toBeTrue();

    Notification::assertSentTo($this->partner, SupportTicketUpdateMail::class, fn (SupportTicketUpdateMail $n) => $n->update->kind === 'resolved'
        && $n->update->body === 'Courier re-delivered it.'
        && $n->update->bodyLabel === 'Resolution'
        && $n->update->agentName === 'Rafi Ahmed');

    // A closed ticket cannot be answered, so the button only views it.
    Notification::assertSentTo($this->partner, SupportTicketUpdateMail::class, fn (SupportTicketUpdateMail $n) => $n->update->kind === 'closed'
        && $n->update->action === 'View Ticket');

    // What the partner did themselves is signed by the company, not an agent.
    $reopened = notifyDeliveries($ticket, 'mail')->firstWhere('kind', SupportNotificationKind::Reopened);
    expect($reopened->agent_id)->toBeNull();
});

it('never emails about an internal note', function () {
    $ticket = notifyTicket($this->partner);
    Notification::fake();

    $this->actingAs($this->agent)
        ->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Partner seems confused.', 'internal' => true])
        ->assertSessionHasNoErrors();

    Notification::assertNotSentTo($this->partner, SupportTicketUpdateMail::class);
    expect(notifyDeliveries($ticket))->toHaveCount(1);
});

it('never sends the same update twice, however often it is announced or run', function () {
    $ticket = notifyTicket($this->partner);
    Notification::fake();

    $notify = app(NotifySupportTicketPartners::class);
    $notify->handle($ticket, SupportNotificationKind::InProgress, 'same-occurrence', collect([$this->partner]));
    $notify->handle($ticket, SupportNotificationKind::InProgress, 'same-occurrence', collect([$this->partner]));

    $rows = notifyDeliveries($ticket, 'mail')->where('kind', SupportNotificationKind::InProgress);
    expect($rows)->toHaveCount(1);

    // Running the job again on a sent row does nothing.
    (new DeliverSupportTicketNotification($rows->first()->id))->handle(
        app(ComposeSupportTicketUpdate::class),
        app(SmsChannel::class),
    );

    Notification::assertSentToTimes($this->partner, SupportTicketUpdateMail::class, 1);
});

it('texts the partner as well, with a short link, only when support SMS is switched on', function () {
    app(SupportNotificationSettings::class)->setSmsEnabled(true);

    $ticket = notifyTicket($this->partner);

    $sms = notifyDeliveries($ticket, 'sms');
    expect($sms)->toHaveCount(1)
        ->and($sms[0]->recipient)->toBe('01712345678')
        ->and($sms[0]->sms_message_id)->not->toBeNull();

    $record = SmsMessageRecord::query()->findOrFail($sms[0]->sms_message_id);
    $link = ShortLink::query()->where('purpose', 'support_ticket')->firstOrFail();

    expect($record->event)->toBe('support_ticket_update')
        ->and($record->body)->toContain('#'.$ticket->reference)
        ->and($record->body)->toContain(route('short-link', $link->code))
        ->and($link->target)->toBe(route('support.show', $ticket->public_id, false))
        ->and($link->user_id)->toBe($this->partner->id);

    // The next text about the same ticket reuses the link.
    $this->actingAs($this->agent)->post(route('admin.support.replies.store', $ticket->public_id), ['body' => 'Checking.']);

    expect(ShortLink::query()->count())->toBe(1)
        ->and(notifyDeliveries($ticket, 'sms'))->toHaveCount(2);
});

it('skips the text, but still emails, for someone without a verified mobile', function () {
    app(SupportNotificationSettings::class)->setSmsEnabled(true);
    $this->partner->forceFill(['mobile_verified_at' => null])->save();

    $ticket = notifyTicket($this->partner);

    $sms = notifyDeliveries($ticket, 'sms')->first();
    expect($sms->status)->toBe(SupportDeliveryStatus::Skipped)
        ->and($sms->error)->toBe('No verified mobile number.')
        ->and(notifyDeliveries($ticket, 'mail')->first()->status)->toBe(SupportDeliveryStatus::Sent);
});

it('keeps the ticket and the email going when the text fails', function () {
    app(SupportNotificationSettings::class)->setSmsEnabled(true);

    $this->mock(SmsChannel::class)
        ->shouldReceive('send')->andThrow(new RuntimeException('Gateway down'));

    $ticket = notifyTicket($this->partner);

    expect($ticket->exists)->toBeTrue()
        ->and(notifyDeliveries($ticket, 'mail')->first()->status)->toBe(SupportDeliveryStatus::Sent)
        ->and(notifyDeliveries($ticket, 'sms')->first()->status)->toBeIn([SupportDeliveryStatus::Pending, SupportDeliveryStatus::Failed])
        ->and(notifyDeliveries($ticket, 'sms')->first()->error)->toContain('Gateway down');
});

it('retries a failed email, and marks it failed after the last attempt', function () {
    Queue::fake();
    $ticket = notifyTicket($this->partner);
    $delivery = notifyDeliveries($ticket, 'mail')->first();
    expect($delivery->status)->toBe(SupportDeliveryStatus::Pending);

    Notification::shouldReceive('sendNow')->andThrow(new RuntimeException('SMTP refused'));

    $job = new DeliverSupportTicketNotification($delivery->id);
    $run = fn () => $job->withFakeQueueInteractions()->handle(
        app(ComposeSupportTicketUpdate::class),
        app(SmsChannel::class),
    );

    $run();
    $job->assertReleased(60);
    expect($delivery->fresh()->status)->toBe(SupportDeliveryStatus::Pending)
        ->and($delivery->fresh()->attempts)->toBe(1)
        ->and($delivery->fresh()->error)->toContain('SMTP refused');

    $job = new DeliverSupportTicketNotification($delivery->id);
    $run = fn () => $job->withFakeQueueInteractions()->handle(app(ComposeSupportTicketUpdate::class), app(SmsChannel::class));
    $run();
    $job->assertReleased(300);

    $job = new DeliverSupportTicketNotification($delivery->id);
    $job->withFakeQueueInteractions()->handle(app(ComposeSupportTicketUpdate::class), app(SmsChannel::class));
    $job->assertNotReleased();

    expect($delivery->fresh()->status)->toBe(SupportDeliveryStatus::Failed)
        ->and($delivery->fresh()->attempts)->toBe(3)
        ->and($delivery->fresh()->failed_at)->not->toBeNull();
});

it('redirects a short link to its page, and refuses an expired or unknown one', function () {
    $url = app(ShortLinks::class)->to('/support/abc', 'support_ticket', $this->partner, CarbonImmutable::now()->addDay());
    $code = basename($url);

    expect($code)->toMatch('/^[A-Za-z0-9]{10}$/');

    $this->get($url)->assertRedirect('/support/abc');
    expect(ShortLink::query()->where('code', $code)->value('clicks'))->toBe(1);

    $this->get('/t/AAAAAAAAAA')->assertNotFound();

    ShortLink::query()->where('code', $code)->update(['expires_at' => now()->subMinute()]);
    $this->get($url)->assertNotFound();
});

it('leads a short link through sign-in, and only to the partner\'s own ticket', function () {
    $ticket = notifyTicket($this->partner);
    $url = app(ShortLinks::class)->to(route('support.show', $ticket->public_id, false), 'support_ticket', $this->partner);

    auth()->logout();
    $this->get($url)->assertRedirect(route('support.show', $ticket->public_id, false));
    $this->get(route('support.show', $ticket->public_id))->assertRedirect(route('login'));

    $stranger = testBusinessAccount()->owner;
    $this->actingAs($stranger)->get(route('support.show', $ticket->public_id))->assertNotFound();
});

it('switches support SMS on and off and keeps the company signature, for settings managers only', function () {
    $admin = testPlatformStaff(PlatformRole::Admin);

    $this->actingAs($this->agent)->put(route('admin.support.settings.notifications.update'), ['sms' => true])->assertForbidden();
    $this->actingAs($this->partner)->put(route('admin.support.settings.notifications.update'), ['sms' => true])->assertForbidden();

    $this->actingAs($admin)->put(route('admin.support.settings.notifications.update'), ['sms' => true])->assertSessionHasNoErrors();
    expect(app(SupportNotificationSettings::class)->smsEnabled())->toBeTrue();

    $this->actingAs($admin)->put(route('admin.support.settings.signature.update'), ['signature' => str_repeat('a', 1001)])->assertSessionHasErrors('signature');
    $this->actingAs($admin)->put(route('admin.support.settings.signature.update'), ['signature' => "Regards,\nBanij Care"])->assertSessionHasNoErrors();
    expect(app(SupportNotificationSettings::class)->companySignature())->toBe("Regards,\nBanij Care");

    $this->actingAs($admin)->put(route('admin.support.settings.agents.signature.update', $this->agent->public_id), [
        'full_name' => 'Rafi A.',
        'designation' => 'Lead',
    ])->assertSessionHasNoErrors();
    expect(app(SupportSignatures::class)->for($this->agent))->toContain('Rafi A.');

    // Only people who can work tickets have a signature.
    $this->actingAs($admin)->put(route('admin.support.settings.agents.signature.update', $this->partner->public_id), ['full_name' => 'X'])->assertNotFound();

    $this->actingAs($admin)
        ->get(route('admin.support.settings.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('partner_notifications.sms', true)
            // The header bell's shared prop is left alone.
            ->where('notifications', fn ($bell) => is_iterable($bell))
            ->where('signatures.company', "Regards,\nBanij Care")
            ->where('signatures.agents', fn ($agents) => collect($agents)->contains(fn ($a) => $a['id'] === $this->agent->public_id && str_contains($a['preview'], 'Rafi A.'))));
});

it('lets an agent keep their own signature, and nobody else', function () {
    $this->actingAs($this->agent)
        ->get(route('admin.support.signature.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/support/signature')->where('agent.name', 'Rafi Ahmed'));

    $this->actingAs($this->agent)
        ->put(route('admin.support.signature.update'), ['full_name' => 'Rafi', 'designation' => str_repeat('d', 121)])
        ->assertSessionHasErrors('designation');

    $this->actingAs($this->agent)
        ->put(route('admin.support.signature.update'), ['full_name' => 'Rafi', 'designation' => 'Support Executive', 'department' => ''])
        ->assertSessionHasNoErrors();

    $row = SupportAgentSignature::query()->where('user_id', $this->agent->id)->firstOrFail();
    expect($row->designation)->toBe('Support Executive')
        ->and($row->department)->toBeNull()
        ->and($row->updated_by)->toBe($this->agent->id);

    $this->actingAs($this->partner)->get(route('admin.support.signature.edit'))->assertForbidden();
    $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))->get(route('admin.support.signature.edit'))->assertForbidden();
});

it('shows staff every email and text a ticket sent, and how each went', function () {
    app(SupportNotificationSettings::class)->setSmsEnabled(true);
    $this->partner->forceFill(['mobile_verified_at' => null])->save();
    $ticket = notifyTicket($this->partner);

    $this->actingAs($this->agent)
        ->get(route('admin.support.show', $ticket->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->has('deliveries', 2)
            ->where('deliveries.0.channel', 'sms')
            ->where('deliveries.0.status', 'skipped')
            ->where('deliveries.0.error', 'No verified mobile number.')
            ->where('deliveries.1.channel', 'mail')
            ->where('deliveries.1.status', 'sent')
            ->where('deliveries.1.kind', 'Ticket received')
            ->where('deliveries.1.recipient', $this->partner->email));
});
