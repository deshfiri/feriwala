import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Archive,
    CheckCircle2,
    Pencil,
    Send,
    Trash2,
} from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import DetailList, { DetailItem } from '@/components/detail-list';
import { RICH_TEXT } from '@/components/forms/rich-text-editor';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { channelNames, notificationMoment } from '@/lib/announcements';
import { cn } from '@/lib/utils';
import {
    archive,
    destroy,
    edit,
    index,
    publish,
    show,
} from '@/routes/admin/notifications';
import type { Column, Paginator } from '@/types';
import type {
    NotificationChannel,
    NotificationPanel,
    NotificationRecipient,
    NotificationRow,
} from '@/types/announcements';

type Unsent = {
    id: number;
    recipient: string;
    channel: NotificationChannel;
    status: 'failed' | 'skipped';
    reason: string | null;
};

type Props = {
    panel: NotificationPanel;
    notification: NotificationRow & {
        email_body: string | null;
        sms_body: string | null;
        selected: NotificationRecipient[];
    };
    unsent: Paginator<Unsent>;
    can: { write: boolean };
};

const OUTCOMES = ['sent', 'skipped', 'failed', 'pending'] as const;

/** Why a delivery was skipped, as a code with its own words. */
const REASONS = ['no_owner', 'no_email', 'no_bd_mobile'];

/**
 * One notification: what it says, who it went to, and how each channel went.
 * A draft or a scheduled one can still be changed, published at once or
 * deleted; one that has gone out can only be archived out of the bell.
 */
export default function NotificationShow({
    panel,
    notification,
    unsent,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const target: [NotificationPanel, string] = [panel, notification.id];
    const gone =
        notification.status.value !== 'draft' &&
        notification.status.value !== 'scheduled';
    const moment = notificationMoment(notification, t, locale);

    const unsentColumns: Column<Unsent>[] = [
        {
            key: 'recipient',
            header: t('announcements.unsent_columns.recipient'),
            alwaysVisible: true,
            cell: (row) => <span className="font-medium">{row.recipient}</span>,
        },
        {
            key: 'channel',
            header: t('announcements.unsent_columns.channel'),
            cell: (row) => t(`announcements.channel.${row.channel}`),
        },
        {
            key: 'reason',
            header: t('announcements.unsent_columns.reason'),
            align: 'end',
            alwaysVisible: true,
            cell: (row) => (
                <span className="text-muted-foreground text-sm">
                    {row.reason === null
                        ? t(`announcements.delivery.${row.status}`)
                        : REASONS.includes(row.reason)
                          ? t(`announcements.reasons.${row.reason}`)
                          : // A failure keeps the provider's own message.
                            row.reason}
                </span>
            ),
        },
    ];

    const actions = can.write && (
        <>
            {notification.editable && (
                <>
                    <ConfirmButton
                        variant="ghost"
                        size="sm"
                        confirm={{
                            title: t('announcements.confirm_delete_title'),
                            description: t('announcements.confirm_delete_body'),
                            confirmLabel: t('announcements.delete'),
                        }}
                        onClick={() =>
                            router.delete(destroy.url(target), {
                                preserveScroll: true,
                            })
                        }
                    >
                        <Trash2 className="size-4" aria-hidden="true" />
                        {t('announcements.delete')}
                    </ConfirmButton>
                    <Button variant="outline" size="sm" asChild>
                        <Link href={edit(target)}>
                            <Pencil className="size-4" aria-hidden="true" />
                            {t('common.actions.edit')}
                        </Link>
                    </Button>
                    <ConfirmButton
                        size="sm"
                        confirm={{
                            title: t('announcements.confirm_publish_title'),
                            description: t(
                                'announcements.confirm_publish_body',
                                {
                                    audience:
                                        notification.audience === 'selected'
                                            ? t(
                                                  `announcements.audience_count.${panel}`,
                                                  {
                                                      count: notification
                                                          .selected.length,
                                                  },
                                              )
                                            : t(
                                                  `announcements.audiences.${panel}.${notification.audience}`,
                                              ),
                                    channels: channelNames(
                                        notification.channels,
                                        t,
                                    ),
                                },
                            ),
                            confirmLabel: t('announcements.save.publish'),
                            destructive: false,
                        }}
                        onClick={() =>
                            router.post(
                                publish.url(target),
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        <Send className="size-4" aria-hidden="true" />
                        {t('announcements.save.publish')}
                    </ConfirmButton>
                </>
            )}
            {notification.archivable && (
                <ConfirmButton
                    variant="outline"
                    size="sm"
                    confirm={{
                        title: t('announcements.confirm_archive_title'),
                        description: t('announcements.confirm_archive_body'),
                        confirmLabel: t('announcements.archive'),
                    }}
                    onClick={() =>
                        router.post(
                            archive.url(target),
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    <Archive className="size-4" aria-hidden="true" />
                    {t('announcements.archive')}
                </ConfirmButton>
            )}
        </>
    );

    return (
        <>
            <Head title={notification.subject ?? t('announcements.details')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={notification.preview ?? t('announcements.untitled')}
                    back={{
                        href: index(panel),
                        label: t('announcements.back'),
                    }}
                    meta={
                        <>
                            <StatusPill
                                tone={notification.kind.tone}
                                label={notification.kind.label}
                            />
                            <StatusPill
                                tone={notification.status.tone}
                                label={notification.status.label}
                            />
                        </>
                    }
                    actions={actions || undefined}
                />

                {errors.intent && (
                    <Notice tone="danger">{errors.intent}</Notice>
                )}

                <SectionCard title={t('announcements.details')}>
                    <DetailList>
                        <DetailItem label={t('announcements.language')}>
                            {notification.locale.label}
                        </DetailItem>
                        <DetailItem label={t('announcements.audience')}>
                            {t(
                                `announcements.audiences.${panel}.${notification.audience}`,
                            )}
                        </DetailItem>
                        <DetailItem label={t('announcements.channels')}>
                            {channelNames(notification.channels, t)}
                        </DetailItem>
                        {moment !== null && (
                            <DetailItem label={t('announcements.when')}>
                                {moment}
                            </DetailItem>
                        )}
                        {gone && (
                            <DetailItem
                                label={t('announcements.labels.recipients')}
                            >
                                <span className="tabular-nums">
                                    {t(`announcements.recipients.${panel}`, {
                                        count: notification.recipients,
                                    })}
                                </span>
                            </DetailItem>
                        )}
                        {notification.created_by !== null && (
                            <DetailItem
                                label={t('announcements.labels.written_by')}
                            >
                                {notification.created_by}
                            </DetailItem>
                        )}
                        {notification.updated_by !== null && (
                            <DetailItem
                                label={t('announcements.labels.changed_by')}
                            >
                                {notification.updated_by}
                            </DetailItem>
                        )}
                        {notification.selected.length > 0 && (
                            <DetailItem
                                label={t('announcements.labels.picked')}
                                span
                            >
                                {notification.selected
                                    .map((recipient) => recipient.name)
                                    .join(', ')}
                            </DetailItem>
                        )}
                    </DetailList>
                </SectionCard>

                <SectionCard title={t('announcements.message')}>
                    <DetailList columns={1}>
                        {(notification.channels.includes('email') ||
                            notification.channels.includes('bell')) && (
                            <DetailItem
                                label={t('announcements.email_subject')}
                            >
                                {notification.subject ??
                                    t('announcements.nothing_written')}
                            </DetailItem>
                        )}
                        {notification.channels.includes('email') && (
                            <DetailItem label={t('announcements.email_body')}>
                                {notification.email_body ? (
                                    /* Cleaned to the email allowlist on the server. */
                                    <div
                                        className={cn(RICH_TEXT, 'max-w-prose')}
                                        dangerouslySetInnerHTML={{
                                            __html: notification.email_body,
                                        }}
                                    />
                                ) : (
                                    t('announcements.nothing_written')
                                )}
                            </DetailItem>
                        )}
                        {notification.channels.includes('sms') && (
                            <DetailItem label={t('announcements.sms_body')}>
                                <p className="whitespace-pre-wrap">
                                    {notification.sms_body ??
                                        t('announcements.nothing_written')}
                                </p>
                            </DetailItem>
                        )}
                    </DetailList>
                </SectionCard>

                {gone && (
                    <SectionCard title={t('announcements.results_title')}>
                        <DetailList columns={3}>
                            {notification.channels.map((channel) => {
                                const counts =
                                    notification.results[channel] ?? {};
                                const lines = OUTCOMES.filter(
                                    (outcome) => (counts[outcome] ?? 0) > 0,
                                ).map((outcome) =>
                                    t(`announcements.results.${outcome}`, {
                                        count: counts[outcome] ?? 0,
                                    }),
                                );

                                return (
                                    <DetailItem
                                        key={channel}
                                        label={t(
                                            `announcements.channel.${channel}`,
                                        )}
                                    >
                                        <span className="tabular-nums">
                                            {lines.length > 0
                                                ? lines.join(' · ')
                                                : '—'}
                                        </span>
                                    </DetailItem>
                                );
                            })}
                        </DetailList>
                    </SectionCard>
                )}

                {/* Only when somebody was missed: a clean send needs no empty box. */}
                {gone && unsent.total > 0 && (
                    <SectionCard
                        title={t('announcements.unsent')}
                        contentClassName="px-0 py-0"
                    >
                        <DataTable
                            columns={unsentColumns}
                            paginator={unsent}
                            rowKey={(row) => row.id}
                            caption={t('announcements.unsent')}
                            searchable={false}
                            onlyReload={['unsent']}
                            emptyState={
                                <EmptyState
                                    icon={CheckCircle2}
                                    title={t('announcements.unsent_empty')}
                                />
                            }
                        />
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}

NotificationShow.layout = ({
    panel,
    notification,
}: {
    panel: NotificationPanel;
    notification: NotificationRow;
}) => ({
    breadcrumbs: [
        {
            title: `announcements.panels.${panel}.title`,
            href: index(panel),
        },
        {
            title: 'announcements.details',
            href: show([panel, notification.id]),
        },
    ],
});
