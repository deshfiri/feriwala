import { Form, Head, Link } from '@inertiajs/react';
import TrackingMonitorController from '@/actions/App/Http/Controllers/Admin/TrackingMonitorController';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { index as adminWebsiteMarketing } from '@/routes/admin/websites/marketing';

type Props = {
    totals: {
        platform: string;
        status: string;
        total: number;
        duplicates: number;
    }[];
    pending_queue: number;
    integrations: {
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
    }[];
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

                <SectionCard title={t('tracking.monitor.integrations')}>
                    {integrations.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('tracking.monitor.none')}
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="text-muted-foreground text-xs">
                                    <tr>
                                        <th className="py-2 pr-3">
                                            {t('tracking.monitor.website')}
                                        </th>
                                        <th className="py-2 pr-3">
                                            {t('tracking.monitor.platform')}
                                        </th>
                                        <th className="py-2 pr-3">
                                            {t('tracking.monitor.health')}
                                        </th>
                                        <th className="py-2 pr-3">
                                            {t('tracking.labels.last_success')}
                                        </th>
                                        <th className="py-2 pr-3">
                                            {t('tracking.monitor.failed')}
                                        </th>
                                        <th className="py-2 pr-3">
                                            {t('tracking.monitor.feed')}
                                        </th>
                                        <th />
                                    </tr>
                                </thead>
                                <tbody className="divide-border divide-y">
                                    {integrations.map((row) => {
                                        const status = row.enabled
                                            ? row.status
                                            : 'off';

                                        return (
                                            <tr key={row.id}>
                                                <td className="py-2 pr-3">
                                                    <Link
                                                        href={adminWebsiteMarketing(
                                                            row.website.id,
                                                        )}
                                                        className="font-medium underline-offset-2 hover:underline"
                                                    >
                                                        {row.website.name}
                                                    </Link>
                                                    <div className="text-muted-foreground text-xs">
                                                        {row.website.host}
                                                    </div>
                                                </td>
                                                <td className="py-2 pr-3 capitalize">
                                                    {row.platform}
                                                </td>
                                                <td className="py-2 pr-3">
                                                    <StatusPill
                                                        tone={
                                                            tones[status] ??
                                                            'neutral'
                                                        }
                                                        label={t(
                                                            `tracking.status.${status}`,
                                                        )}
                                                    />
                                                    {row.enabled &&
                                                        !row.server_ready && (
                                                            <div className="text-muted-foreground text-xs">
                                                                {t(
                                                                    'tracking.monitor.server_off',
                                                                )}
                                                            </div>
                                                        )}
                                                </td>
                                                <td className="py-2 pr-3 text-xs">
                                                    {when(row.last_success_at)}
                                                </td>
                                                <td className="py-2 pr-3">
                                                    {row.failed}
                                                </td>
                                                <td className="py-2 pr-3 text-xs">
                                                    {when(
                                                        row.feed_last_fetched_at,
                                                    )}
                                                    {row.feed_item_count !==
                                                        null &&
                                                        ` · ${row.feed_item_count}`}
                                                </td>
                                                <td className="py-2">
                                                    {row.failed > 0 && (
                                                        <Form
                                                            {...TrackingMonitorController.retry.form()}
                                                            options={{
                                                                preserveScroll: true,
                                                            }}
                                                            transform={(
                                                                data,
                                                            ) => ({
                                                                ...data,
                                                                integration:
                                                                    row.id,
                                                            })}
                                                        >
                                                            {({
                                                                processing,
                                                            }) => (
                                                                <Button
                                                                    type="submit"
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    disabled={
                                                                        processing
                                                                    }
                                                                >
                                                                    {t(
                                                                        'tracking.actions.retry',
                                                                    )}
                                                                </Button>
                                                            )}
                                                        </Form>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </SectionCard>

                <SectionCard title={t('tracking.monitor.recent_errors')}>
                    {recentErrors.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('tracking.monitor.no_errors')}
                        </p>
                    ) : (
                        <ul className="divide-border divide-y text-sm">
                            {recentErrors.map((row) => (
                                <li key={row.id} className="py-2">
                                    <div className="font-medium">
                                        {row.website} · {row.platform} ·{' '}
                                        {row.event}
                                    </div>
                                    <div className="text-danger text-xs break-words">
                                        {row.error}
                                    </div>
                                    <div className="text-muted-foreground text-xs">
                                        {when(row.updated_at)} · {row.attempts}×
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>
            </PageContainer>
        </>
    );
}
