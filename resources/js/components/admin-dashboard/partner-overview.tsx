import {
    Banknote,
    Boxes,
    CircleTaka,
    ClipboardList,
    Coins,
    HandCoins,
    Hourglass,
    PackageCheck,
    PackageSend,
    ReceiptText,
    ShoppingCart,
    TrendingUp,
    type LucideIcon,
} from '@/components/icons';
import DashboardFilterBar from '@/components/admin-dashboard/dashboard-filter-bar';
import MetricCard from '@/components/admin-dashboard/metric-card';
import {
    DashboardSection,
    withComparison,
    SalesCharts,
    SimpleList,
} from '@/components/admin-dashboard/overview-blocks';
import Panel from '@/components/dashboard/panel';
import Notice from '@/components/notice';
import LateSection from '@/components/skeleton/late-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import { StatCardGrid, type StatCardTone } from '@/components/stat-card';
import { useTranslation } from '@/hooks/use-translation';
import { dashboard } from '@/routes';
import type {
    DashboardCharts,
    DashboardFilterState,
    DashboardOption,
    MetricValue,
} from '@/types/admin-dashboard';
import partnerChartsShape from '@/skeletons/partner-charts.json';
import partnerKpisShape from '@/skeletons/partner-kpis.json';
import partnerKpisComparedShape from '@/skeletons/partner-kpis-compared.json';
import partnerListsShape from '@/skeletons/partner-lists.json';

export type PartnerKpis = {
    error?: boolean;
    sales_placed?: MetricValue;
    orders?: MetricValue;
    profit_released?: MetricValue;
    sales_delivered?: MetricValue;
    average_order?: MetricValue;
    profit_holding?: MetricValue;
    profit_per_order?: MetricValue;
    withdrawals_paid?: MetricValue;
    // A wholesale-only package's own buying (D136).
    purchases_placed?: MetricValue;
    purchases_delivered?: MetricValue;
    units_bought?: MetricValue;
    in_progress?: MetricValue;
    on_the_way?: MetricValue;
    delivered_orders?: MetricValue;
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

type Card = {
    key: string;
    metric: MetricValue;
    icon: LucideIcon;
    tone?: StatCardTone;
};

/**
 * A partner's whole business at a glance, built from the same blocks as
 * Banij's own dashboard: the filters, the headline figures, the sales trend
 * and stages, and what is selling and what came in. The server scopes every
 * figure to this business and leaves out what this person may not see. (The
 * area-by-area panels were taken off, decided 2026-12-15.)
 */
export default function PartnerOverview({
    kind = 'sales',
    filters,
    websiteOptions,
    kpis,
    charts,
    lists,
}: {
    /** Sales and profit, or a wholesale-only package's buying (D136). */
    kind?: 'sales' | 'wholesale';
    filters: DashboardFilterState;
    websiteOptions: DashboardOption[];
    kpis?: PartnerKpis;
    charts?: DashboardCharts;
    lists?: PartnerLists;
}) {
    const { t, locale } = useTranslation();
    const buying = kind === 'wholesale';

    return (
        <>
            <DashboardSection
                title={t('dashboard.partner.overview')}
                actions={
                    <DashboardFilterBar
                        filters={filters}
                        partners={[]}
                        websites={websiteOptions}
                        url={dashboard().url}
                    />
                }
            >
                <LateSection
                    {...withComparison(
                        'partner-kpis',
                        {
                            plain: partnerKpisShape,
                            compared: partnerKpisComparedShape,
                        },
                        filters,
                    )}
                    data="kpis"
                >
                    <Headline kpis={kpis} buying={buying} />
                </LateSection>

                <LateSection
                    name="partner-charts"
                    shape={partnerChartsShape as Shape}
                    data="charts"
                >
                    <SalesCharts charts={charts} buying={buying} />
                </LateSection>
            </DashboardSection>

            <LateSection
                name="partner-lists"
                shape={partnerListsShape as Shape}
                data="lists"
            >
                {lists &&
                !lists.error &&
                (lists.best_sellers || lists.recent_orders) ? (
                    <DashboardSection
                        title={t(
                            buying
                                ? 'dashboard.partner.wholesale.activity'
                                : 'dashboard.partner.activity',
                        )}
                    >
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 md:gap-6">
                            {lists.best_sellers && (
                                <Panel
                                    title={t(
                                        buying
                                            ? 'dashboard.partner.wholesale.most_bought'
                                            : 'dashboard.admin.lists.best_sellers',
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
                                        buying
                                            ? 'dashboard.partner.wholesale.recent_orders'
                                            : 'dashboard.admin.lists.recent_orders',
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
            </LateSection>
        </>
    );
}

function Headline({ kpis, buying }: { kpis?: PartnerKpis; buying: boolean }) {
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

    // A wholesale-only package (D136): the same two rows of four, from what
    // it bought: how much, how many orders, what arrived, what an order is
    // worth; then units, and where its orders stand.
    if (buying) {
        return (
            <Rows
                rows={[
                    pick([
                        kpis.purchases_placed && {
                            key: 'purchases_placed',
                            metric: kpis.purchases_placed,
                            icon: ShoppingCart,
                            tone: 'brand',
                        },
                        kpis.orders && {
                            key: 'orders',
                            metric: kpis.orders,
                            icon: ClipboardList,
                            tone: 'info',
                        },
                        kpis.purchases_delivered && {
                            key: 'purchases_delivered',
                            metric: kpis.purchases_delivered,
                            icon: TrendingUp,
                            tone: 'success',
                        },
                        kpis.average_order && {
                            key: 'average_order',
                            metric: kpis.average_order,
                            icon: ReceiptText,
                        },
                    ]),
                    pick([
                        kpis.units_bought && {
                            key: 'units_bought',
                            metric: kpis.units_bought,
                            icon: Boxes,
                        },
                        kpis.in_progress && {
                            key: 'in_progress',
                            metric: kpis.in_progress,
                            icon: Hourglass,
                            tone: 'warning',
                        },
                        kpis.on_the_way && {
                            key: 'on_the_way',
                            metric: kpis.on_the_way,
                            icon: PackageSend,
                            tone: 'info',
                        },
                        kpis.delivered_orders && {
                            key: 'delivered_orders',
                            metric: kpis.delivered_orders,
                            icon: PackageCheck,
                            tone: 'success',
                        },
                    ]),
                ]}
            />
        );
    }

    // The four a partner checks first, large: what sold, how many orders,
    // what is still waiting to be paid, and what was paid in.
    const cards = pick([
        kpis.sales_placed && {
            key: 'sales_placed',
            metric: kpis.sales_placed,
            icon: ShoppingCart,
            tone: 'brand',
        },
        kpis.orders && {
            key: 'orders',
            metric: kpis.orders,
            icon: ClipboardList,
            tone: 'info',
        },
        kpis.profit_holding && {
            key: 'profit_holding',
            metric: kpis.profit_holding,
            icon: HandCoins,
            tone: 'warning',
        },
        // Last, as the owner placed it (2026-12-18).
        kpis.profit_released && {
            key: 'profit_released',
            metric: kpis.profit_released,
            icon: CircleTaka,
            tone: 'success',
        },
    ]);

    // Under them, four more in the same cards: what was delivered, what an
    // order is worth and what it earns, and what was paid out (owner: "these
    // will always in that design").
    const more = pick([
        kpis.sales_delivered && {
            key: 'sales_delivered',
            metric: kpis.sales_delivered,
            icon: TrendingUp,
            tone: 'success',
        },
        kpis.average_order && {
            key: 'average_order',
            metric: kpis.average_order,
            icon: ReceiptText,
        },
        kpis.profit_per_order && {
            key: 'profit_per_order',
            metric: kpis.profit_per_order,
            icon: Coins,
            tone: 'success',
        },
        kpis.withdrawals_paid && {
            key: 'withdrawals_paid',
            metric: kpis.withdrawals_paid,
            icon: Banknote,
            tone: 'success',
        },
    ]);

    return <Rows rows={[cards, more]} />;
}

function Rows({ rows }: { rows: Card[][] }) {
    const { t } = useTranslation();

    return (
        <div className="grid gap-4">
            {rows.map(
                (row, index) =>
                    row.length > 0 && (
                        <StatCardGrid key={index}>
                            {row.map((card) => (
                                <MetricCard
                                    key={card.key}
                                    label={t(
                                        `dashboard.partner.metrics.${card.key}`,
                                    )}
                                    metric={card.metric}
                                    icon={card.icon}
                                    tone={card.tone}
                                />
                            ))}
                        </StatCardGrid>
                    ),
            )}
        </div>
    );
}
