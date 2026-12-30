import { Head, Link } from '@inertiajs/react';
import {
    CircleAlert,
    CircleCheck,
    CircleDashed,
    CircleOff,
    RefreshCw,
    TriangleAlert,
    MonitorSmartphone,
    type LucideIcon,
} from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import type { StatCardTone } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import {
    websiteConnectionTone,
    type WebsiteConnectionState,
} from '@/components/website-connection-card';
import { websiteStatusTone } from '@/lib/website';
import { Button } from '@/components/ui/button';
import { create, index } from '@/routes/admin/websites';
import type { Column, Paginator } from '@/types';
import type { WebsiteSummary } from '@/types/website';

/** A website as this list shows it: with how its store is connected (D83). */
type WebsiteRow = WebsiteSummary & {
    /** The part of it that opens first, for whoever is looking. */
    url: string;
    connection: WebsiteConnectionState;
    last_heard_at: string | null;
};

type Props = {
    websites: Paginator<WebsiteRow>;
    can: { provision: boolean };
    filters: {
        search: string | null;
        status: string | null;
        connection: string | null;
    };
    statuses: { value: string; label: string }[];
    /** How many open websites stand at each connection word. */
    connections: { value: string; label: string; count: number }[];
};

const CONNECTION_TILES: Record<
    string,
    { icon: LucideIcon; tone: StatCardTone }
> = {
    action_required: { icon: CircleAlert, tone: 'danger' },
    disconnected: { icon: CircleOff, tone: 'neutral' },
    reconnecting: { icon: RefreshCw, tone: 'warning' },
    degraded: { icon: TriangleAlert, tone: 'warning' },
    synchronizing: { icon: RefreshCw, tone: 'info' },
    connected: { icon: CircleCheck, tone: 'success' },
    not_connected: { icon: CircleDashed, tone: 'neutral' },
};

const selectClass =
    'border-input bg-background focus-visible:ring-ring h-9 rounded-lg border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Every partner storefront on the platform (§16.3, §16.4).
 *
 * Websites with charges outstanding say so beside the status, because that is
 * the usual reason a build has not started and the usual thing a support call
 * is about.
 */
export default function AdminWebsites({
    websites,
    can,
    filters,
    statuses,
    connections,
}: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({
        only: ['websites', 'filters', 'connections'],
    });

    const columns: Column<WebsiteRow>[] = [
        {
            key: 'name',
            card: 'title',
            header: t('website.show.address'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={row.url}
                        className="block truncate text-sm font-medium underline-offset-4 hover:underline"
                    >
                        {row.name}
                    </Link>
                    <div className="text-muted-foreground truncate font-mono text-xs">
                        {row.host}
                    </div>
                </div>
            ),
        },
        {
            key: 'account',
            card: 'field',
            header: t('website.admin.account'),
            cell: (row) => (
                <span className="text-sm">{row.account?.name ?? '—'}</span>
            ),
        },
        {
            key: 'status',
            card: 'badge',
            header: t('website.show.status'),
            cell: (row) => (
                <div className="space-y-1">
                    <StatusPill
                        tone={websiteStatusTone(row.status)}
                        label={row.status_label}
                    />
                    {row.outstanding_charges > 0 && (
                        <div className="text-warning-foreground text-xs font-medium">
                            {t('website.index.outstanding', {
                                count: String(row.outstanding_charges),
                            })}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'health',
            card: 'field',
            header: t('website.show.connection'),
            priority: 'secondary',
            cell: (row) => (
                <div className="space-y-1">
                    <StatusPill
                        tone={websiteConnectionTone(row.connection.status)}
                        label={row.connection.label}
                    />
                    <div
                        className="text-muted-foreground max-w-64 text-xs"
                        title={row.connection.reason}
                    >
                        {t('website.connection.last_heard')}:{' '}
                        {row.last_heard_at
                            ? new Date(row.last_heard_at).toLocaleString(locale)
                            : t('website.integration.never')}
                    </div>
                </div>
            ),
        },
    ];

    return (
        <>
            <Head title={t('website.admin_title')} />

            <PageContainer>
                <PageHeader
                    title={t('website.admin_title')}
                    description={t('website.admin_subtitle')}
                    actions={
                        can.provision && (
                            <Button asChild>
                                <Link href={create()}>
                                    {t('website.admin.new_website')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {/* How every open website's store is connected; a tile
                    narrows the list to it. */}
                <StatCardGrid className="sm:grid-cols-4 2xl:grid-cols-7">
                    {connections.map((tile) => {
                        const look = CONNECTION_TILES[tile.value];
                        const chosen = filters.connection === tile.value;

                        return (
                            <button
                                key={tile.value}
                                type="button"
                                aria-pressed={chosen}
                                onClick={() =>
                                    setFilter(
                                        'connection',
                                        chosen ? undefined : tile.value,
                                    )
                                }
                                className="focus-visible:ring-ring h-full rounded-xl text-left focus-visible:ring-2 focus-visible:outline-none"
                                data-test={`connection-tile-${tile.value}`}
                            >
                                <StatCard
                                    className={
                                        chosen
                                            ? 'ring-ring h-full ring-2'
                                            : 'hover:bg-accent/40 h-full transition'
                                    }
                                    label={tile.label}
                                    value={tile.count.toLocaleString(locale)}
                                    icon={look?.icon}
                                    tone={look?.tone ?? 'neutral'}
                                />
                            </button>
                        );
                    })}
                </StatCardGrid>

                <DataTable
                    columns={columns}
                    paginator={websites}
                    rowKey={(row) => row.id}
                    caption={t('website.admin_title')}
                    searchPlaceholder={t('common.search.websites')}
                    searchHelp={t('website.admin.search')}
                    onlyReload={['websites', 'filters', 'connections']}
                    activeFilters={
                        (filters.status ? 1 : 0) + (filters.connection ? 1 : 0)
                    }
                    filters={
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                aria-label={t('website.connection.filter')}
                                value={filters.connection ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'connection',
                                        event.target.value || undefined,
                                    )
                                }
                                className={selectClass}
                                data-test="connection-filter"
                            >
                                <option value="">
                                    {t('website.connection.all')}
                                </option>
                                {connections.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                            <select
                                aria-label={t('website.admin.status_filter')}
                                value={filters.status ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'status',
                                        event.target.value || undefined,
                                    )
                                }
                                className={selectClass}
                            >
                                <option value="">
                                    {t('website.admin.all_statuses')}
                                </option>
                                {statuses.map((status) => (
                                    <option
                                        key={status.value}
                                        value={status.value}
                                    >
                                        {status.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    }
                    emptyState={
                        <ListEmptyState
                            icon={MonitorSmartphone}
                            title={t('website.admin.empty')}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminWebsites.layout = {
    breadcrumbs: [
        {
            title: 'nav.partner_websites',
            href: index(),
        },
    ],
};
