import { Head, router } from '@inertiajs/react';
import {
    CheckCircle2,
    Clock,
    Eye,
    GraduationCap,
    PlaySquare,
    Users,
} from '@/components/icons';
import { SimpleList } from '@/components/admin-dashboard/overview-blocks';
import PagedList from '@/components/paged-list';
import NativeSelect from '@/components/forms/native-select';
import { formatDuration, timeAgo } from '@/components/learning/format';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import LateSection from '@/components/skeleton/late-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import { useTranslation } from '@/hooks/use-translation';
import { analytics } from '@/routes/admin/learning-center';
import learningReportShape from '@/skeletons/learning-report.json';

type Report = {
    period: string;
    totals: {
        published: number;
        views: number;
        viewers: number;
        average_watch_seconds: number;
        completion_rate: string;
        learners: number;
    };
    top_videos: {
        id: string;
        title: string;
        views: number;
        viewers: number;
        average_watch_seconds: number;
        completion_rate: string;
    }[];
    partners: {
        name: string;
        number: string | null;
        started: number;
        completed: number;
        people: number;
        watched_seconds: number;
        last_active: string;
    }[];
    categories: {
        id: string;
        name: string;
        videos: number;
        views: number;
        started: number;
        completion_rate: string;
    }[];
};

type Props = {
    report?: Report;
    period: string;
    periods: string[];
};

/**
 * How Partners use the Learning Center (decided 2026-12-14): from playback the
 * player reported, never page visits.
 */
export default function LearningAnalytics({ report, period, periods }: Props) {
    const { t, locale } = useTranslation();
    const number = (value: number) => value.toLocaleString(locale);
    const watch = (seconds: number) => formatDuration(seconds) ?? '0:00';

    return (
        <>
            <Head title={t('learning.admin.analytics.title')} />

            <PageContainer>
                <PageHeader
                    title={t('learning.admin.analytics.title')}
                    description={t('learning.admin.analytics.description')}
                    actions={
                        <NativeSelect
                            aria-label={t('learning.admin.analytics.period')}
                            value={period}
                            onChange={(event) =>
                                router.get(
                                    analytics().url,
                                    { period: event.target.value },
                                    { preserveScroll: true, replace: true },
                                )
                            }
                            className="w-44"
                        >
                            {periods.map((option) => (
                                <option key={option} value={option}>
                                    {t(
                                        `learning.admin.analytics.periods.${option}`,
                                    )}
                                </option>
                            ))}
                        </NativeSelect>
                    }
                />

                <LateSection
                    name="learning-report"
                    shape={learningReportShape as Shape}
                    data="report"
                    className="space-y-4 sm:space-y-6"
                >
                    {report ? (
                        <>
                            <StatCardGrid>
                                <StatCard
                                    label={t(
                                        'learning.admin.analytics.totals.published',
                                    )}
                                    value={number(report.totals.published)}
                                    icon={PlaySquare}
                                />
                                <StatCard
                                    label={t(
                                        'learning.admin.analytics.totals.views',
                                    )}
                                    value={number(report.totals.views)}
                                    icon={Eye}
                                />
                                <StatCard
                                    label={t(
                                        'learning.admin.analytics.totals.viewers',
                                    )}
                                    value={number(report.totals.viewers)}
                                    icon={Users}
                                />
                                <StatCard
                                    label={t(
                                        'learning.admin.analytics.totals.average_watch',
                                    )}
                                    value={watch(
                                        report.totals.average_watch_seconds,
                                    )}
                                    icon={Clock}
                                />
                                <StatCard
                                    label={t(
                                        'learning.admin.analytics.totals.completion',
                                    )}
                                    value={report.totals.completion_rate}
                                    icon={CheckCircle2}
                                    tone="success"
                                />
                                <StatCard
                                    label={t(
                                        'learning.admin.analytics.totals.learners',
                                    )}
                                    value={number(report.totals.learners)}
                                    icon={GraduationCap}
                                />
                            </StatCardGrid>

                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-6">
                                <SectionCard
                                    title={t(
                                        'learning.admin.analytics.top_videos',
                                    )}
                                >
                                    <SimpleList
                                        ranked
                                        empty={t(
                                            'learning.admin.analytics.empty',
                                        )}
                                        rows={report.top_videos.map((row) => ({
                                            key: row.id,
                                            primary: row.title,
                                            secondary: `${t('learning.admin.analytics.columns.viewers')}: ${number(row.viewers)} · ${t('learning.admin.analytics.columns.average')}: ${watch(row.average_watch_seconds)}`,
                                            value: `${number(row.views)} ${t('learning.admin.analytics.columns.views')}`,
                                            extra: `${t('learning.admin.analytics.columns.completion')}: ${row.completion_rate}`,
                                        }))}
                                    />
                                </SectionCard>

                                <SectionCard
                                    title={t(
                                        'learning.admin.analytics.categories',
                                    )}
                                >
                                    <SimpleList
                                        empty={t(
                                            'learning.admin.analytics.empty',
                                        )}
                                        rows={report.categories.map((row) => ({
                                            key: row.id,
                                            primary: row.name,
                                            secondary: `${t('learning.admin.analytics.columns.videos')}: ${number(row.videos)} · ${t('learning.admin.analytics.columns.started')}: ${number(row.started)}`,
                                            value: `${number(row.views)} ${t('learning.admin.analytics.columns.views')}`,
                                            extra: `${t('learning.admin.analytics.columns.completion')}: ${row.completion_rate}`,
                                        }))}
                                    />
                                </SectionCard>
                            </div>

                            <SectionCard
                                title={t('learning.admin.analytics.partners')}
                            >
                                <PagedList
                                    items={report.partners.map(
                                        (row, position) => ({
                                            key: `${row.number ?? row.name}-${position}`,
                                            primary: row.number
                                                ? `${row.name} (${row.number})`
                                                : row.name,
                                            secondary: `${t('learning.admin.analytics.columns.people')}: ${number(row.people)} · ${t('learning.admin.analytics.columns.started')}: ${number(row.started)} · ${t('learning.admin.analytics.columns.completed')}: ${number(row.completed)}`,
                                            value: watch(row.watched_seconds),
                                            extra: `${t('learning.admin.analytics.columns.last_active')}: ${timeAgo(row.last_active, locale)}`,
                                        }),
                                    )}
                                    pageKey="partners_page"
                                    bleed
                                >
                                    {(rows) => (
                                        <SimpleList
                                            empty={t(
                                                'learning.admin.analytics.empty',
                                            )}
                                            rows={rows}
                                        />
                                    )}
                                </PagedList>
                            </SectionCard>
                        </>
                    ) : null}
                </LateSection>
            </PageContainer>
        </>
    );
}

LearningAnalytics.layout = {
    breadcrumbs: [{ title: 'nav.learning_analytics', href: analytics() }],
};
