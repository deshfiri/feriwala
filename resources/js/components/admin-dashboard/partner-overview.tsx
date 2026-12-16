import {
    CircleDollarSign,
    Wallet,
    Package,
    ShoppingCart,
    type LucideIcon,
} from 'lucide-react';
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
    walletUsable,
    filters,
    websiteOptions,
    kpis,
    charts,
    lists,
}: {
    /** What the business could spend right now: the wallet page's own figure. */
    walletUsable: Money | null;
    filters: DashboardFilterState;
    websiteOptions: DashboardOption[];
    kpis?: PartnerKpis;
    charts?: DashboardCharts;
    lists?: PartnerLists;
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            <section
                className="grid min-w-0 grid-cols-1 gap-4"
                aria-label={t('dashboard.partner.overview')}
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
                    <Headline kpis={kpis} walletUsable={walletUsable} />
                </LateSection>

                <LateSection
                    name="partner-charts"
                    shape={partnerChartsShape as Shape}
                    data="charts"
                >
                    <SalesCharts charts={charts} />
                </LateSection>
            </section>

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
