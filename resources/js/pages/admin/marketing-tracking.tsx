import { Form, Head, Link } from '@inertiajs/react';
import { Radar } from 'lucide-react';
import TrackingMonitorController from '@/actions/App/Http/Controllers/Admin/TrackingMonitorController';
import DataTable from '@/components/data-table/data-table';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import type { Column, Paginator } from '@/types';
import { index as adminWebsiteMarketing } from '@/routes/admin/websites/marketing';

type IntegrationRow = {
    id: string;
    platform: string;
    website: { id: string; name: string; host: string };
    enabled: boolean;
    server_ready: boolean;
    status: string;
    last_success_at: string | null;
    last_failure_at: string | null;
    last_error: string | null;
    failed: number;
    feed_last_fetched_at: string | null;
    feed_item_count: number | null;
};

type Props = {
    totals: {
        platform: string;
        status: string;
        total: number;
        duplicates: number;
    }[];
    pending_queue: number;
    /** Ten at a time, newest settings first. */
    integrations: Paginator<IntegrationRow>;
    /** What the integrations are narrowed to, by shop name or address. */
    integration_search: string;
    recent_errors: {
        id: string;
        website: string;
        platform: string;
        event: string;
        error: string | null;
        attempts: number;
        updated_at: string;
    }[];
};

const tones: Record<string, StatusTone> = {
    connected: 'success',
    failing: 'danger',
    not_tested: 'warning',
    off: 'neutral',
};

const when = (value: string | null) =>
    value ? new Date(value).toLocaleString() : '—';

/**
 * Every storefront's marketing and tracking integrations in one place.
 */
export default function MarketingTracking({
    totals,
    pending_queue: pendingQueue,
    integrations,
    integration_search: integrationSearch,
    recent_errors: recentErrors,
}: Props) {
    const { t } = useTranslation();
    const platforms = ['google', 'meta', 'tiktok'];
    const count = (platform: string, status: string) =>
        totals
            .filter((row) => row.platform === platform && row.status === status)
            .reduce((sum, row) => sum + row.total, 0);
    const duplicates = (platform: string) =>
        totals
            .filter((row) => row.platform === platform)
            .reduce((sum, row) => sum + row.duplicates, 0);

    const integrationColumns: Column<IntegrationRow>[] = [
        {
            key: 'website',
            header: t('tracking.monitor.website'),
            alwaysVisible: true,
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={adminWebsiteMarketing(row.website.id)}
                        className="font-medium underline-offset-2 hover:underline"
                    >
                        {row.website.name}
                    </Link>
                    <div className="text-muted-foreground text-xs">
                        {row.website.host}
                    </div>
                </div>
            ),
        },
        {
            key: 'platform',
            header: t('tracking.monitor.platform'),
            cell: (row) => <span className="capitalize">{row.platform}</span>,
        },
        {
            key: 'status',
            header: t('tracking.monitor.health'),
            cell: (row) => {
                const status = row.enabled ? row.status : 'off';

                return (
                    <div>
                        <StatusPill
                            tone={tones[status] ?? 'neutral'}
                            label={t(`tracking.status.${status}`)}
                        />
                        {row.enabled && !row.server_ready && (
                            <div className="text-muted-foreground text-xs">
                                {t('tracking.monitor.server_off')}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'last_success',
            header: t('tracking.labels.last_success'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-xs">{when(row.last_success_at)}</span>
            ),
        },
        {
            key: 'failed',
            header: t('tracking.monitor.failed'),
            cell: (row) => row.failed,
        },
        {
            key: 'feed',
            header: t('tracking.monitor.feed'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-xs">
                    {when(row.feed_last_fetched_at)}
                    {row.feed_item_count !== null &&
                        ` · ${row.feed_item_count}`}
                </span>
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            pinned: false,
            cell: (row) =>
                row.failed > 0 && (
                    <Form
                        {...TrackingMonitorController.retry.form()}
                        options={{ preserveScroll: true }}
                        transform={(data) => ({
                            ...data,
                            integration: row.id,
                        })}
                    >
                        {({ processing }) => (
                            <Button
                                type="submit"
                                size="sm"
                                variant="ghost"
                                disabled={processing}
                            >
                                {t('tracking.actions.retry')}
                            </Button>
                        )}
                    </Form>
                ),
        },
    ];

    return (
        <>
            <Head title={t('tracking.monitor.title')} />

            <PageContainer>
                <PageHeader
                    title={t('tracking.monitor.title')}
                    description={t('tracking.monitor.subtitle')}
                    actions={
                        <Form
                            {...TrackingMonitorController.retry.form()}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="outline"
                                    disabled={processing}
                                >
                                    {t('tracking.monitor.retry_all')}
                                </Button>
                            )}
                        </Form>
                    }
                />

                <dl className="grid grid-cols-1 gap-3 sm:grid-cols-4">
                    <div className="bg-card rounded-xl border p-4">
                        <dt className="text-muted-foreground text-xs">
                            {t('tracking.monitor.pending_queue')}
                        </dt>
                        <dd className="text-2xl font-semibold">
                            {pendingQueue}
                        </dd>
                    </div>
                    {platforms.map((platform) => (
                        <div
                            key={platform}
                            className="bg-card rounded-xl border p-4"
                        >
                            <dt className="text-muted-foreground text-xs capitalize">
                                {platform}
                            </dt>
                            <dd className="text-sm max-sm:mt-2 max-sm:grid max-sm:grid-cols-2 max-sm:gap-x-3 max-sm:gap-y-1">
                                <span>
                                    {t('tracking.labels.sent')}:{' '}
                                    {count(platform, 'sent')}
                                    <span className="max-sm:hidden"> · </span>
                                </span>
                                <span>
                                    {t('tracking.labels.failed')}:{' '}
                                    {count(platform, 'failed')}
                                    <span className="max-sm:hidden"> · </span>
                                </span>
                                <span>
                                    {t('tracking.labels.pending')}:{' '}
                                    {count(platform, 'pending')}
                                    <span className="max-sm:hidden"> · </span>
                                </span>
                                <span>
                                    {t('tracking.labels.duplicates')}:{' '}
                                    {duplicates(platform)}
                                </span>
                            </dd>
                        </div>
                    ))}
                </dl>

                <SectionCard
                    title={t('tracking.monitor.integrations')}
                    contentClassName="px-0 py-0"
                >
                    <DataTable
                        columns={integrationColumns}
                        paginator={integrations}
                        rowKey={(row) => row.id}
                        caption={t('tracking.monitor.integrations')}
                        searchPlaceholder={t('paging.tracking.search')}
                        onlyReload={['integrations', 'integration_search']}
                        emptyState={
                            <EmptyState
                                icon={Radar}
                                title={t(
                                    integrations.total > 0 ||
                                        integrationSearch !== ''
                                        ? 'common.table.no_results'
                                        : 'tracking.monitor.none',
                                )}
                            />
                        }
                    />
                </SectionCard>

                <SectionCard title={t('tracking.monitor.recent_errors')}>
                    {recentErrors.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('tracking.monitor.no_errors')}
                        </p>
                    ) : (
                        <PagedList
                            items={recentErrors}
                            pageKey="errors_page"
                            bleed
                        >
                            {(rows) => (
                                <ul className="divide-border divide-y text-sm">
                                    {rows.map((row) => (
                                        <li key={row.id} className="py-2">
                                            <div className="font-medium">
                                                {row.website} · {row.platform} ·{' '}
                                                {row.event}
                                            </div>
                                            <div className="text-danger text-xs break-words">
                                                {row.error}
                                            </div>
                                            <div className="text-muted-foreground text-xs">
                                                {when(row.updated_at)} ·{' '}
                                                {row.attempts}×
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </PagedList>
                    )}
                </SectionCard>
            </PageContainer>
        </>
    );
}
