import { Form, Head } from '@inertiajs/react';
import { Mail, MessageSquareText } from 'lucide-react';
import { useState } from 'react';
import DetailList, { DetailItem } from '@/components/detail-list';
import InputError from '@/components/input-error';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import ReplyForm from '@/components/support/reply-form';
import TicketConversation from '@/components/support/ticket-conversation';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import SupportTicketController from '@/actions/App/Http/Controllers/Admin/SupportTicketController';
import { index } from '@/routes/admin/support';
import type { StatusTone } from '@/lib/status';
import type {
    SupportHistoryEntry,
    SupportLimits,
    SupportMessage,
    SupportOption,
    SupportTicketSummary,
} from '@/types/support';

type Props = {
    ticket: SupportTicketSummary & {
        priority: string;
        priority_label: string;
        priority_tone: StatusTone;
        department: { id: string; name: string } | null;
        assignee_id: string | null;
        partner: { id: string; name: string };
        opened_by: { name: string; email: string };
        first_response_at: string | null;
        transitions: SupportOption[];
        feedback: { cycle: number; rating: number; comment: string | null }[];
    };
    messages: SupportMessage[];
    history: SupportHistoryEntry[];
    older_messages: number;
    options: {
        priorities: SupportOption[];
        departments: SupportOption[];
        agents: SupportOption[];
    };
    can: { reply: boolean; edit: boolean; assign: boolean };
    limits: SupportLimits;
    deliveries: Delivery[];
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
 * One ticket for Banij staff: the whole conversation including internal
 * notes, and beside it the controls to answer, move, route and prioritise it.
 */
export default function AdminSupportShow({
    ticket,
    messages,
    history,
    older_messages,
    options,
    can,
    limits,
    deliveries,
}: Props) {
    const { t, locale } = useTranslation();
    const [internal, setInternal] = useState(false);
    const [nextStatus, setNextStatus] = useState('');

    const when = (iso: string | null) =>
        iso
            ? new Date(iso).toLocaleString(locale, {
                  dateStyle: 'medium',
                  timeStyle: 'short',
              })
            : '—';

    return (
        <>
            <Head title={`${ticket.reference} · ${ticket.subject}`} />

            <PageContainer>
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
                        </>
                    }
                />

                <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="grid content-start gap-6">
                        {ticket.resolution_summary && ticket.resolved_at && (
                            <Notice
                                tone="success"
                                title={t('support.resolution')}
                            >
                                <p className="whitespace-pre-wrap">
                                    {ticket.resolution_summary}
                                </p>
                            </Notice>
                        )}

                        <SectionCard title={t('support.conversation')}>
                            <TicketConversation
                                messages={messages}
                                history={history}
                                olderMessages={older_messages}
                                viewer="staff"
                            />
                        </SectionCard>

                        {can.reply && (
                            <SectionCard
                                title={
                                    internal
                                        ? t('support.internal_note')
                                        : t('support.reply')
                                }
                                description={
                                    internal
                                        ? t('support.internal_help')
                                        : t('support.public_help')
                                }
                            >
                                <ReplyForm
                                    form={SupportTicketController.reply.form(
                                        ticket.id,
                                    )}
                                    limits={limits}
                                    placeholder={
                                        internal
                                            ? t('support.note_placeholder')
                                            : t('support.agent_placeholder')
                                    }
                                    submitLabel={
                                        internal
                                            ? t('support.add_note')
                                            : t('support.send')
                                    }
                                    extra={
                                        <div className="flex flex-wrap items-center gap-4">
                                            <label className="flex items-center gap-2 text-sm">
                                                <input
                                                    type="hidden"
                                                    name="internal"
                                                    value={internal ? '1' : '0'}
                                                />
                                                <input
                                                    type="checkbox"
                                                    checked={internal}
                                                    onChange={(event) => {
                                                        setInternal(
                                                            event.target
                                                                .checked,
                                                        );
                                                        setNextStatus('');
                                                    }}
                                                    className="accent-brand"
                                                />
                                                {t('support.internal_toggle')}
                                            </label>
                                            {!internal && can.edit && (
                                                <label className="flex items-center gap-2 text-sm">
                                                    {t('support.then')}
                                                    <NativeSelect
                                                        size="sm"
                                                        name="then"
                                                        value={nextStatus}
                                                        onChange={(event) =>
                                                            setNextStatus(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        className="w-48"
                                                    >
                                                        <option value="">
                                                            {t(
                                                                'support.then_keep',
                                                            )}
                                                        </option>
                                                        <option value="in_progress">
                                                            {t(
                                                                'support.then_in_progress',
                                                            )}
                                                        </option>
                                                        <option value="awaiting_reply">
                                                            {t(
                                                                'support.then_awaiting',
                                                            )}
                                                        </option>
                                                        <option value="resolved">
                                                            {t(
                                                                'support.then_resolved',
                                                            )}
                                                        </option>
                                                    </NativeSelect>
                                                </label>
                                            )}
                                        </div>
                                    }
                                />
                            </SectionCard>
                        )}

                        <SectionCard
                            title={t('support.deliveries.title')}
                            description={t('support.deliveries.help')}
                            contentClassName="p-0"
                        >
                            {deliveries.length === 0 ? (
                                <p className="text-muted-foreground px-5 py-4 text-sm">
                                    {t('support.deliveries.empty')}
                                </p>
                            ) : (
                                <ul className="divide-y">
                                    {deliveries.map((delivery) => (
                                        <li
                                            key={delivery.id}
                                            className="flex items-start gap-3 px-5 py-3"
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
                        </SectionCard>
                    </div>

                    <aside className="grid content-start gap-6">
                        <SectionCard title={t('support.details')}>
                            <DetailList columns={1}>
                                <DetailItem label={t('support.partner')}>
                                    {ticket.partner.name}
                                </DetailItem>
                                <DetailItem label={t('support.opened_by')}>
                                    {ticket.opened_by.name}
                                    <div className="text-muted-foreground text-xs">
                                        {ticket.opened_by.email}
                                    </div>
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
                                    {when(ticket.created_at)}
                                </DetailItem>
                                <DetailItem label={t('support.first_response')}>
                                    {ticket.first_response_at
                                        ? when(ticket.first_response_at)
                                        : t('support.no_response_yet')}
                                </DetailItem>
                            </DetailList>
                        </SectionCard>

                        {can.edit && ticket.transitions.length > 0 && (
                            <StatusPanel ticket={ticket} />
                        )}

                        {can.assign && (
                            <SectionCard title={t('support.routing')}>
                                <Form
                                    {...SupportTicketController.assign.form(
                                        ticket.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                    className="grid gap-3"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <div className="grid gap-1">
                                                <Label htmlFor="route-department">
                                                    {t(
                                                        'support.fields.department',
                                                    )}
                                                </Label>
                                                <NativeSelect
                                                    id="route-department"
                                                    name="department"
                                                    defaultValue={
                                                        ticket.department?.id ??
                                                        ''
                                                    }
                                                >
                                                    <option value="">
                                                        {t(
                                                            'support.no_department',
                                                        )}
                                                    </option>
                                                    {options.departments.map(
                                                        (item) => (
                                                            <option
                                                                key={item.value}
                                                                value={
                                                                    item.value
                                                                }
                                                            >
                                                                {item.label}
                                                            </option>
                                                        ),
                                                    )}
                                                </NativeSelect>
                                                <InputError
                                                    message={errors.department}
                                                />
                                            </div>
                                            <div className="grid gap-1">
                                                <Label htmlFor="route-agent">
                                                    {t('support.columns.agent')}
                                                </Label>
                                                <NativeSelect
                                                    id="route-agent"
                                                    name="assigned_to"
                                                    defaultValue={
                                                        ticket.assignee_id ?? ''
                                                    }
                                                >
                                                    <option value="">
                                                        {t(
                                                            'support.unassigned',
                                                        )}
                                                    </option>
                                                    {options.agents.map(
                                                        (item) => (
                                                            <option
                                                                key={item.value}
                                                                value={
                                                                    item.value
                                                                }
                                                            >
                                                                {item.label}
                                                            </option>
                                                        ),
                                                    )}
                                                </NativeSelect>
                                                <InputError
                                                    message={errors.assigned_to}
                                                />
                                            </div>
                                            <Textarea
                                                name="reason"
                                                rows={2}
                                                maxLength={1000}
                                                placeholder={t(
                                                    'support.reason_optional',
                                                )}
                                            />
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                disabled={processing}
                                                className="w-fit"
                                            >
                                                {processing && <Spinner />}
                                                {t('support.save_routing')}
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </SectionCard>
                        )}

                        {can.edit && (
                            <SectionCard title={t('support.fields.priority')}>
                                <Form
                                    {...SupportTicketController.priority.form(
                                        ticket.id,
                                    )}
                                    options={{ preserveScroll: true }}
                                    className="grid gap-3"
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <NativeSelect
                                                name="priority"
                                                aria-label={t(
                                                    'support.fields.priority',
                                                )}
                                                defaultValue={ticket.priority}
                                            >
                                                {options.priorities.map(
                                                    (item) => (
                                                        <option
                                                            key={item.value}
                                                            value={item.value}
                                                        >
                                                            {item.label}
                                                        </option>
                                                    ),
                                                )}
                                            </NativeSelect>
                                            <InputError
                                                message={errors.priority}
                                            />
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                disabled={processing}
                                                className="w-fit"
                                            >
                                                {processing && <Spinner />}
                                                {t('support.save_priority')}
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </SectionCard>
                        )}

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
                    </aside>
                </div>
            </PageContainer>
        </>
    );
}

function StatusPanel({ ticket }: { ticket: Props['ticket'] }) {
    const { t } = useTranslation();
    const [status, setStatus] = useState(ticket.transitions[0]?.value ?? '');

    return (
        <SectionCard title={t('support.change_status')}>
            <Form
                {...SupportTicketController.status.form(ticket.id)}
                options={{ preserveScroll: true }}
                className="grid gap-3"
            >
                {({ errors, processing }) => (
                    <>
                        <NativeSelect
                            name="status"
                            aria-label={t('support.columns.status')}
                            value={status}
                            onChange={(event) => setStatus(event.target.value)}
                        >
                            {ticket.transitions.map((item) => (
                                <option key={item.value} value={item.value}>
                                    {item.label}
                                </option>
                            ))}
                        </NativeSelect>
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
                                />
                                <InputError
                                    message={errors.resolution_summary}
                                />
                            </div>
                        )}
                        <Textarea
                            name="reason"
                            rows={2}
                            maxLength={1000}
                            placeholder={t('support.reason_optional')}
                        />
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={processing || status === ''}
                            className="w-fit"
                        >
                            {processing && <Spinner />}
                            {t('support.save_status')}
                        </Button>
                    </>
                )}
            </Form>
        </SectionCard>
    );
}

AdminSupportShow.layout = {
    breadcrumbs: [{ title: 'nav.support_tickets', href: index() }],
};
