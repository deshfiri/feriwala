import { Deferred, Head, Link } from '@inertiajs/react';
import {
    AlertTriangle,
    Banknote,
    BarChart3,
    Boxes,
    CircleDollarSign,
    ClipboardList,
    Clock,
    TimerOff,
    Globe,
    HandCoins,
    Layers,
    LifeBuoy,
    MonitorSmartphone,
    Package,
    PackageSearch,
    PackageX,
    ReceiptText,
    RefreshCw,
    Repeat2,
    ShieldCheck,
    ShoppingCart,
    TrendingUp,
    Truck,
    Undo2,
    UserCheck,
    Users,
    UserX,
    Wallet,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import AreaPanels from '@/components/admin-dashboard/area-panels';
import DashboardFilterBar from '@/components/admin-dashboard/dashboard-filter-bar';
import MetricCard from '@/components/admin-dashboard/metric-card';
import {
    DashboardSection,
    KpiSkeleton,
    PanelsSkeleton,
    SalesCharts,
    SimpleList,
} from '@/components/admin-dashboard/overview-blocks';
import AreaTrend from '@/components/charts/area-trend';
import RadialBreakdown from '@/components/charts/radial-breakdown';
import ChartSkeleton from '@/components/dashboard/chart-skeleton';
import Panel from '@/components/dashboard/panel';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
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
    MetricValue,
} from '@/types/admin-dashboard';

type Props = {
    greeting: DashboardGreeting;
    attention: number;
    cards: AdminDashboardCard[];
    /** Null when this viewer holds no permission the trend would be shown under. */
    trend: ChartSeries[] | null;
    breakdown: ChartSlice[];
    filters: DashboardFilterState;
    filterOptions: { partners: DashboardOption[]; websites: DashboardOption[] };
    generatedAt: string;
    /** Deferred: undefined until each follow-up request lands. */
    kpis?: DashboardKpis;
    charts?: DashboardCharts;
    panels?: DashboardPanels;
    lists?: DashboardLists;
};

const ICONS: Record<string, LucideIcon> = {
    kyc: ShieldCheck,
    activations: UserCheck,
    orders: Package,
    supplier_kyc: Truck,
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
    breakdown,
    filters,
    filterOptions,
    generatedAt,
    kpis,
    charts,
    panels,
    lists,
}: Props) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={t('dashboard.admin.title')} />

            <PageContainer>
                <section className="bg-card border-border rounded-xl border p-6 shadow-sm">
                    <h1 className="text-2xl font-semibold tracking-tight text-balance">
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
                            <StatCardGrid>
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

                            <div className="grid gap-4 md:gap-6 lg:grid-cols-3">
                                {trend && !charts?.trend && (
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
                                        trend && !charts?.trend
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

                <DashboardSection
                    title={t('dashboard.admin.overview')}
                    description={t('dashboard.admin.overview_description')}
                >
                    <DashboardFilterBar
                        filters={filters}
                        partners={filterOptions.partners}
                        websites={filterOptions.websites}
                    />

                    <Deferred data="kpis" fallback={<KpiSkeleton />}>
                        <Kpis kpis={kpis} />
                    </Deferred>

                    <Deferred
                        data="charts"
                        fallback={
                            <div className="grid gap-4 md:gap-6 lg:grid-cols-3">
                                <div className="lg:col-span-2">
                                    <ChartSkeleton height={300} />
                                </div>
                                <ChartSkeleton height={300} />
                            </div>
                        }
                    >
                        <SalesCharts charts={charts} />
                    </Deferred>
                </DashboardSection>

                <Deferred data="panels" fallback={<PanelsSkeleton />}>
                    {panels && Object.keys(panels).length > 0 ? (
                        <DashboardSection
                            title={t('dashboard.admin.areas')}
                            description={t('dashboard.admin.areas_description')}
                        >
                            <AreaPanels panels={panels} />
                        </DashboardSection>
                    ) : null}
                </Deferred>

                <Deferred
                    data="lists"
                    fallback={
                        <div className="grid gap-4 md:grid-cols-2 md:gap-6">
                            <ChartSkeleton height={220} />
                            <ChartSkeleton height={220} />
                        </div>
                    }
                >
                    <Lists lists={lists} />
                </Deferred>

                <p className="text-muted-foreground border-t pt-4 text-xs text-pretty">
                    {t('dashboard.admin.generated', {
                        at: new Date(generatedAt).toLocaleString(locale, {
                            dateStyle: 'medium',
                            timeStyle: 'short',
                        }),
                    })}{' '}
                    {t('dashboard.admin.basis')}
                </p>
            </PageContainer>
        </>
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

    // Everything else, compact.
    const secondary = pick([
        kpis.average_order && {
            key: 'average_order',
            metric: kpis.average_order,
            icon: ReceiptText,
        },
        kpis.active_partners && {
            key: 'active_partners',
            metric: kpis.active_partners,
            icon: Users,
            tone: 'success',
        },
        kpis.live_websites && {
            key: 'live_websites',
            metric: kpis.live_websites,
            icon: MonitorSmartphone,
            tone: 'info',
        },
        kpis.customer_accounts && {
            key: 'customer_accounts',
            metric: kpis.customer_accounts,
            icon: UserCheck,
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
        kpis.net_profit && {
            key: 'net_profit',
            metric: kpis.net_profit,
            icon: BarChart3,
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
                <StatCardGrid className="lg:grid-cols-4 xl:grid-cols-7">
                    {secondary.map((card) => (
                        <MetricCard
                            key={card.key}
                            size="compact"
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
                    <StatCardGrid className="lg:grid-cols-5">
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
            <div className="grid gap-4 md:grid-cols-2 md:gap-6">{panels}</div>
        </DashboardSection>
    );
}

AdminDashboard.layout = {
    breadcrumbs: [{ title: 'nav.dashboard', href: dashboard() }],
};
