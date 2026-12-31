import { Form, Head, Link, usePoll } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import {
    ArrowRightLeft,
    ArrowUpRight,
    Flag,
    Lock,
    Mail,
    MessageSquare,
    MessageSquareText,
    UserCheck,
} from '@/components/icons';
import DetailList, { DetailItem } from '@/components/detail-list';
import InputError from '@/components/input-error';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import PartnerCard, {
    PartnerTickets,
    type SupportPartner,
} from '@/components/support/partner-card';
import ReplyForm from '@/components/support/reply-form';
import { PersonAvatar, useAgo } from '@/components/support/support-ui';
import type { SavedReply } from '@/components/support/saved-reply-composer';
import TicketConversation from '@/components/support/ticket-conversation';
import TicketWorkspace from '@/components/support/ticket-workspace';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import SupportTicketController from '@/actions/App/Http/Controllers/Admin/SupportTicketController';
import { index } from '@/routes/admin/support';
import { index as savedRepliesIndex } from '@/routes/admin/support/saved-replies';
import type { StatusTone } from '@/lib/status';
import type {
    SupportHistoryEntry,
    SupportLimits,
    SupportMessage,
    SupportOption,
    SupportTicketSummary,
} from '@/types/support';

type Ticket = SupportTicketSummary & {
    priority: string;
    priority_label: string;
    priority_tone: StatusTone;
    department: { id: string; name: string } | null;
    assignee_id: string | null;
    partner: { id: string; name: string; kind?: 'partner' | 'vendor' };
    opened_by: { name: string; email: string };
    first_response_at: string | null;
    transitions: SupportOption[];
    feedback: { cycle: number; rating: number; comment: string | null }[];
};

type Props = {
    ticket: Ticket;
    partner: SupportPartner;
    me: string;
    messages: SupportMessage[];
    history: SupportHistoryEntry[];
    older_messages: number;
    options: {
        priorities: SupportOption[];
        departments: SupportOption[];
        agents: SupportOption[];
    };
    can: { reply: boolean; edit: boolean; assign: boolean; transfer: boolean };
    limits: SupportLimits;
    deliveries: Delivery[];
    /** The team's saved replies and this agent's own, for "/" in the reply box. */
    saved_replies?: SavedReply[];
    me_name?: string;
};

type Delivery = {
    id: string;
    channel: 'mail' | 'sms';
    channel_label: string;
    kind: string;
    recipient_name: string | null;
    recipient: string | null;
    agent: string | null;
    status: string;
    status_label: string;
    tone: StatusTone;
    attempts: number;
    error: string | null;
    at: string;
};

/**
 * One ticket for Banij staff: the conversation (internal notes included) and
 * the reply box on the left; beside it the partner who raised it, with a way
 * straight into their account, and the controls to move, hand on and
 * prioritise the ticket.
 */
export default function AdminSupportShow({
    ticket,
    partner,
    me,
    messages,
    history,
    older_messages,
    options,
    can,
    limits,
    deliveries,
    saved_replies = [],
    me_name = '',
}: Props) {
    const { t, locale } = useTranslation();
    // A vendor's ticket is answered to the vendor (D137).
    const vendorTicket = ticket.partner.kind === 'vendor';
    // A reply from the other side appears without reloading: the
    // conversation is asked for again while the ticket is open, and only it.
    usePoll(15_000, {
        only: ['ticket', 'messages', 'older_messages', 'history'],
    });
    const ago = useAgo();
    const [internal, setInternal] = useState(false);
    const [nextStatus, setNextStatus] = useState('');

    const when = (iso: string | null) =>
        iso
            ? new Date(iso).toLocaleString(locale, {
                  dateStyle: 'medium',
                  timeStyle: 'short',
              })
            : '—';

    // "Take it": a supervisor takes any ticket, an agent one still unclaimed.
    const canTake =
        can.transfer &&
        can.reply &&
        ticket.assignee_id !== me &&
        (can.assign || ticket.assignee_id === null);

    return (
        <>
            <Head title={`${ticket.reference} · ${ticket.subject}`} />

            <TicketWorkspace
                ticketKey={ticket.id}
                messageCount={messages.length}
                detailsTitle={t('support.details')}
                detailsDescription={partner.name}
                header={(detailsButton) => (
                    <PageHeader
                        title={ticket.subject}
                        back={{ href: index(), label: t('support.back_queue') }}
                        meta={
                            <>
                                <span className="text-muted-foreground font-mono text-xs">
                                    {ticket.reference}
                                </span>
                                <StatusPill
                                    tone={ticket.status_tone}
                                    label={ticket.status_label}
                                />
                                <StatusPill
                                    tone={ticket.priority_tone}
                                    label={ticket.priority_label}
                                />
                                <span
                                    className="text-muted-foreground text-xs"
                                    title={when(ticket.created_at)}
                                >
                                    {t('support.opened_ago', {
                                        when: ago(ticket.created_at),
                                    })}
                                </span>
                            </>
                        }
                        actions={
                            (canTake || detailsButton) && (
                                <>
                                    {detailsButton}
                                    {canTake && (
                                        <Form
                                            {...SupportTicketController.assign.form(
                                                ticket.id,
                                            )}
                                            options={{ preserveScroll: true }}
                                        >
                                            {({ processing }) => (
                                                <>
                                                    <input
                                                        type="hidden"
                                                        name="assigned_to"
                                                        value={me}
                                                    />
                                                    <Button
                                                        type="submit"
                                                        variant="outline"
                                                        disabled={processing}
                                                    >
                                                        {processing ? (
                                                            <Spinner />
                                                        ) : (
                                                            <UserCheck />
                                                        )}
                                                        {t(
                                                            'support.assignment.take',
                                                        )}
                                                    </Button>
                                                </>
                                            )}
                                        </Form>
                                    )}
                                </>
                            )
                        }
                    />
                )}
                notices={
                    ticket.resolution_summary && ticket.resolved_at ? (
                        <Notice tone="success" title={t('support.resolution')}>
                            <p className="whitespace-pre-wrap">
                                {ticket.resolution_summary}
                            </p>
                        </Notice>
                    ) : undefined
                }
                conversation={
                    <TicketConversation
                        messages={messages}
                        history={history}
                        olderMessages={older_messages}
                        viewer="staff"
                        editForm={(message) =>
                            SupportTicketController.editMessage.form([
                                ticket.id,
                                message,
                            ])
                        }
                    />
                }
                composer={
                    can.reply ? (
                        <ReplyForm
                            form={SupportTicketController.reply.form(ticket.id)}
                            limits={limits}
                            internal={internal}
                            placeholder={
                                internal
                                    ? t('support.note_placeholder')
                                    : vendorTicket
                                      ? t('support.agent_placeholder_vendor')
                                      : t('support.agent_placeholder')
                            }
                            submitLabel={
                                internal
                                    ? t('support.add_note')
                                    : t('support.send')
                            }
                            savedReplies={saved_replies}
                            manageSavedRepliesUrl={savedRepliesIndex().url}
                            fill={{
                                partner: partner.name,
                                owner: partner.owner?.name,
                                ticket: ticket.reference,
                                subject: ticket.subject,
                                agent: me_name,
                            }}
                            header={
                                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-0.5">
                                    <div
                                        role="tablist"
                                        aria-label={t('support.reply')}
                                        className="bg-muted inline-flex rounded-lg p-0.5"
                                    >
                                        <ComposerTab
                                            active={!internal}
                                            onSelect={() => setInternal(false)}
                                            icon={<MessageSquare />}
                                            label={
                                                vendorTicket
                                                    ? t(
                                                          'support.reply_to_vendor',
                                                      )
                                                    : t(
                                                          'support.reply_to_partner',
                                                      )
                                            }
                                        />
                                        <ComposerTab
                                            active={internal}
                                            onSelect={() => {
                                                setInternal(true);
                                                setNextStatus('');
                                            }}
                                            icon={<Lock />}
                                            label={t('support.internal_note')}
                                        />
                                    </div>
                                    <p
                                        className={cn(
                                            'min-w-0 flex-1 truncate text-xs max-sm:hidden',
                                            internal
                                                ? 'text-warning'
                                                : 'text-muted-foreground',
                                        )}
                                        title={
                                            internal
                                                ? t('support.internal_help')
                                                : vendorTicket
                                                  ? t(
                                                        'support.public_help_vendor',
                                                    )
                                                  : t('support.public_help')
                                        }
                                    >
                                        {internal
                                            ? t('support.internal_help')
                                            : vendorTicket
                                              ? t('support.public_help_vendor')
                                              : t('support.public_help')}
                                    </p>
                                </div>
                            }
                            extra={
                                <>
                                    <input
                                        type="hidden"
                                        name="internal"
                                        value={internal ? '1' : '0'}
                                    />
                                    {!internal && can.edit && (
                                        <label className="flex items-center gap-1.5 text-sm">
                                            <span className="text-muted-foreground max-sm:sr-only">
                                                {t('support.then')}
                                            </span>
                                            <NativeSelect
                                                size="sm"
                                                name="then"
                                                value={nextStatus}
                                                onChange={(event) =>
                                                    setNextStatus(
                                                        event.target.value,
                                                    )
                                                }
                                                aria-label={t('support.then')}
                                                className="w-44 max-sm:w-36"
                                                data-test="support-then"
                                            >
                                                <option value="">
                                                    {t('support.then_keep')}
                                                </option>
                                                <option value="in_progress">
                                                    {t(
                                                        'support.then_in_progress',
                                                    )}
                                                </option>
                                                <option value="awaiting_reply">
                                                    {t('support.then_awaiting')}
                                                </option>
                                                <option value="resolved">
                                                    {t('support.then_resolved')}
                                                </option>
                                            </NativeSelect>
                                        </label>
                                    )}
                                </>
                            }
                        />
                    ) : (
                        <p className="text-muted-foreground px-1 py-1.5 text-sm">
                            {t('support.staff_cannot_reply')}
                        </p>
                    )
                }
                details={
                    <>
                        <PartnerCard partner={partner} />

                        {(can.edit || can.transfer) && (
                            <SectionCard title={t('support.manage')}>
                                <div className="grid gap-5">
                                    {can.edit &&
                                        ticket.transitions.length > 0 && (
                                            <StatusForm ticket={ticket} />
                                        )}
                                    {can.edit && (
                                        <PriorityForm
                                            ticket={ticket}
                                            priorities={options.priorities}
                                        />
                                    )}
                                    {can.transfer && (
                                        <AssignmentForm
                                            ticket={ticket}
                                            options={options}
                                            supervisor={can.assign}
                                        />
                                    )}
                                </div>
                            </SectionCard>
                        )}

                        <SectionCard title={t('support.details')}>
                            <DetailList columns={1}>
                                <DetailItem label={t('support.columns.agent')}>
                                    {ticket.assignee ? (
                                        <span className="inline-flex items-center gap-2">
                                            <PersonAvatar
                                                name={ticket.assignee}
                                                staff
                                                size="sm"
                                            />
                                            {ticket.assignee}
                                        </span>
                                    ) : (
                                        <span className="text-muted-foreground">
                                            {t('support.unassigned')}
                                        </span>
                                    )}
                                </DetailItem>
                                <DetailItem
                                    label={t('support.fields.department')}
                                >
                                    {ticket.department?.name ??
                                        t('support.no_department')}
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
                                        {partner.related_url ? (
                                            <Link
                                                href={partner.related_url}
                                                className="text-brand inline-flex items-center gap-1 font-medium underline-offset-4 hover:underline"
                                            >
                                                {ticket.related.label}
                                                <ArrowUpRight
                                                    className="size-3.5"
                                                    aria-hidden
                                                />
                                            </Link>
                                        ) : (
                                            ticket.related.label
                                        )}
                                    </DetailItem>
                                )}
                                <DetailItem label={t('support.opened_by')}>
                                    {ticket.opened_by.name}
                                    <div className="text-muted-foreground text-xs">
                                        {ticket.opened_by.email}
                                    </div>
                                </DetailItem>
                                <DetailItem
                                    label={t('support.columns.created')}
                                >
                                    {when(ticket.created_at)}
                                </DetailItem>
                                <DetailItem label={t('support.first_response')}>
                                    {ticket.first_response_at
                                        ? when(ticket.first_response_at)
                                        : t('support.no_response_yet')}
                                </DetailItem>
                            </DetailList>
                        </SectionCard>

                        <PartnerTickets partner={partner} />

                        {ticket.feedback.length > 0 && (
                            <SectionCard title={t('support.partner_rating')}>
                                <ul className="grid gap-2 text-sm">
                                    {ticket.feedback.map((row) => (
                                        <li key={row.cycle}>
                                            <span className="font-medium">
                                                {t('support.stars', {
                                                    count: row.rating,
                                                })}
                                            </span>
                                            {row.comment && (
                                                <p className="text-muted-foreground whitespace-pre-wrap">
                                                    {row.comment}
                                                </p>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </SectionCard>
                        )}

                        <Deliveries deliveries={deliveries} when={when} />
                    </>
                }
            />
        </>
    );
}

function ComposerTab({
    active,
    onSelect,
    icon,
    label,
}: {
    active: boolean;
    onSelect: () => void;
    icon: ReactNode;
    label: string;
}) {
    return (
        <button
            type="button"
            role="tab"
            aria-selected={active}
            onClick={onSelect}
            className={cn(
                'inline-flex items-center gap-1.5 rounded-md px-2.5 py-1 text-xs font-medium transition-colors [&_svg]:size-3.5',
                active
                    ? 'bg-background text-foreground shadow-sm'
                    : 'text-muted-foreground hover:text-foreground',
            )}
        >
            {icon}
            {label}
        </button>
    );
}

/** A small heading inside the "Manage ticket" card. */
function Part({ icon, title }: { icon: ReactNode; title: string }) {
    return (
        <h3 className="text-muted-foreground flex items-center gap-1.5 text-xs font-medium tracking-wide uppercase [&_svg]:size-3.5">
            {icon}
            {title}
        </h3>
    );
}

function StatusForm({ ticket }: { ticket: Ticket }) {
    const { t } = useTranslation();
    const [status, setStatus] = useState(ticket.transitions[0]?.value ?? '');

    return (
        <Form
            {...SupportTicketController.status.form(ticket.id)}
            options={{ preserveScroll: true }}
            className="grid gap-2"
        >
            {({ errors, processing }) => (
                <>
                    <Part
                        icon={<MessageSquareText />}
                        title={t('support.change_status')}
                    />
                    <div className="flex gap-2">
                        <NativeSelect
                            name="status"
                            aria-label={t('support.columns.status')}
                            value={status}
                            onChange={(event) => setStatus(event.target.value)}
                            className="flex-1"
                        >
                            {ticket.transitions.map((item) => (
                                <option key={item.value} value={item.value}>
                                    {item.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={processing || status === ''}
                        >
                            {processing && <Spinner />}
                            {t('support.save')}
                        </Button>
                    </div>
                    <InputError message={errors.status} />
                    {status === 'resolved' && (
                        <div className="grid gap-1">
                            <Label htmlFor="resolution-summary">
                                {t('support.resolution')}
                            </Label>
                            <Textarea
                                id="resolution-summary"
                                name="resolution_summary"
                                rows={3}
                                maxLength={5000}
                                required
                                placeholder={t('placeholder.resolution')}
                            />
                            <InputError message={errors.resolution_summary} />
                        </div>
                    )}
                    <Textarea
                        name="reason"
                        rows={1}
                        maxLength={1000}
                        placeholder={t('support.reason_optional')}
                    />
                </>
            )}
        </Form>
    );
}

function PriorityForm({
    ticket,
    priorities,
}: {
    ticket: Ticket;
    priorities: SupportOption[];
}) {
    const { t } = useTranslation();

    return (
        <Form
            {...SupportTicketController.priority.form(ticket.id)}
            options={{ preserveScroll: true }}
            className="grid gap-2 border-t pt-5"
        >
            {({ errors, processing }) => (
                <>
                    <Part
                        icon={<Flag />}
                        title={t('support.fields.priority')}
                    />
                    <div className="flex gap-2">
                        <NativeSelect
                            name="priority"
                            aria-label={t('support.fields.priority')}
                            defaultValue={ticket.priority}
                            className="flex-1"
                        >
                            {priorities.map((item) => (
                                <option key={item.value} value={item.value}>
                                    {item.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={processing}
                        >
                            {processing && <Spinner />}
                            {t('support.save')}
                        </Button>
                    </div>
                    <InputError message={errors.priority} />
                </>
            )}
        </Form>
    );
}

/**
 * Who has the ticket. A supervisor routes it anywhere or back to the queue; an
 * agent hands their own on to a colleague or another department, where the
 * least busy agent picks it up when no one is named.
 */
function AssignmentForm({
    ticket,
    options,
    supervisor,
}: {
    ticket: Ticket;
    options: Props['options'];
    supervisor: boolean;
}) {
    const { t } = useTranslation();
    const agents = supervisor
        ? options.agents
        : options.agents.filter((agent) => agent.answers !== false);

    const agentLabel = (agent: SupportOption) =>
        [
            agent.label,
            t('support.assignment.open_count', {
                count: String(agent.load ?? 0),
            }),
            agent.away ? t('support.assignment.away') : null,
        ]
            .filter(Boolean)
            .join(' · ');

    return (
        <Form
            {...SupportTicketController.assign.form(ticket.id)}
            options={{ preserveScroll: true }}
            className="grid gap-2 border-t pt-5"
        >
            {({ errors, processing }) => (
                <>
                    <Part
                        icon={<ArrowRightLeft />}
                        title={
                            supervisor
                                ? t('support.assignment.title')
                                : t('support.assignment.transfer_title')
                        }
                    />
                    <div className="grid gap-1">
                        <Label htmlFor="route-department" className="text-xs">
                            {t('support.fields.department')}
                        </Label>
                        <NativeSelect
                            id="route-department"
                            name="department"
                            defaultValue={ticket.department?.id ?? ''}
                        >
                            <option value="">
                                {t('support.no_department')}
                            </option>
                            {options.departments.map((item) => (
                                <option key={item.value} value={item.value}>
                                    {item.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <InputError message={errors.department} />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="route-agent" className="text-xs">
                            {t('support.columns.agent')}
                        </Label>
                        <NativeSelect
                            id="route-agent"
                            name="assigned_to"
                            defaultValue={ticket.assignee_id ?? ''}
                        >
                            <option value="">
                                {supervisor
                                    ? t('support.unassigned')
                                    : t('support.assignment.least_busy')}
                            </option>
                            {agents.map((item) => (
                                <option key={item.value} value={item.value}>
                                    {agentLabel(item)}
                                </option>
                            ))}
                        </NativeSelect>
                        <InputError message={errors.assigned_to} />
                    </div>
                    <Textarea
                        name="reason"
                        rows={1}
                        maxLength={1000}
                        placeholder={t('support.reason_optional')}
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={processing}
                        className="w-full sm:w-fit"
                    >
                        {processing ? <Spinner /> : <ArrowRightLeft />}
                        {supervisor
                            ? t('support.save_routing')
                            : t('support.assignment.transfer')}
                    </Button>
                </>
            )}
        </Form>
    );
}

/** Every email and text this ticket sent the partner side, folded away until wanted. */
function Deliveries({
    deliveries,
    when,
}: {
    deliveries: Delivery[];
    when: (iso: string | null) => string;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard contentClassName="p-0">
            <details className="group">
                <summary className="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-4 sm:px-5">
                    <span className="grid gap-0.5">
                        <span className="font-semibold">
                            {t('support.deliveries.title')}
                        </span>
                        <span className="text-muted-foreground text-xs">
                            {t('support.deliveries.help')}
                        </span>
                    </span>
                    <span className="text-muted-foreground inline-flex items-center gap-2 text-xs">
                        {deliveries.length}
                        <ArrowUpRight
                            className="size-4 rotate-90 transition-transform group-open:-rotate-90"
                            aria-hidden
                        />
                    </span>
                </summary>
                {deliveries.length === 0 ? (
                    <p className="text-muted-foreground border-t px-4 py-4 text-sm sm:px-5">
                        {t('support.deliveries.empty')}
                    </p>
                ) : (
                    <PagedList items={deliveries} pageKey="deliveries_page">
                        {(rows) => (
                            <ul className="divide-y border-t">
                                {rows.map((delivery) => (
                                    <li
                                        key={delivery.id}
                                        className="flex items-start gap-3 px-4 py-3 sm:px-5"
                                    >
                                        <span
                                            className="text-muted-foreground mt-0.5"
                                            title={delivery.channel_label}
                                        >
                                            {delivery.channel === 'mail' ? (
                                                <Mail
                                                    className="size-4"
                                                    aria-label={
                                                        delivery.channel_label
                                                    }
                                                />
                                            ) : (
                                                <MessageSquareText
                                                    className="size-4"
                                                    aria-label={
                                                        delivery.channel_label
                                                    }
                                                />
                                            )}
                                        </span>
                                        <div className="grid min-w-0 flex-1 gap-0.5">
                                            <p className="text-sm font-medium">
                                                {delivery.kind}
                                                <span className="text-muted-foreground font-normal">
                                                    {' · '}
                                                    {delivery.recipient_name ??
                                                        '—'}
                                                </span>
                                            </p>
                                            <p className="text-muted-foreground truncate text-xs">
                                                {[
                                                    delivery.recipient,
                                                    when(delivery.at),
                                                    delivery.agent,
                                                    delivery.attempts > 1
                                                        ? t(
                                                              'support.deliveries.attempts_n',
                                                              {
                                                                  count: delivery.attempts,
                                                              },
                                                          )
                                                        : null,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </p>
                                            {delivery.error && (
                                                <p className="text-destructive text-xs">
                                                    {delivery.error}
                                                </p>
                                            )}
                                        </div>
                                        <StatusPill
                                            tone={delivery.tone}
                                            label={delivery.status_label}
                                        />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </PagedList>
                )}
            </details>
        </SectionCard>
    );
}

AdminSupportShow.layout = {
    breadcrumbs: [{ title: 'nav.support_tickets', href: index() }],
};
