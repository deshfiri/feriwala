import {
    CircleDollarSign,
    Globe,
    HandCoins,
    Package,
    ReceiptText,
    ShoppingCart,
    TrendingUp,
    Users,
    type LucideIcon,
} from 'lucide-react';
import DashboardFilterBar from '@/components/admin-dashboard/dashboard-filter-bar';
import MetricCard from '@/components/admin-dashboard/metric-card';
import TodayRow, { present } from '@/components/admin-dashboard/today-row';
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
import partnerTodayShape from '@/skeletons/partner-today.json';

export type PartnerKpis = {
    error?: boolean;
    sales_placed?: MetricValue;
    orders?: MetricValue;
    profit_released?: MetricValue;
    sales_delivered?: MetricValue;
    average_order?: MetricValue;
    profit_holding?: MetricValue;
    customers?: MetricValue;
    live_websites?: MetricValue;
};

/** Today so far, each figure against yesterday by this time. */
export type PartnerToday = {
    error?: boolean;
    sales_placed?: MetricValue;
    orders?: MetricValue;
    profit_released?: MetricValue;
    sales_delivered?: MetricValue;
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
    filters,
    websiteOptions,
    today,
    kpis,
    charts,
    lists,
}: {
    filters: DashboardFilterState;
    websiteOptions: DashboardOption[];
    today?: PartnerToday;
    kpis?: PartnerKpis;
    charts?: DashboardCharts;
    lists?: PartnerLists;
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            <DashboardSection
                title={t('dashboard.partner.today.title')}
                description={t('dashboard.partner.today.description')}
            >
                <LateSection
                    name="partner-today"
                    shape={partnerTodayShape as Shape}
                    data="today"
                >
                    <Today today={today} />
                </LateSection>
            </DashboardSection>

            <DashboardSection
                title={t('dashboard.partner.overview')}
                description={t('dashboard.partner.overview_description')}
            >
                <DashboardFilterBar
                    filters={filters}
                    partners={[]}
                    websites={websiteOptions}
                    url={dashboard().url}
                />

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
                    <Headline kpis={kpis} />
                </LateSection>

                <LateSection
                    name="partner-charts"
                    shape={partnerChartsShape as Shape}
                    data="charts"
                >
                    <SalesCharts charts={charts} />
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
                    <DashboardSection title={t('dashboard.partner.activity')}>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 md:gap-6">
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
            </LateSection>
        </>
    );
}

/** The four figures a partner checks first, for today so far. */
function Today({ today }: { today?: PartnerToday }) {
    const { t } = useTranslation();

    if (!today) {
        return null;
    }

    const label = (key: string) => t(`dashboard.partner.metrics.${key}`);

    return (
        <TodayRow
            error={today.error}
            cards={present([
                today.sales_placed && {
                    key: 'sales_placed',
                    label: label('sales_placed'),
                    metric: today.sales_placed,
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
                today.profit_released && {
                    key: 'profit_released',
                    label: label('profit_released'),
                    metric: today.profit_released,
                    icon: CircleDollarSign,
                    tone: 'success',
                },
                today.sales_delivered && {
                    key: 'sales_delivered',
                    label: label('sales_delivered'),
                    metric: today.sales_delivered,
                    icon: TrendingUp,
                    tone: 'success',
                },
            ])}
        />
    );
}

function Headline({ kpis }: { kpis?: PartnerKpis }) {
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

    // What sold in the period: placed, how many, delivered, and an order's size.
    const sales = pick([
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
    ]);

    // What it earned, what is still waiting to be paid, and the business
    // behind it. The wallet balance itself is behind "Check balance" at the
    // top, not here (2026-12-18).
    const business = pick([
        kpis.profit_released && {
            key: 'profit_released',
            metric: kpis.profit_released,
            icon: CircleDollarSign,
            tone: 'success',
        },
        kpis.profit_holding && {
            key: 'profit_holding',
            metric: kpis.profit_holding,
            icon: HandCoins,
            tone: 'warning',
        },
        kpis.customers && {
            key: 'customers',
            metric: kpis.customers,
            icon: Users,
            tone: 'info',
        },
        kpis.live_websites && {
            key: 'live_websites',
            metric: kpis.live_websites,
            icon: Globe,
            tone: 'success',
        },
    ]);

    return (
        <div className="grid gap-4">
            {[sales, business].map(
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
