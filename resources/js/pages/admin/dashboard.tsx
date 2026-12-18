import { Head, Link } from '@inertiajs/react';
import {
    AlertTriangle,
    Banknote,
    Boxes,
    CircleDollarSign,
    ClipboardList,
    Clock,
    Globe,
    HandCoins,
    Layers,
    LifeBuoy,
    Package,
    PackageSearch,
    PackageX,
    ReceiptText,
    RefreshCw,
    Repeat2,
    ShieldCheck,
    ShoppingCart,
    Store,
    TimerOff,
    TrendingUp,
    Undo2,
    UserCheck,
    UserX,
    Wallet,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import AreaPanels from '@/components/admin-dashboard/area-panels';
import DashboardFilterBar from '@/components/admin-dashboard/dashboard-filter-bar';
import MetricCard from '@/components/admin-dashboard/metric-card';
import TodayRow, { present } from '@/components/admin-dashboard/today-row';
import {
    DashboardSection,
    withComparison,
    SalesCharts,
    SimpleList,
} from '@/components/admin-dashboard/overview-blocks';
import AreaTrend from '@/components/charts/area-trend';
import RadialBreakdown from '@/components/charts/radial-breakdown';
import Panel from '@/components/dashboard/panel';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import LateSection from '@/components/skeleton/late-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import StatCard, {
    StatCardGrid,
    type StatCardTone,
} from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import { useTranslation } from '@/hooks/use-translation';
import { dashboard } from '@/routes/admin';
import type {
    AdminDashboardCard,
    ChartSeries,
    ChartSlice,
    DashboardGreeting,
} from '@/types';
import type {
    DashboardCharts,
    DashboardFilterState,
    DashboardKpis,
    DashboardLists,
    DashboardOption,
    DashboardPanels,
    DashboardToday,
    MetricValue,
} from '@/types/admin-dashboard';
import adminAreasShape from '@/skeletons/admin-areas.json';
import adminChartsShape from '@/skeletons/admin-charts.json';
import adminKpisShape from '@/skeletons/admin-kpis.json';
import adminKpisComparedShape from '@/skeletons/admin-kpis-compared.json';
import adminListsShape from '@/skeletons/admin-lists.json';
import adminTodayShape from '@/skeletons/admin-today.json';

type Props = {
    greeting: DashboardGreeting;
    attention: number;
    cards: AdminDashboardCard[];
    /** Null when this viewer holds no permission the trend would be shown under. */
    trend: ChartSeries[] | null;
    /** Whether the charts, when they come, bring a sales trend. */
    has_sales_trend: boolean;
    breakdown: ChartSlice[];
    /** Whether this viewer may see any of today's figures. */
    has_today: boolean;
    filters: DashboardFilterState;
    filterOptions: { partners: DashboardOption[]; websites: DashboardOption[] };
    generatedAt: string;
    /** Deferred: undefined until each follow-up request lands. */
    today?: DashboardToday;
    kpis?: DashboardKpis;
    charts?: DashboardCharts;
    panels?: DashboardPanels;
    lists?: DashboardLists;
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

const TONES: Record<string, StatCardTone> = {
    kyc: 'info',
    activations: 'success',
    orders: 'brand',
    supplier_kyc: 'warning',
    supplier_listings: 'neutral',
    supplier_listing_lots: 'neutral',
    supplier_stock: 'info',
    account_withdrawals: 'warning',
    supplier_withdrawals: 'warning',
    returns: 'info',
    exchanges: 'info',
    damages: 'warning',
    refunds: 'brand',
    website_requests: 'success',
    account_deletions: 'danger',
    supplier_deletions: 'danger',
    orders_processing: 'brand',
    orders_stuck: 'warning',
    low_stock: 'warning',
    reconciliation: 'danger',
    failed_updates: 'danger',
    support_unassigned: 'info',
    failed_jobs: 'danger',
};

const TREND_DAYS = 14;

/**
 * The Admin/Staff portal's home screen.
 *
 * The greeting and the Action Required queue are the work waiting on this
 * person, exactly as before. Below them sits the business overview: one set
 * of filters, the headline figures, the trends, each area's summary and the
 * recent activity — every figure computed and formatted on the server and
 * shown only to someone allowed to see it. Each overview block loads on its
 * own, so a slow or failing one never holds up the rest.
 */
export default function AdminDashboard({
    greeting,
    attention,
    cards,
    trend,
    has_sales_trend,
    breakdown,
    has_today,
    filters,
    filterOptions,
    today,
    kpis,
    charts,
    panels,
    lists,
}: Props) {
    const { t } = useTranslation();

    // The sales trend stands in for the plain one above it. The page knows from
    // the start whether it will, so the plain one is not drawn only to be taken
    // away when the charts come.
    const salesTrend = charts ? Boolean(charts.trend) : has_sales_trend;

    return (
        <>
            <Head title={t('dashboard.admin.title')} />

            <PageContainer>
                <section className="bg-card border-border rounded-xl border p-4 shadow-sm sm:p-6">
                    <h1 className="text-xl font-semibold tracking-tight text-balance sm:text-2xl">
                        {t(`dashboard.greeting.${greeting.period}`, {
                            name: greeting.name,
                        })}
                    </h1>
                    <p className="text-muted-foreground mt-1.5 text-sm text-balance">
                        {attention > 0
                            ? t('dashboard.admin.hero.attention', {
                                  count: attention,
                              })
                            : t('dashboard.admin.hero.clear')}
                    </p>
                </section>

                <DashboardSection title={t('dashboard.admin.action_required')}>
                    {cards.length === 0 ? (
                        <EmptyState description={t('dashboard.admin.empty')} />
                    ) : (
                        <>
                            <StatCardGrid className="md:grid-cols-3 lg:grid-cols-3 xl:grid-cols-4">
                                {cards.map((card) => (
                                    <Link
                                        key={card.key}
                                        href={card.href}
                                        className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                                    >
                                        <StatCard
                                            label={card.label}
                                            value={card.value}
                                            icon={ICONS[card.key]}
                                            tone={TONES[card.key]}
                                            className="hover:bg-accent/50 transition-colors"
                                        />
                                    </Link>
                                ))}
                            </StatCardGrid>

                            <div className="grid grid-cols-1 gap-4 md:gap-6 lg:grid-cols-3">
                                {trend && !salesTrend && (
                                    <Panel
                                        className="lg:col-span-2"
                                        title={t('dashboard.admin.trend.title')}
                                        description={t(
                                            'dashboard.admin.trend.description',
                                            { days: TREND_DAYS },
                                        )}
                                    >
                                        <AreaTrend
                                            series={trend}
                                            height={240}
                                            emptyMessage={t(
                                                'dashboard.admin.trend.empty',
                                            )}
                                        />
                                    </Panel>
                                )}

                                <Panel
                                    className={
                                        trend && !salesTrend
                                            ? undefined
                                            : 'lg:col-span-3'
                                    }
                                    title={t('dashboard.admin.breakdown.title')}
                                >
                                    <RadialBreakdown
                                        slices={breakdown}
                                        size={150}
                                        emptyMessage={t(
                                            'dashboard.admin.breakdown.empty',
                                        )}
                                    />
                                </Panel>
                            </div>
                        </>
                    )}
                </DashboardSection>

                {has_today && (
                    <DashboardSection
                        title={t('dashboard.admin.today.title')}
                        description={t('dashboard.admin.today.description')}
                    >
                        <LateSection
                            name="admin-today"
                            shape={adminTodayShape as Shape}
                            data="today"
                        >
                            <Today today={today} />
                        </LateSection>
                    </DashboardSection>
                )}

                <DashboardSection
                    title={t('dashboard.admin.overview')}
                    description={t('dashboard.admin.overview_description')}
                >
                    <DashboardFilterBar
                        filters={filters}
                        partners={filterOptions.partners}
                        websites={filterOptions.websites}
                    />

                    <LateSection
                        {...withComparison(
                            'admin-kpis',
                            {
                                plain: adminKpisShape,
                                compared: adminKpisComparedShape,
                            },
                            filters,
                        )}
                        data="kpis"
                    >
                        <Kpis kpis={kpis} />
                    </LateSection>

                    <LateSection
                        name="admin-charts"
                        shape={adminChartsShape as Shape}
                        data="charts"
                    >
                        <SalesCharts charts={charts} />
                    </LateSection>
                </DashboardSection>

                <LateSection
                    name="admin-areas"
                    shape={adminAreasShape as Shape}
                    data="panels"
                >
                    {panels && Object.keys(panels).length > 0 ? (
                        <DashboardSection
                            title={t('dashboard.admin.areas')}
                            description={t('dashboard.admin.areas_description')}
                        >
                            <AreaPanels panels={panels} />
                        </DashboardSection>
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

/** The overview's first four figures, for today so far. */
function Today({ today }: { today?: DashboardToday }) {
    const { t } = useTranslation();

    if (!today) {
        return null;
    }

    const label = (key: string) => t(`dashboard.admin.metrics.${key}`);

    return (
        <TodayRow
            error={today.error}
            cards={present([
                today.gmv_placed && {
                    key: 'gmv_placed',
                    label: label('gmv_placed'),
                    metric: today.gmv_placed,
                    icon: ShoppingCart,
                    tone: 'brand',
                },
                today.orders && {
                    key: 'orders',
                    label: label('orders'),
                    metric: today.orders,
                    icon: Package,
                    tone: 'info',
                },
                today.gmv_delivered && {
                    key: 'gmv_delivered',
                    label: label('gmv_delivered'),
                    metric: today.gmv_delivered,
                    icon: TrendingUp,
                    tone: 'success',
                },
                today.revenue && {
                    key: 'revenue',
                    label: label('revenue'),
                    metric: today.revenue,
                    icon: CircleDollarSign,
                    tone: 'brand',
                },
            ])}
        />
    );
}

type KpiCard = {
    key: string;
    metric: MetricValue;
    icon: LucideIcon;
    tone?: StatCardTone;
};

function Kpis({ kpis }: { kpis?: DashboardKpis }) {
    const { t } = useTranslation();

    if (!kpis) {
        return null;
    }

    if (kpis.error) {
        return (
            <Notice tone="danger">{t('dashboard.admin.widget_error')}</Notice>
        );
    }

    const pick = (items: (KpiCard | undefined | false)[]) =>
        items.filter(Boolean) as KpiCard[];

    // The four figures the business is run on, large.
    const primary = pick([
        kpis.gmv_placed && {
            key: 'gmv_placed',
            metric: kpis.gmv_placed,
            icon: ShoppingCart,
            tone: 'brand',
        },
        kpis.gmv_delivered && {
            key: 'gmv_delivered',
            metric: kpis.gmv_delivered,
            icon: TrendingUp,
            tone: 'success',
        },
        kpis.revenue && {
            key: 'revenue',
            metric: kpis.revenue.total,
            icon: CircleDollarSign,
            tone: 'brand',
        },
        kpis.orders && {
            key: 'orders',
            metric: kpis.orders,
            icon: Package,
            tone: 'info',
        },
    ]);

    // The money still in motion, laid out like the four above. Banij keeps a
    // gross profit and loss only: "Banij revenue" above is that gross figure,
    // so no net profit is shown.
    const secondary = pick([
        kpis.average_order && {
            key: 'average_order',
            metric: kpis.average_order,
            icon: ReceiptText,
        },
        kpis.wallet && {
            key: 'profit_holding',
            metric: kpis.wallet.profit_holding,
            icon: HandCoins,
            tone: 'warning',
        },
        kpis.wallet && {
            key: 'outstanding_deductions',
            metric: kpis.wallet.outstanding_deductions,
            icon: Wallet,
            tone: 'danger',
        },
    ]);

    if (primary.length === 0 && secondary.length === 0) {
        return null;
    }

    return (
        <div className="grid gap-4">
            {primary.length > 0 && (
                <StatCardGrid>
                    {primary.map((card) => (
                        <MetricCard
                            key={card.key}
                            label={t(`dashboard.admin.metrics.${card.key}`)}
                            metric={card.metric}
                            icon={card.icon}
                            tone={card.tone}
                        />
                    ))}
                </StatCardGrid>
            )}

            {secondary.length > 0 && (
                <StatCardGrid>
                    {secondary.map((card) => (
                        <MetricCard
                            key={card.key}
                            label={t(`dashboard.admin.metrics.${card.key}`)}
                            metric={card.metric}
                            icon={card.icon}
                            tone={card.tone}
                        />
                    ))}
                </StatCardGrid>
            )}

            {kpis.revenue && (
                <Panel
                    title={t('dashboard.admin.revenue.title')}
                    description={t('dashboard.admin.revenue.description')}
                >
                    <StatCardGrid className="lg:grid-cols-3 xl:grid-cols-5">
                        {kpis.revenue.pieces.map((piece) => (
                            <MetricCard
                                key={piece.key}
                                size="compact"
                                label={piece.label}
                                metric={piece}
                                className="bg-surface-subtle shadow-none"
                            />
                        ))}
                    </StatCardGrid>
                </Panel>
            )}
        </div>
    );
}

function Lists({ lists }: { lists?: DashboardLists }) {
    const { t, locale } = useTranslation();

    if (!lists) {
        return null;
    }

    if (lists.error) {
        return (
            <Notice tone="danger">{t('dashboard.admin.widget_error')}</Notice>
        );
    }

    const when = (iso: string) =>
        new Date(iso).toLocaleString(locale, {
            dateStyle: 'short',
            timeStyle: 'short',
        });

    const panels = [
        lists.top_partners && (
            <Panel
                key="top_partners"
                title={t('dashboard.admin.lists.top_partners')}
                description={t('dashboard.admin.lists.top_partners_basis')}
            >
                <SimpleList
                    ranked
                    empty={t('dashboard.admin.lists.empty')}
                    rows={lists.top_partners.map((row) => ({
                        key: row.id,
                        primary: row.name,
                        secondary: t('dashboard.admin.lists.orders_count', {
                            count: row.orders,
                        }),
                        value: row.gmv,
                    }))}
                />
            </Panel>
        ),
        lists.best_sellers && (
            <Panel
                key="best_sellers"
                title={t('dashboard.admin.lists.best_sellers')}
                description={t('dashboard.admin.lists.best_sellers_basis')}
            >
                <SimpleList
                    ranked
                    empty={t('dashboard.admin.lists.empty')}
                    rows={lists.best_sellers.map((row, index) => ({
                        key: `${row.sku ?? row.name}-${index}`,
                        primary: row.name,
                        secondary: row.sku ?? undefined,
                        value: t('dashboard.admin.lists.units', {
                            count: row.quantity,
                        }),
                        extra: row.sales,
                    }))}
                />
            </Panel>
        ),
        lists.recent_orders && (
            <Panel
                key="recent_orders"
                title={t('dashboard.admin.lists.recent_orders')}
            >
                <SimpleList
                    empty={t('dashboard.admin.lists.empty')}
                    rows={lists.recent_orders.map((row) => ({
                        key: row.id,
                        primary: row.reference,
                        mono: true,
                        href: row.href,
                        secondary: `${row.partner} · ${when(row.placed_at)}`,
                        value: row.total,
                        extra: row.stage,
                    }))}
                />
            </Panel>
        ),
        lists.recent_payments && (
            <Panel
                key="recent_payments"
                title={t('dashboard.admin.lists.recent_payments')}
            >
                <SimpleList
                    empty={t('dashboard.admin.lists.empty')}
                    rows={lists.recent_payments.map((row) => ({
                        key: row.reference,
                        primary: row.reference,
                        mono: true,
                        secondary: [
                            row.partner,
                            row.purpose,
                            row.gateway,
                            when(row.at),
                        ]
                            .filter(Boolean)
                            .join(' · '),
                        value: row.amount,
                        extra: row.status_label,
                    }))}
                />
            </Panel>
        ),
    ].filter(Boolean);

    if (panels.length === 0) {
        return null;
    }

    return (
        <DashboardSection title={t('dashboard.admin.activity')}>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 md:gap-6">
                {panels}
            </div>
        </DashboardSection>
    );
}

AdminDashboard.layout = {
    breadcrumbs: [{ title: 'nav.dashboard', href: dashboard() }],
};
