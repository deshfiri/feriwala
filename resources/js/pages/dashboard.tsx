import { Head, Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { Figure } from '@/components/dashboard/figure';
import DetailRow from '@/components/dashboard/detail-row';
import InsightsCard from '@/components/dashboard/insights-card';
import {
    RankedList,
    RecentList,
    useWhen,
    ViewAll,
} from '@/components/dashboard/lists';
import LoadError from '@/components/dashboard/load-error';
import Panel from '@/components/dashboard/panel';
import PerformanceCard from '@/components/dashboard/performance-card';
import PipelineCard from '@/components/dashboard/pipeline-card';
import Segments from '@/components/dashboard/segments';
import TodayStrip, { type TodayCell } from '@/components/dashboard/today-strip';
import DashboardToolbar from '@/components/dashboard/toolbar';
import LearningDashboardSection from '@/components/learning/learning-dashboard-section';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import LateSection from '@/components/skeleton/late-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import BalancePill from '@/components/wallet/balance-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { dashboard } from '@/routes';
import { create as kycCreate } from '@/routes/kyc';
import { index as orders } from '@/routes/orders';
import { quickView, show as wallet } from '@/routes/wallet';
import partnerDetailShape from '@/skeletons/partner-detail.json';
import partnerListsShape from '@/skeletons/partner-lists.json';
import partnerPerformanceShape from '@/skeletons/partner-performance.json';
import partnerPerformanceComparedShape from '@/skeletons/partner-performance-compared.json';
import partnerTodayShape from '@/skeletons/partner-today.json';
import type { DashboardGreeting, DashboardStanding } from '@/types';
import type {
    DashboardFilterState,
    DashboardOption,
    InsightsData,
    Loaded,
    MetricValue,
    PerformanceData,
    ProductLeader,
    RecentOrder,
    StagesData,
} from '@/types/business-dashboard';
import type { LearningDashboard } from '@/types/learning';

type Part = MetricValue & { share: string | null };

type TodayData = Loaded<{
    sales?: MetricValue;
    orders?: MetricValue;
    month?: MetricValue;
    profit_on_its_way?: MetricValue & {
        orders: number;
        next_at: string | null;
    };
}>;

type ProfitData = Loaded<{
    orders: number;
    sales: Part;
    cost: Part;
    fees: Part;
    profit: Part;
    own_stock: MetricValue | null;
    credited: MetricValue;
    purchases: (MetricValue & { count: number }) | null;
}>;

type Props = {
    greeting: DashboardGreeting;
    standing: DashboardStanding;
    /** The wallet page's own "usable" figure; null when no wallet exists yet. */
    walletUsable: Money | null;
    /** Banij is waiting on this business's verification: asked again, or sent back. */
    kycRequest?: {
        kind: 'verify_again' | 'sent_back';
        deadline_at: string | null;
    } | null;
    filters: DashboardFilterState;
    websiteOptions: DashboardOption[];
    /** The rest comes after the page: undefined until each part lands. */
    today?: TodayData;
    performance?: PerformanceData;
    stages?: StagesData;
    profit?: ProfitData;
    insights?: InsightsData;
    lists?: Loaded<{
        best_sellers?: ProductLeader[];
        recent_orders?: RecentOrder[];
    }>;
    learning?: LearningDashboard;
};

/**
 * The ERP home screen (§33.3).
 *
 * Everything here has an activated business account: `business.activated` sends
 * an unactivated one to the stepper and platform staff to their own queues, so
 * there is no funnel and no admin panel on this page.
 *
 * It reads from the top: what happened today, how the chosen period is going,
 * what that is made of, and what came in last. Banij's own dashboard and a
 * Vendor's are put together the same way from the same parts. The server scopes
 * every figure to this business and leaves out what this person may not see.
 */
export default function Dashboard({
    greeting,
    standing,
    walletUsable,
    kycRequest = null,
    filters,
    websiteOptions,
    today,
    performance,
    stages,
    profit,
    insights,
    lists,
    learning,
}: Props) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={t('dashboard.title')} />

            <PageContainer>
                <PageHeader
                    title={
                        greeting.name === ''
                            ? t('dashboard.greeting.fallback')
                            : t(`dashboard.greeting.${greeting.period}`, {
                                  name: greeting.name,
                              })
                    }
                    description={
                        standing.needsAttention
                            ? t('dashboard.hero.needs_attention')
                            : t('dashboard.partner.subtitle')
                    }
                    meta={
                        standing.needsAttention ? (
                            <StatusPill
                                tone={standing.tone}
                                label={standing.label}
                            />
                        ) : undefined
                    }
                    actions={
                        standing.action ? (
                            <Button asChild size="sm">
                                <Link href={standing.action.href} prefetch>
                                    {standing.action.label}
                                    <ArrowRight aria-hidden="true" />
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />

                {/* The top bar holds this from `md` up; a phone's has no room. */}
                {walletUsable && (
                    <BalancePill
                        url={quickView.url()}
                        details={wallet()}
                        className="md:hidden"
                    />
                )}

                {/* Banij is waiting on their verification: said first, with the
                    way to it, not left for them to find under a menu. */}
                {kycRequest && (
                    <Notice
                        tone="warning"
                        title={
                            kycRequest.kind === 'verify_again'
                                ? t('kyc.submission.verify_again_title')
                                : t('kyc.submission.feedback_title')
                        }
                        action={
                            <Button asChild size="sm">
                                <Link href={kycCreate()}>
                                    {t('dashboard.kyc_request.open')}
                                    <ArrowRight aria-hidden="true" />
                                </Link>
                            </Button>
                        }
                        data-test="dashboard-kyc-request"
                    >
                        {kycRequest.deadline_at
                            ? t('kyc.submission.verify_again_due', {
                                  date: new Date(
                                      kycRequest.deadline_at,
                                  ).toLocaleDateString(locale, {
                                      dateStyle: 'medium',
                                  }),
                              })
                            : t('dashboard.kyc_request.help')}
                    </Notice>
                )}

                <LateSection
                    name="partner-today"
                    shape={partnerTodayShape as Shape}
                    data="today"
                >
                    <Today today={today} />
                </LateSection>

                <DashboardToolbar
                    filters={filters}
                    // One website leaves nothing to choose between.
                    websites={websiteOptions.length > 1 ? websiteOptions : []}
                    url={dashboard().url}
                />

                {/* A line taller with a period before it, so each is a look of its own. */}
                <LateSection
                    {...(filters.previous_from
                        ? {
                              name: 'partner-performance-compared',
                              shape: partnerPerformanceComparedShape as Shape,
                          }
                        : {
                              name: 'partner-performance',
                              shape: partnerPerformanceShape as Shape,
                          })}
                    data="performance"
                >
                    {performance?.error ? (
                        <LoadError only={['performance']} />
                    ) : (
                        performance && (
                            <PerformanceCard performance={performance} />
                        )
                    )}
                </LateSection>

                <LateSection
                    name="partner-detail"
                    shape={partnerDetailShape as Shape}
                    data="insights"
                >
                    <DetailRow>
                        <PipelineCard stages={stages} />
                        <ProfitCard profit={profit} />
                        <InsightsCard insights={insights} />
                    </DetailRow>
                </LateSection>

                <LateSection
                    name="partner-lists"
                    shape={partnerListsShape as Shape}
                    data="lists"
                >
                    <Lists lists={lists} />
                </LateSection>

                <LearningDashboardSection learning={learning} />
            </PageContainer>
        </>
    );
}

function Today({ today }: { today?: TodayData }) {
    const { t } = useTranslation();
    const when = useWhen();

    if (!today) {
        return null;
    }

    if (today.error) {
        return <LoadError only={['today']} />;
    }

    const coming = today.profit_on_its_way;
    const cells: (TodayCell | undefined | false)[] = [
        today.sales && {
            key: 'sales',
            label: t('dashboard.partner.today.sales'),
            metric: today.sales,
            hint: t('dashboard.kit.yesterday', {
                value: today.sales.previous ?? '',
            }),
        },
        today.orders && {
            key: 'orders',
            label: t('dashboard.partner.today.orders'),
            metric: today.orders,
            hint: t('dashboard.kit.yesterday', {
                value: today.orders.previous ?? '',
            }),
        },
        today.month && {
            key: 'month',
            label: t('dashboard.partner.today.month'),
            metric: today.month,
            hint: t('dashboard.kit.last_month', {
                value: today.month.previous ?? '',
            }),
        },
        coming && {
            key: 'profit_on_its_way',
            label: t('dashboard.partner.today.profit_on_its_way'),
            metric: coming,
            hint:
                coming.orders > 0 && coming.next_at
                    ? t('dashboard.partner.today.profit_on_its_way_hint', {
                          count: coming.orders,
                          when: when(coming.next_at),
                      })
                    : t('dashboard.partner.today.profit_on_its_way_none'),
        },
    ];

    return (
        <TodayStrip
            cells={cells.filter((cell) => Boolean(cell)) as TodayCell[]}
        />
    );
}

/** From what the delivered goods sold for to what was kept of it. */
function ProfitCard({ profit }: { profit?: ProfitData }) {
    const { t } = useTranslation();

    if (!profit) {
        return null;
    }

    if (profit.error) {
        return <LoadError only={['profit']} />;
    }

    // Money writes a loss as "৳-120.00"; its share carries the sign alone.
    const loss = profit.profit.share?.startsWith('-') ?? false;
    const beside = [
        { key: 'credited', metric: profit.credited },
        { key: 'own_stock', metric: profit.own_stock },
        { key: 'purchases', metric: profit.purchases },
    ].filter(
        (row): row is { key: string; metric: MetricValue } =>
            row.metric !== null,
    );

    return (
        <Panel
            title={t('dashboard.partner.profit.title')}
            description={t('dashboard.partner.profit.description', {
                count: profit.orders,
            })}
            contentClassName="flex flex-col"
        >
            {profit.orders === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('dashboard.partner.profit.empty')}
                </p>
            ) : (
                <>
                    <p className="mb-4 flex items-baseline justify-between gap-3 text-sm">
                        <span className="text-muted-foreground">
                            {t('dashboard.partner.profit.sales')}
                        </span>
                        <Figure
                            value={profit.sales.formatted}
                            className="text-lg font-semibold tracking-tight"
                        />
                    </p>
                    <Segments
                        segments={(
                            [
                                ['cost', 'neutral'],
                                ['fees', 'warning'],
                                ['profit', loss ? 'danger' : 'success'],
                            ] as const
                        ).map(([key, tone]) => ({
                            key,
                            tone,
                            label: t(`dashboard.partner.profit.${key}`),
                            // Its share is how long it is; below nothing it has no length.
                            value: Math.max(0, Number(profit[key].share ?? 0)),
                            formatted: profit[key].formatted,
                            share: profit[key].share,
                        }))}
                    />
                </>
            )}
            <dl className="mt-auto space-y-2 border-t pt-4 text-sm not-first:mt-4">
                {beside.map((row) => (
                    <div
                        key={row.key}
                        className="flex items-baseline justify-between gap-3"
                    >
                        <dt className="text-muted-foreground">
                            {t(`dashboard.partner.profit.${row.key}`)}
                        </dt>
                        <dd className="tabular font-medium">
                            {row.metric.formatted}
                        </dd>
                    </div>
                ))}
            </dl>
        </Panel>
    );
}

function Lists({ lists }: { lists: Props['lists'] }) {
    const { t } = useTranslation();
    const when = useWhen();

    if (lists?.error) {
        return <LoadError only={['lists']} />;
    }

    if (!lists?.best_sellers && !lists?.recent_orders) {
        return null;
    }

    return (
        <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-2">
            {lists.recent_orders && (
                <Panel
                    title={t('dashboard.kit.recent.orders')}
                    description={t('dashboard.kit.recent.orders_basis')}
                    action={<ViewAll href={orders()} />}
                >
                    <RecentList
                        empty={t('dashboard.kit.recent.empty')}
                        rows={lists.recent_orders.map((order) => ({
                            key: order.id,
                            title: order.reference,
                            note: `${t(`dashboard.kit.recent.${order.source ?? 'store'}`)} · ${when(order.placed_at)}`,
                            value: order.total,
                            status: order.stage,
                            tone: order.stage_tone,
                            href: order.href,
                        }))}
                    />
                </Panel>
            )}
            {lists.best_sellers && (
                <Panel
                    title={t('dashboard.kit.leaders.products')}
                    description={t('dashboard.kit.leaders.products_basis')}
                >
                    <RankedList
                        empty={t('dashboard.kit.leaders.empty')}
                        rows={lists.best_sellers.map((product, index) => ({
                            key: `${product.sku ?? product.name}-${index}`,
                            name: product.name,
                            note: product.sku,
                            value: t('dashboard.admin.lists.units', {
                                count: product.quantity,
                            }),
                            extra: product.sales,
                            bar: product.bar,
                        }))}
                    />
                </Panel>
            )}
        </div>
    );
}

Dashboard.layout = () => ({
    breadcrumbs: [
        {
            title: 'nav.dashboard',
            href: dashboard(),
        },
    ],
});
