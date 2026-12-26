<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Notification\BanijMailBrand;
use App\Domain\Notification\ShortLinks;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Data\SupportTicketUpdate;
use App\Domain\SupportTicket\Enums\SupportNotificationKind;
use App\Domain\SupportTicket\Models\SupportNotificationDelivery;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\SupportSignatures;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What an email or SMS about a ticket says, in the language of whoever reads
 * it (call it inside their locale). The text comes from the ticket as it is
 * when sent, apart from the status, which is the one the update made.
 *
 * The reply is the agent's public message only; an internal note never
 * reaches here, because no delivery is ever made for one.
 */
class ComposeSupportTicketUpdate
{
    /** How long an SMS link to a ticket keeps working. */
    public const LINK_DAYS = 90;

    public function __construct(
        protected SupportSignatures $signatures,
        protected BanijMailBrand $brand,
        protected ShortLinks $links,
    ) {}

    public function mail(SupportNotificationDelivery $delivery, User|Supplier $recipient): SupportTicketUpdate
    {
        $ticket = $delivery->ticket;
        $kind = $delivery->kind;
        $agentName = $delivery->agent !== null ? $this->signatures->nameOf($delivery->agent) : null;

        [$body, $bodyLabel] = $this->body($delivery);
        $attachments = $delivery->message?->attachments()->count() ?? 0;

        return new SupportTicketUpdate(
            kind: $kind->value,
            subjectLine: __('support.notify.subject.'.$kind->value, [
                'reference' => $ticket->reference,
                'subject' => Str::limit($ticket->subject, 70),
            ]),
            greeting: __('support.notify.greeting', ['name' => $recipient instanceof Supplier ? ($recipient->contact_person_name ?: $recipient->business_name) : $recipient->name]),
            intro: __('support.notify.intro.'.$kind->value, [
                'agent' => $agentName ?? __('support.notify.our_team'),
                'days' => (int) config('support.reopen_window_days', 7),
            ]),
            reference: $ticket->reference,
            ticketSubject: $ticket->subject,
            status: ['label' => $delivery->ticket_status->label(), 'tone' => $delivery->ticket_status->tone()],
            date: $this->local($delivery->occurred_at)->translatedFormat('d M Y, h:i A'),
            agentName: $agentName,
            body: $body,
            bodyLabel: $bodyLabel,
            attachments: $attachments > 0 ? trans_choice('support.notify.attachments', $attachments, ['count' => $attachments]) : null,
            signature: array_values(array_filter(
                array_map('trim', explode("\n", $this->signatures->for($delivery->agent))),
                fn (string $line) => $line !== '',
            )),
            url: $this->ticketUrl($ticket),
            action: $kind->invitesReply() ? __('support.notify.action_reply') : __('support.notify.action_view'),
            footnote: __('support.notify.why', ['brand' => $this->brand->details()['name']]),
        );
    }

    /** The ticket's own page on the partner panel, or the vendor panel for a vendor's (D137). */
    protected function ticketUrl(SupportTicket $ticket, bool $absolute = true): string
    {
        return $ticket->isVendors()
            ? route('supplier.support.show', $ticket->public_id, $absolute)
            : route('support.show', $ticket->public_id, $absolute);
    }

    /**
     * The text message: one line and a short link to the ticket, which leads
     * through sign-in to the partner's own ticket page.
     */
    public function sms(SupportNotificationDelivery $delivery, User|Supplier $recipient): string
    {
        $ticket = $delivery->ticket;

        $link = $this->links->to(
            $this->ticketUrl($ticket, false),
            'support_ticket',
            $recipient instanceof User ? $recipient : null,
            CarbonImmutable::now()->addDays(self::LINK_DAYS),
        );

        return __('support.notify.sms.'.$delivery->kind->value, [
            'brand' => $this->brand->details()['name'],
            'reference' => $ticket->reference,
            'date' => $this->local($delivery->occurred_at)->translatedFormat('d M Y'),
            'url' => $link,
        ]);
    }

    /**
     * What the email quotes: the agent's reply, or how the ticket was resolved.
     *
     * @return array{0: string|null, 1: string|null}
     */
    protected function body(SupportNotificationDelivery $delivery): array
    {
        $message = $delivery->message;

        if ($message !== null && ! $message->isInternal() && trim($message->body) !== '') {
            return [trim($message->body), __('support.notify.response')];
        }

        if ($delivery->kind === SupportNotificationKind::Resolved && filled($delivery->ticket->resolution_summary)) {
            return [trim((string) $delivery->ticket->resolution_summary), __('support.notify.resolution')];
        }

        return [null, null];
    }

    protected function local(CarbonImmutable $at): CarbonImmutable
    {
        return $at->setTimezone((string) config('app.timezone'));
    }
}
