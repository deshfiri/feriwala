import { Deferred } from '@inertiajs/react';
import {
    CircleDollarSign,
    Wallet,
    Package,
    ShoppingCart,
    type LucideIcon,
} from 'lucide-react';
import AreaPanels, { type Row } from '@/components/admin-dashboard/area-panels';
import DashboardFilterBar from '@/components/admin-dashboard/dashboard-filter-bar';
import MetricCard from '@/components/admin-dashboard/metric-card';
import {
    DashboardSection,
    KpiSkeleton,
    PanelsSkeleton,
    SalesCharts,
    SimpleList,
} from '@/components/admin-dashboard/overview-blocks';
import ChartSkeleton from '@/components/dashboard/chart-skeleton';
import Panel from '@/components/dashboard/panel';
import Notice from '@/components/notice';
import StatCard, {
    StatCardGrid,
    type StatCardTone,
} from '@/components/stat-card';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { dashboard } from '@/routes';
import type {
    DashboardCharts,
    DashboardFilterState,
    DashboardOption,
    DashboardPanels,
    MetricValue,
} from '@/types/admin-dashboard';

export type PartnerKpis = {
    error?: boolean;
    sales_placed?: MetricValue;
    orders?: MetricValue;
    profit_released?: MetricValue;
};

export type PartnerLists = {
    error?: boolean;
    best_sellers?: {
        name: string;
        sku: string | null;
        quantity: number;
        sales: string;
    }[];
    recent_orders?: {
        id: string;
        reference: string;
        stage: string;
        total: string;
        placed_at: string;
        href: string;
    }[];
};

/** Which figures each area of a partner's own business shows. */
const PARTNER_LAYOUT: Record<string, Row[]> = {
    sources: [
        { field: 'store', period: true },
        { field: 'wholesale', period: true },
    ],
    wallets: [
        { field: 'balance' },
        { field: 'profit_holding' },
        { field: 'outstanding_deductions' },
        { field: 'withdrawals_open' },
    ],
    websites: [
        { field: 'live' },
        { field: 'connection_problems' },
        { field: 'domains_expiring' },
    ],
    customers: [
        { field: 'registered' },
        { field: 'new_registered', period: true },
    ],
    support: [{ field: 'open' }, { field: 'awaiting_reply' }],
};

type Card = {
    key: string;
    metric: MetricValue;
    icon: LucideIcon;
    tone?: StatCardTone;
};

/**
 * A partner's whole business at a glance, built from the same blocks as
 * Banij's own dashboard: the filters, the headline figures, the sales trend
 * and stages, each area, and what is selling and what came in. The server
 * scopes every figure to this business and leaves out what this person may
 * not see.
 */
export default function PartnerOverview({
    walletUsable,
    filters,
    websiteOptions,
    kpis,
    charts,
    panels,
    lists,
}: {
    /** What the business could spend right now: the wallet page's own figure. */
    walletUsable: Money | null;
    filters: DashboardFilterState;
    websiteOptions: DashboardOption[];
    kpis?: PartnerKpis;
    charts?: DashboardCharts;
    panels?: DashboardPanels;
    lists?: PartnerLists;
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            <section
                className="grid gap-4"
                aria-label={t('dashboard.partner.overview')}
            >
                <DashboardFilterBar
                    filters={filters}
                    partners={[]}
                    websites={websiteOptions}
                    url={dashboard().url}
                />

                <Deferred data="kpis" fallback={<KpiSkeleton />}>
                    <Headline kpis={kpis} walletUsable={walletUsable} />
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
            </section>

            <Deferred data="panels" fallback={<PanelsSkeleton />}>
                {panels && Object.keys(panels).length > 0 ? (
                    <DashboardSection
                        title={t('dashboard.partner.areas')}
                        description={t('dashboard.admin.areas_description')}
                    >
                        <AreaPanels
                            panels={panels}
                            layout={PARTNER_LAYOUT}
                            labels="dashboard.partner.panels"
                        />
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
                {lists &&
                !lists.error &&
                (lists.best_sellers || lists.recent_orders) ? (
                    <DashboardSection title={t('dashboard.partner.activity')}>
                        <div className="grid gap-4 md:grid-cols-2 md:gap-6">
                            {lists.best_sellers && (
                                <Panel
                                    title={t(
                                        'dashboard.admin.lists.best_sellers',
                                    )}
                                    description={t(
                                        'dashboard.admin.lists.best_sellers_basis',
                                    )}
                                >
                                    <SimpleList
                                        ranked
                                        empty={t('dashboard.admin.lists.empty')}
                                        rows={lists.best_sellers.map(
                                            (row, index) => ({
                                                key: `${row.sku ?? row.name}-${index}`,
                                                primary: row.name,
                                                secondary: row.sku ?? undefined,
                                                value: t(
                                                    'dashboard.admin.lists.units',
                                                    {
                                                        count: row.quantity,
                                                    },
                                                ),
                                                extra: row.sales,
                                            }),
                                        )}
                                    />
                                </Panel>
                            )}
                            {lists.recent_orders && (
                                <Panel
                                    title={t(
                                        'dashboard.admin.lists.recent_orders',
                                    )}
                                >
                                    <SimpleList
                                        empty={t('dashboard.admin.lists.empty')}
                                        rows={lists.recent_orders.map(
                                            (row) => ({
                                                key: row.id,
                                                primary: row.reference,
                                                mono: true,
                                                href: row.href,
                                                secondary: new Date(
                                                    row.placed_at,
                                                ).toLocaleString(locale, {
                                                    dateStyle: 'short',
                                                    timeStyle: 'short',
                                                }),
                                                value: row.total,
                                                extra: row.stage,
                                            }),
                                        )}
                                    />
                                </Panel>
                            )}
                        </div>
                    </DashboardSection>
                ) : lists?.error ? (
                    <Notice tone="danger">
                        {t('dashboard.admin.widget_error')}
                    </Notice>
                ) : null}
            </Deferred>
        </>
    );
}

function Headline({
    kpis,
    walletUsable,
}: {
    kpis?: PartnerKpis;
    walletUsable: Money | null;
}) {
    const { t } = useTranslation();

    if (!kpis) {
        return null;
    }

    if (kpis.error) {
        return (
            <Notice tone="danger">{t('dashboard.admin.widget_error')}</Notice>
        );
    }

    const pick = (items: (Card | undefined | false)[]) =>
        items.filter(Boolean) as Card[];

    // The four figures a partner checks first; everything else is a click away.
    const primary = pick([
        kpis.sales_placed && {
            key: 'sales_placed',
            metric: kpis.sales_placed,
            icon: ShoppingCart,
            tone: 'brand',
        },
        kpis.orders && {
            key: 'orders',
            metric: kpis.orders,
            icon: Package,
            tone: 'info',
        },
        kpis.profit_released && {
            key: 'profit_released',
            metric: kpis.profit_released,
            icon: CircleDollarSign,
            tone: 'success',
        },
    ]);

    return (
        <StatCardGrid>
            {primary.map((card) => (
                <MetricCard
                    key={card.key}
                    label={t(`dashboard.partner.metrics.${card.key}`)}
                    metric={card.metric}
                    icon={card.icon}
                    tone={card.tone}
                />
            ))}
            {walletUsable && (
                <StatCard
                    label={t('dashboard.wallet.usable')}
                    // The server's formatted figure, as the cards beside it
                    // show theirs, so all four read at the same size.
                    value={walletUsable.formatted}
                    icon={Wallet}
                    tone="warning"
                />
            )}
        </StatCardGrid>
    );
}
