import { Form, Head, usePoll } from '@inertiajs/react';
import { CheckCircle2, RotateCcw, Star } from 'lucide-react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DetailList, { DetailItem } from '@/components/detail-list';
import InputError from '@/components/input-error';
import ReasonDialog from '@/components/forms/reason-dialog';
import Textarea from '@/components/forms/textarea';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import ReplyForm from '@/components/support/reply-form';
import { PersonAvatar } from '@/components/support/support-ui';
import TicketConversation from '@/components/support/ticket-conversation';
import TicketWorkspace from '@/components/support/ticket-workspace';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import SupportTicketController from '@/actions/App/Http/Controllers/Erp/SupportTicketController';
import { index } from '@/routes/support';
import type {
    SupportHistoryEntry,
    SupportLimits,
    SupportMessage,
    SupportTicketSummary,
} from '@/types/support';

type Props = {
    ticket: SupportTicketSummary & {
        feedback: { rating: number; comment: string | null } | null;
        can: { reply: boolean; close: boolean; reopen: boolean; rate: boolean };
    };
    messages: SupportMessage[];
    history: SupportHistoryEntry[];
    older_messages: number;
    limits: SupportLimits;
};

/**
 * One of the partner's tickets, as a conversation with Banij support
 * ({@see TicketWorkspace}): it opens at the newest message with the reply box
 * under it, and the details — who is helping, what it is about — beside it, or
 * behind a button on a phone. A closed ticket offers, where the reply box was,
 * to reopen it and to rate how it went.
 */
export default function SupportShow({
    ticket,
    messages,
    history,
    older_messages,
    limits,
}: Props) {
    const { t, locale } = useTranslation();
    // A reply from the other side appears without reloading: the
    // conversation is asked for again while the ticket is open, and only it.
    usePoll(15_000, {
        only: ['ticket', 'messages', 'older_messages', 'history'],
    });
    const [closing, setClosing] = useState(false);

    return (
        <>
            <Head title={`${ticket.reference} · ${ticket.subject}`} />

            <TicketWorkspace
                ticketKey={ticket.id}
                messageCount={messages.length}
                detailsTitle={t('support.details')}
                header={(detailsButton) => (
                    <PageHeader
                        title={ticket.subject}
                        back={{ href: index(), label: t('support.back') }}
                        meta={
                            <>
                                <span className="text-muted-foreground font-mono text-xs">
                                    {ticket.reference}
                                </span>
                                <StatusPill
                                    tone={ticket.status_tone}
                                    label={ticket.status_label}
                                />
                            </>
                        }
                        actions={
                            (ticket.can.close || detailsButton) && (
                                <>
                                    {detailsButton}
                                    {ticket.can.close && (
                                        <Button
                                            variant="outline"
                                            onClick={() => setClosing(true)}
                                        >
                                            {t('support.close')}
                                        </Button>
                                    )}
                                </>
                            )
                        }
                    />
                )}
                notices={
                    (ticket.resolution_summary && ticket.resolved_at) ||
                    ticket.status === 'awaiting_reply' ? (
                        <>
                            {ticket.resolution_summary &&
                                ticket.resolved_at && (
                                    <Notice
                                        tone="success"
                                        title={t('support.resolution')}
                                    >
                                        <p className="whitespace-pre-wrap">
                                            {ticket.resolution_summary}
                                        </p>
                                    </Notice>
                                )}
                            {ticket.status === 'awaiting_reply' && (
                                <Notice tone="warning">
                                    {t('support.awaiting_reply_notice')}
                                </Notice>
                            )}
                        </>
                    ) : undefined
                }
                conversation={
                    <TicketConversation
                        messages={messages}
                        history={history}
                        olderMessages={older_messages}
                        viewer="partner"
                    />
                }
                composer={
                    ticket.can.reply ? (
                        <ReplyForm
                            form={SupportTicketController.reply.form(ticket.id)}
                            limits={limits}
                            placeholder={t('support.reply_placeholder')}
                            submitLabel={t('support.send')}
                        />
                    ) : (
                        <ClosedTicket ticket={ticket} />
                    )
                }
                details={
                    <>
                        <SectionCard title={t('support.your_agent')}>
                            {ticket.assignee ? (
                                <div className="flex items-center gap-3">
                                    <PersonAvatar
                                        name={ticket.assignee}
                                        staff
                                        size="lg"
                                    />
                                    <div className="grid min-w-0">
                                        <span className="truncate font-semibold">
                                            {ticket.assignee}
                                        </span>
                                        <span className="text-muted-foreground text-xs">
                                            {t('support.from_banij')}
                                        </span>
                                    </div>
                                </div>
                            ) : (
                                <p className="text-muted-foreground text-sm">
                                    {t('support.agent_soon')}
                                </p>
                            )}
                        </SectionCard>

                        <SectionCard title={t('support.details')}>
                            <DetailList columns={1}>
                                <DetailItem label={t('support.columns.status')}>
                                    <StatusPill
                                        tone={ticket.status_tone}
                                        label={ticket.status_label}
                                    />
                                </DetailItem>
                                <DetailItem
                                    label={t('support.fields.category')}
                                >
                                    {ticket.category}
                                </DetailItem>
                                {ticket.website && (
                                    <DetailItem
                                        label={t('support.fields.website')}
                                    >
                                        {ticket.website}
                                    </DetailItem>
                                )}
                                {ticket.related && (
                                    <DetailItem
                                        label={t(
                                            `support.related.${ticket.related.kind}`,
                                        )}
                                    >
                                        {ticket.related.label}
                                    </DetailItem>
                                )}
                                <DetailItem
                                    label={t('support.columns.created')}
                                >
                                    {new Date(ticket.created_at).toLocaleString(
                                        locale,
                                        {
                                            dateStyle: 'medium',
                                            timeStyle: 'short',
                                        },
                                    )}
                                </DetailItem>
                            </DetailList>
                        </SectionCard>

                        {ticket.feedback && (
                            <SectionCard title={t('support.your_rating')}>
                                <Stars value={ticket.feedback.rating} />
                                {ticket.feedback.comment && (
                                    <p className="text-muted-foreground mt-2 text-sm whitespace-pre-wrap">
                                        {ticket.feedback.comment}
                                    </p>
                                )}
                            </SectionCard>
                        )}
                    </>
                }
            />

            <ReasonDialog
                context="support_close"
                open={closing}
                onClose={() => setClosing(false)}
                title={t('support.close_title')}
                description={t('support.close_description')}
                form={SupportTicketController.close.form(ticket.id)}
                confirmLabel={t('support.close')}
                destructive
            />
        </>
    );
}

/**
 * Where the reply box was, on a ticket that is over: what happens now, a way to
 * reopen it while that is still possible, and the rating while it is owed.
 */
function ClosedTicket({ ticket }: { ticket: Props['ticket'] }) {
    const { t } = useTranslation();

    return (
        <div className="grid gap-3" data-test="ticket-closed">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <p className="text-muted-foreground flex min-w-0 flex-1 items-start gap-2 text-sm">
                    <CheckCircle2
                        className="text-success mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>
                        {ticket.can.reopen
                            ? t('support.closed_can_reopen')
                            : t('support.closed_new_ticket', {
                                  reference: ticket.reference,
                              })}
                    </span>
                </p>
                {ticket.can.reopen && (
                    <Form
                        {...SupportTicketController.reopen.form(ticket.id)}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <ConfirmButton
                                type="submit"
                                variant="outline"
                                size="sm"
                                disabled={processing}
                                confirm={{
                                    title: t('support.reopen_title'),
                                    description: t(
                                        'support.reopen_description',
                                    ),
                                    confirmLabel: t('support.reopen'),
                                    destructive: false,
                                }}
                            >
                                <RotateCcw aria-hidden="true" />
                                {t('support.reopen')}
                            </ConfirmButton>
                        )}
                    </Form>
                )}
            </div>
            {ticket.can.rate && <RateResolution ticketId={ticket.id} />}
        </div>
    );
}

function RateResolution({ ticketId }: { ticketId: string }) {
    const { t } = useTranslation();
    const [rating, setRating] = useState(0);

    return (
        <Form
            {...SupportTicketController.rate.form(ticketId)}
            options={{ preserveScroll: true }}
            className="bg-background grid gap-3 rounded-xl border p-3"
            data-test="ticket-rate"
        >
            {({ errors, processing }) => (
                <>
                    <fieldset className="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <legend className="float-left me-1 text-sm font-medium">
                            {t('support.rate_title')}
                        </legend>
                        {/* A thumb-sized target round each star on a phone. */}
                        <div className="flex gap-1 max-sm:-m-2 max-sm:gap-0">
                            {[1, 2, 3, 4, 5].map((value) => (
                                <label
                                    key={value}
                                    className="cursor-pointer max-sm:p-2"
                                    title={t('support.stars', {
                                        count: value,
                                    })}
                                >
                                    <input
                                        type="radio"
                                        name="rating"
                                        value={value}
                                        className="sr-only"
                                        checked={rating === value}
                                        onChange={() => setRating(value)}
                                        required
                                    />
                                    <Star
                                        className={
                                            value <= rating
                                                ? 'fill-brand text-brand size-6'
                                                : 'text-muted-foreground size-6'
                                        }
                                        aria-hidden
                                    />
                                    <span className="sr-only">
                                        {t('support.stars', {
                                            count: value,
                                        })}
                                    </span>
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <InputError message={errors.rating} />
                    {rating > 0 && (
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
                            <Textarea
                                name="comment"
                                rows={1}
                                maxLength={1000}
                                placeholder={t('support.rate_comment')}
                                className="min-h-9 flex-1 resize-none"
                            />
                            <Button
                                type="submit"
                                size="sm"
                                disabled={processing}
                                className="sm:w-fit"
                            >
                                {processing && <Spinner />}
                                {t('support.rate_submit')}
                            </Button>
                        </div>
                    )}
                </>
            )}
        </Form>
    );
}

function Stars({ value }: { value: number }) {
    const { t } = useTranslation();

    return (
        <div
            className="flex gap-1"
            role="img"
            aria-label={t('support.stars', { count: value })}
        >
            {[1, 2, 3, 4, 5].map((star) => (
                <Star
                    key={star}
                    className={
                        star <= value
                            ? 'fill-brand text-brand size-5'
                            : 'text-muted-foreground size-5'
                    }
                    aria-hidden
                />
            ))}
        </div>
    );
}

SupportShow.layout = {
    breadcrumbs: [{ title: 'nav.support', href: index() }],
};
