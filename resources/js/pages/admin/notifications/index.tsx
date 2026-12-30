import { Head, Link } from '@inertiajs/react';
import { Megaphone, Plus, SearchX } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { channelNames, notificationMoment } from '@/lib/announcements';
import { create, index, show } from '@/routes/admin/notifications';
import type { Column, Paginator } from '@/types';
import type {
    NotificationOption,
    NotificationPanel,
    NotificationRow,
} from '@/types/announcements';

type Props = {
    panel: NotificationPanel;
    /** Not `notifications`: that is the header bell's own shared prop. */
    items: Paginator<NotificationRow>;
    filters: { status: string | null; kind: string | null; search: string };
    statuses: NotificationOption[];
    kinds: NotificationOption[];
    can: { write: boolean };
};

/**
 * Admin → Notifications → Partner (or Vendor) Notifications: every
 * announcement, important notice and general notification for one side,
 * drafts and scheduled ones first, ten to a page.
 */
export default function NotificationsIndex({
    panel,
    items,
    filters,
    statuses,
    kinds,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({
        only: ['items', 'filters'],
    });
    const filtered =
        filters.status !== null ||
        filters.kind !== null ||
        filters.search !== '';

    const columns: Column<NotificationRow>[] = [
        {
            key: 'notification',
            header: t('announcements.columns.notification'),
            alwaysVisible: true,
            cell: (row) => (
                <div className="flex min-w-0 items-center gap-2">
                    <StatusPill tone={row.kind.tone} label={row.kind.label} />
                    <Link
                        href={show([panel, row.id])}
                        className="min-w-0 truncate font-medium hover:underline"
                    >
                        {row.preview ?? t('announcements.untitled')}
                    </Link>
                </div>
            ),
        },
        {
            key: 'audience',
            header: t('announcements.columns.audience'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {t(`announcements.audiences.${panel}.${row.audience}`)}
                    {row.status.value !== 'draft' &&
                        row.status.value !== 'scheduled' && (
                            <span className="text-muted-foreground tabular-nums">
                                {' · '}
                                {row.recipients}
                            </span>
                        )}
                </span>
            ),
        },
        {
            key: 'channels',
            header: t('announcements.columns.channels'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {channelNames(row.channels, t, true)}
                </span>
            ),
        },
        {
            key: 'when',
            header: t('announcements.columns.when'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-muted-foreground text-sm whitespace-nowrap">
                    {notificationMoment(row, t, locale) ?? '—'}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('announcements.columns.status'),
            align: 'end',
            alwaysVisible: true,
            cell: (row) => (
                <StatusPill tone={row.status.tone} label={row.status.label} />
            ),
        },
    ];

    return (
        <>
            <Head title={t(`announcements.panels.${panel}.title`)} />

            <PageContainer>
                <PageHeader
                    title={t(`announcements.panels.${panel}.title`)}
                    description={t(`announcements.panels.${panel}.description`)}
                    actions={
                        can.write && (
                            <Button size="sm" asChild>
                                <Link href={create(panel)}>
                                    <Plus
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('announcements.new')}
                                </Link>
                            </Button>
                        )
                    }
                />

                <DataTable
                    columns={columns}
                    paginator={items}
                    rowKey={(row) => row.id}
                    caption={t(`announcements.panels.${panel}.title`)}
                    searchPlaceholder={t('common.search.notifications')}
                    searchHelp={t('announcements.search')}
                    onlyReload={['items', 'filters']}
                    activeFilters={
                        (filters.status !== null ? 1 : 0) +
                        (filters.kind !== null ? 1 : 0)
                    }
                    filters={
                        <>
                            <NativeSelect
                                size="sm"
                                aria-label={t('announcements.columns.status')}
                                value={filters.status ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'status',
                                        event.target.value || undefined,
                                    )
                                }
                            >
                                <option value="">
                                    {t('announcements.all_statuses')}
                                </option>
                                {statuses.map((status) => (
                                    <option
                                        key={status.value}
                                        value={status.value}
                                    >
                                        {status.label}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                size="sm"
                                aria-label={t('announcements.kind')}
                                value={filters.kind ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'kind',
                                        event.target.value || undefined,
                                    )
                                }
                            >
                                <option value="">
                                    {t('announcements.all_kinds')}
                                </option>
                                {kinds.map((kind) => (
                                    <option key={kind.value} value={kind.value}>
                                        {kind.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </>
                    }
                    renderCard={(row) => (
                        <Link
                            href={show([panel, row.id])}
                            className="block space-y-2"
                        >
                            <span className="flex items-start justify-between gap-3">
                                <span className="min-w-0 font-medium">
                                    {row.preview ?? t('announcements.untitled')}
                                </span>
                                <StatusPill
                                    tone={row.status.tone}
                                    label={row.status.label}
                                />
                            </span>
                            <span className="flex flex-wrap items-center gap-2">
                                <StatusPill
                                    tone={row.kind.tone}
                                    label={row.kind.label}
                                />
                                <span className="text-muted-foreground text-sm">
                                    {channelNames(row.channels, t, true)}
                                </span>
                            </span>
                            <span className="text-muted-foreground block text-sm">
                                {notificationMoment(row, t, locale)}
                            </span>
                        </Link>
                    )}
                    emptyState={
                        <EmptyState
                            icon={filtered ? SearchX : Megaphone}
                            title={t(
                                filtered
                                    ? 'announcements.no_matches'
                                    : 'announcements.empty',
                            )}
                            description={
                                !filtered && can.write
                                    ? t('announcements.empty_help')
                                    : undefined
                            }
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

NotificationsIndex.layout = ({ panel }: { panel: NotificationPanel }) => ({
    breadcrumbs: [
        {
            title: `announcements.panels.${panel}.title`,
            href: index(panel),
        },
    ],
});
