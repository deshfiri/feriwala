import { Head } from '@inertiajs/react';
import {
    AlertTriangle,
    Banknote,
    Boxes,
    ClipboardList,
    Clock,
    Globe,
    Layers,
    LifeBuoy,
    Package,
    PackageSearch,
    PackageX,
    ReceiptText,
    RefreshCw,
    Repeat2,
    ShieldCheck,
    Store,
    TimerOff,
    Undo2,
    UserCheck,
    UserX,
    Wallet,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import AreaExplorer, {
    type Areas,
} from '@/components/admin-dashboard/area-explorer';
import AreaTrend from '@/components/charts/area-trend';
import { Change, Figure } from '@/components/dashboard/figure';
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
import Queues from '@/components/dashboard/queues';
import Segments from '@/components/dashboard/segments';
import Sparkline from '@/components/dashboard/sparkline';
import TodayStrip, { type TodayCell } from '@/components/dashboard/today-strip';
import DashboardToolbar from '@/components/dashboard/toolbar';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import LateSection from '@/components/skeleton/late-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { dashboard } from '@/routes/admin';
import { index as accounts } from '@/routes/admin/accounts';
import { index as orders } from '@/routes/admin/orders';
import { index as payments } from '@/routes/admin/payments';
import adminAreasShape from '@/skeletons/admin-areas.json';
import adminDetailShape from '@/skeletons/admin-detail.json';
import adminListsShape from '@/skeletons/admin-lists.json';
import adminPerformanceShape from '@/skeletons/admin-performance.json';
import adminPerformanceComparedShape from '@/skeletons/admin-performance-compared.json';
import adminTodayShape from '@/skeletons/admin-today.json';
import type {
    AdminDashboardCard,
    ChartSeries,
    DashboardGreeting,
} from '@/types';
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

type TodayData = Loaded<{
    sales?: MetricValue;
    orders?: MetricValue;
    gross_profit?: MetricValue;
    month?: MetricValue;
}>;

type RevenueData = Loaded<{
    total?: MetricValue;
    pieces?: (MetricValue & {
        key: string;
        label: string;
        share: string | null;
    })[];
}>;

type ListsData = Loaded<{
    top_partners?: {
        id: string;
        name: string;
        orders: number;
        gmv: string;
        bar: string | null;
    }[];
    best_sellers?: ProductLeader[];
    recent_orders?: RecentOrder[];
    recent_payments?: {
        reference: string;
        partner: string | null;
        purpose: string;
        status_label: string;
        status_tone: StatusTone;
        gateway: string | null;
        amount: string;
        at: string;
    }[];
}>;

type Props = {
    greeting: DashboardGreeting;
    attention: number;
    cards: AdminDashboardCard[];
    /** Null when this viewer holds no permission the trend would be shown under. */
    trend: ChartSeries[] | null;
    /** Whether sales or orders over time will come: theirs is the chart then. */
    hasPerformance: boolean;
    filters: DashboardFilterState;
    filterOptions: { partners: DashboardOption[]; websites: DashboardOption[] };
    /** The rest comes after the page: undefined until each part lands. */
    today?: TodayData;
    performance?: PerformanceData;
    revenue?: RevenueData;
    stages?: StagesData;
    insights?: InsightsData;
    panels?: Areas;
    lists?: ListsData;
};

const ICONS: Record<string, LucideIcon> = {
    kyc: ShieldCheck,
    activations: UserCheck,
    orders: Package,
    supplier_kyc: Store,
    supplier_listings: ClipboardList,
    supplier_listing_lots: Layers,
    supplier_stock: Boxes,
    account_withdrawals: Banknote,
    supplier_withdrawals: Wallet,
    returns: Undo2,
    exchanges: Repeat2,
    damages: PackageX,
    refunds: ReceiptText,
    website_requests: Globe,
    account_deletions: UserX,
    supplier_deletions: UserX,
    orders_processing: Clock,
    orders_stuck: TimerOff,
    low_stock: PackageSearch,
    reconciliation: AlertTriangle,
    failed_updates: RefreshCw,
    support_unassigned: LifeBuoy,
    failed_jobs: AlertTriangle,
};

/** Something gone wrong, rather than somebody waiting. */
const URGENT = [
    'orders_stuck',
    'reconciliation',
    'failed_updates',
    'failed_jobs',
];

/** How many days of arriving work the trend covers. */
const TREND_DAYS = 14;

/**
 * The Admin/Staff portal's home screen.
 *
 * It opens on this person's own work, then reads as every Banij dashboard does:
 * what happened today, how the chosen period is going, what that is made of, each
 * area of the platform, and what came in last. Every figure is computed and
 * written out on the server and sent only to someone allowed to see it, and each
 * part loads on its own, so a slow or failing one never holds up the rest.
 */
export default function AdminDashboard({
    greeting,
    attention,
    cards,
    trend,
    hasPerformance,
    filters,
    filterOptions,
    today,
    performance,
    revenue,
    stages,
    insights,
    panels,
    lists,
}: Props) {
    const { t, locale } = useTranslation();
    const arriving = trend?.find((series) => series.key === 'submissions');

    return (
        <>
            <Head title={t('dashboard.admin.title')} />

            <PageContainer>
                <PageHeader
                    title={t(`dashboard.greeting.${greeting.period}`, {
                        name: greeting.name,
                    })}
                    description={
                        attention > 0
                            ? t('dashboard.admin.hero.attention', {
                                  count: attention.toLocaleString(locale),
                              })
                            : t('dashboard.admin.hero.clear')
                    }
                />

                {cards.length > 0 && (
                    <Queues
                        title={t('dashboard.admin.queues.title')}
                        clearable
                        queues={cards.map((card) => ({
                            ...card,
                            icon: ICONS[card.key],
                            urgent: URGENT.includes(card.key),
                        }))}
                        aside={
                            hasPerformance &&
                            arriving && (
                                <span className="hidden items-center gap-2 md:flex">
                                    {t('dashboard.admin.queues.received', {
                                        days: TREND_DAYS,
                                    })}
                                    <Sparkline series={arriving} />
                                </span>
                            )
                        }
                    />
                )}

                {/* Somebody with neither sales nor orders sees the work arrive. */}
                {trend && !hasPerformance && (
                    <Panel
                        title={t('dashboard.admin.trend.title')}
                        description={t('dashboard.admin.trend.description', {
                            days: TREND_DAYS,
                        })}
                    >
                        <AreaTrend
                            series={trend}
                            height={240}
                            emptyMessage={t('dashboard.admin.trend.empty')}
                        />
                    </Panel>
                )}

                {hasPerformance && (
                    <LateSection
                        name="admin-today"
                        shape={adminTodayShape as Shape}
                        data="today"
                    >
                        <Today today={today} />
                    </LateSection>
                )}

                {(hasPerformance || filterOptions.partners.length > 0) && (
                    <DashboardToolbar
                        filters={filters}
                        partners={filterOptions.partners}
                        websites={filterOptions.websites}
                        url={dashboard().url}
                    />
                )}

                {hasPerformance && (
                    <>
                        {/* A line taller with a period before it, so each is a
                            look of its own. */}
                        <LateSection
                            {...(filters.previous_from
                                ? {
                                      name: 'admin-performance-compared',
                                      shape: adminPerformanceComparedShape as Shape,
                                  }
                                : {
                                      name: 'admin-performance',
                                      shape: adminPerformanceShape as Shape,
                                  })}
                            data="performance"
                        >
                            {performance?.error ? (
                                <LoadError only={['performance']} />
                            ) : (
                                performance && (
                                    <PerformanceCard
                                        performance={performance}
                                    />
                                )
                            )}
                        </LateSection>

                        <LateSection
                            name="admin-detail"
                            shape={adminDetailShape as Shape}
                            data="insights"
                        >
                            <DetailRow>
                                <PipelineCard stages={stages} />
                                <RevenueCard revenue={revenue} />
                                <InsightsCard insights={insights} />
                            </DetailRow>
                        </LateSection>
                    </>
                )}

                <LateSection
                    name="admin-areas"
                    shape={adminAreasShape as Shape}
                    data="panels"
                >
                    {panels && Object.keys(panels).length > 0 ? (
                        <AreaExplorer areas={panels} />
                    ) : null}
                </LateSection>

                <LateSection
                    name="admin-lists"
                    shape={adminListsShape as Shape}
                    data="lists"
                >
                    <Lists lists={lists} />
                </LateSection>
            </PageContainer>
        </>
    );
}

function Today({ today }: { today?: TodayData }) {
    const { t } = useTranslation();

    if (!today) {
        return null;
    }

    if (today.error) {
        return <LoadError only={['today']} />;
    }

    const cells: TodayCell[] = (
        ['sales', 'orders', 'gross_profit', 'month'] as const
    ).flatMap((key) => {
        const metric = today[key];

        return metric === undefined
            ? []
            : [
                  {
                      key,
                      label: t(`dashboard.admin.today.${key}`),
                      metric,
                      hint: t(
                          key === 'month'
                              ? 'dashboard.kit.last_month'
                              : 'dashboard.kit.yesterday',
                          { value: metric.previous ?? '' },
                      ),
                  },
              ];
    });

    return <TodayStrip cells={cells} />;
}

/** What Banij's gross profit is made of, piece by piece. */
function RevenueCard({ revenue }: { revenue?: RevenueData }) {
    const { t } = useTranslation();

    if (revenue?.error) {
        return <LoadError only={['revenue']} />;
    }

    if (!revenue?.pieces || !revenue.total) {
        return null;
    }

    const nothing = revenue.pieces.every((piece) => piece.share === null);

    return (
        <Panel
            title={t('dashboard.admin.revenue_mix.title')}
            description={t('dashboard.admin.revenue_mix.description')}
        >
            {nothing ? (
                <p className="text-muted-foreground text-sm">
                    {t('dashboard.admin.revenue_mix.empty')}
                </p>
            ) : (
                <>
                    <p className="mb-4 flex items-baseline gap-2">
                        <Figure
                            value={revenue.total.formatted}
                            className="text-lg font-semibold tracking-tight"
                        />
                        <Change change={revenue.total.change} />
                    </p>
                    <Segments
                        segments={revenue.pieces.map((piece, index) => ({
                            key: piece.key,
                            label: piece.label,
                            tone: (index + 1) as 1 | 2 | 3 | 4 | 5,
                            // As long in the bar as its part of the whole.
                            value: Number(piece.share ?? 0),
                            formatted: piece.formatted,
                            share: piece.share,
                        }))}
                    />
                </>
            )}
        </Panel>
    );
}

function Lists({ lists }: { lists?: ListsData }) {
    const { t } = useTranslation();
    const when = useWhen();

    if (!lists) {
        return null;
    }

    if (lists.error) {
        return <LoadError only={['lists']} />;
    }

    const panels = [
        lists.recent_orders && (
            <Panel
                key="recent_orders"
                title={t('dashboard.kit.recent.orders')}
                description={t('dashboard.kit.recent.orders_basis')}
                action={<ViewAll href={orders()} />}
            >
                <RecentList
                    empty={t('dashboard.kit.recent.empty')}
                    rows={lists.recent_orders.map((order) => ({
                        key: order.id,
                        title: order.reference,
                        note: `${order.partner} · ${when(order.placed_at)}`,
                        value: order.total,
                        status: order.stage,
                        tone: order.stage_tone,
                        href: order.href,
                    }))}
                />
            </Panel>
        ),
        lists.recent_payments && (
            <Panel
                key="recent_payments"
                title={t('dashboard.kit.recent.payments')}
                description={t('dashboard.kit.recent.orders_basis')}
                action={<ViewAll href={payments()} />}
            >
                <RecentList
                    empty={t('dashboard.kit.recent.empty')}
                    rows={lists.recent_payments.map((payment) => ({
                        key: payment.reference,
                        title: payment.purpose,
                        note: [
                            payment.partner,
                            payment.gateway,
                            when(payment.at),
                        ]
                            .filter(Boolean)
                            .join(' · '),
                        value: payment.amount,
                        status: payment.status_label,
                        tone: payment.status_tone,
                    }))}
                />
            </Panel>
        ),
        lists.top_partners && (
            <Panel
                key="top_partners"
                title={t('dashboard.admin.lists.top_partners')}
                description={t('dashboard.admin.lists.top_partners_basis')}
                action={<ViewAll href={accounts()} />}
            >
                <RankedList
                    empty={t('dashboard.kit.leaders.empty')}
                    rows={lists.top_partners.map((partner) => ({
                        key: partner.id,
                        name: partner.name,
                        value: partner.gmv,
                        extra: t('dashboard.admin.lists.orders_count', {
                            count: partner.orders,
                        }),
                        bar: partner.bar,
                    }))}
                />
            </Panel>
        ),
        lists.best_sellers && (
            <Panel
                key="best_sellers"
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
        ),
    ].filter(Boolean);

    return panels.length === 0 ? null : (
        <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-2">
            {panels}
        </div>
    );
}

AdminDashboard.layout = {
    breadcrumbs: [{ title: 'nav.dashboard', href: dashboard() }],
};
