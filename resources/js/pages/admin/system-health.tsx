import { Head, usePoll } from '@inertiajs/react';
import { Activity, AlarmClock, Inbox, XCircle } from 'lucide-react';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { ago } from '@/components/store-update-progress';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/system-health';

type Problem = 'scheduler_quiet' | 'workers_quiet' | 'backlog' | 'failing';

type Props = {
    health: {
        checked_at: string;
        scheduler_seen: string | null;
        worker_seen: string | null;
        fallback_seen: string | null;
        queues: { name: string; waiting: number | null; backlog: boolean }[];
        waiting: number;
        failed_last_hour: number;
        failed_last_day: number;
        failed_recent: {
            failed_at: string;
            job: string;
            queue: string;
            error: string;
        }[];
        problems: Problem[];
    };
    limits: {
        backlog_alert: number;
        failed_alert: number;
        worker_quiet_minutes: number;
        fallback: boolean;
    };
};

/**
 * Admin → System health: whether the queues, the workers and the scheduler
 * are doing their part, read live. Banij checks the same figures every minute
 * and says so in the bell, so nobody has to run anything to find out.
 */
export default function SystemHealth({ health, limits }: Props) {
    const { t, locale } = useTranslation();

    usePoll(30_000, { only: ['health'] });

    const when = (iso: string | null) =>
        iso ? ago(iso, locale) : t('health.never');

    const hint = (problem: Problem) =>
        ({
            scheduler_quiet: t('health.problems.scheduler_quiet.hint'),
            workers_quiet: t('health.problems.workers_quiet.hint', {
                minutes: limits.worker_quiet_minutes,
            }),
            backlog: t('health.problems.backlog.hint', {
                count: limits.backlog_alert,
            }),
            failing: t('health.problems.failing.hint', {
                count: limits.failed_alert,
            }),
        })[problem];

    return (
        <>
            <Head title={t('health.title')} />

            <PageContainer>
                <PageHeader
                    title={t('health.title')}
                    description={t('health.intro')}
                />

                {health.problems.length === 0 ? (
                    <Notice tone="success" title={t('health.all_good')}>
                        {t('health.refreshed', {
                            when: when(health.checked_at),
                        })}
                    </Notice>
                ) : (
                    health.problems.map((problem) => (
                        <Notice
                            key={problem}
                            tone={problem === 'backlog' ? 'warning' : 'danger'}
                            title={t(`health.problems.${problem}.title`)}
                        >
                            {hint(problem)}
                            {problem === 'workers_quiet' &&
                                limits.fallback &&
                                ` ${t('health.problems.workers_quiet.fallback')}`}
                        </Notice>
                    ))
                )}

                <StatCardGrid className="lg:grid-cols-4">
                    <StatCard
                        size="compact"
                        icon={Inbox}
                        label={t('health.stats.waiting')}
                        value={health.waiting.toLocaleString(locale)}
                    />
                    <StatCard
                        size="compact"
                        icon={Activity}
                        tone={
                            health.problems.includes('workers_quiet')
                                ? 'danger'
                                : 'neutral'
                        }
                        label={t('health.stats.worker')}
                        value={when(health.worker_seen)}
                    />
                    <StatCard
                        size="compact"
                        icon={AlarmClock}
                        tone={
                            health.problems.includes('scheduler_quiet')
                                ? 'danger'
                                : 'neutral'
                        }
                        label={t('health.stats.scheduler')}
                        value={when(health.scheduler_seen)}
                    />
                    <StatCard
                        size="compact"
                        icon={XCircle}
                        tone={
                            health.problems.includes('failing')
                                ? 'danger'
                                : 'neutral'
                        }
                        label={t('health.stats.failed')}
                        value={health.failed_last_day.toLocaleString(locale)}
                    />
                </StatCardGrid>

                <SectionCard
                    title={t('health.queues.title')}
                    description={
                        health.fallback_seen
                            ? t('health.fallback_seen', {
                                  when: when(health.fallback_seen),
                              })
                            : undefined
                    }
                >
                    <table className="w-full text-sm">
                        <thead className="text-muted-foreground text-left">
                            <tr>
                                <th className="py-2 font-medium">
                                    {t('health.queues.name')}
                                </th>
                                <th className="py-2 text-right font-medium">
                                    {t('health.queues.waiting')}
                                </th>
                                <th className="py-2 text-right font-medium">
                                    <span className="sr-only">
                                        {t('health.queues.ok')}
                                    </span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {health.queues.map((queue) => (
                                <tr key={queue.name} className="border-t">
                                    <td className="py-2 font-mono">
                                        {queue.name}
                                    </td>
                                    <td className="py-2 text-right tabular-nums">
                                        {queue.waiting === null
                                            ? t('health.queues.unknown')
                                            : queue.waiting.toLocaleString(
                                                  locale,
                                              )}
                                    </td>
                                    <td className="py-2 text-right">
                                        <StatusPill
                                            tone={
                                                queue.waiting === null
                                                    ? 'neutral'
                                                    : queue.backlog
                                                      ? 'warning'
                                                      : 'success'
                                            }
                                            label={
                                                queue.waiting === null
                                                    ? t('health.queues.unknown')
                                                    : queue.backlog
                                                      ? t(
                                                            'health.queues.backlog',
                                                        )
                                                      : t('health.queues.ok')
                                            }
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </SectionCard>

                <SectionCard title={t('health.failed.title')}>
                    {health.failed_recent.length === 0 ? (
                        <EmptyState title={t('health.failed.empty')} />
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="text-muted-foreground text-left">
                                    <tr>
                                        <th className="py-2 pr-4 font-medium">
                                            {t('health.failed.when')}
                                        </th>
                                        <th className="py-2 pr-4 font-medium">
                                            {t('health.failed.job')}
                                        </th>
                                        <th className="py-2 pr-4 font-medium">
                                            {t('health.failed.queue')}
                                        </th>
                                        <th className="py-2 font-medium">
                                            {t('health.failed.error')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {health.failed_recent.map((job, row) => (
                                        <tr
                                            key={`${job.failed_at}-${row}`}
                                            className="border-t align-top"
                                        >
                                            <td className="py-2 pr-4 whitespace-nowrap">
                                                {when(job.failed_at)}
                                            </td>
                                            <td className="py-2 pr-4">
                                                {job.job}
                                            </td>
                                            <td className="py-2 pr-4 font-mono">
                                                {job.queue}
                                            </td>
                                            <td className="text-muted-foreground py-2 break-all">
                                                {job.error}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </SectionCard>
            </PageContainer>
        </>
    );
}

SystemHealth.layout = {
    breadcrumbs: [{ title: 'nav.system_health', href: index() }],
};
