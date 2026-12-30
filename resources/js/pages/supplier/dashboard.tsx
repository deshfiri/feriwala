import {
    ArrowRight,
    BookMarked,
    Boxes,
    ClipboardCheck,
    ClipboardList,
    Hourglass,
    Inbox,
    PackageCheck,
    PackageOpen,
    ShoppingCart,
    Tag,
    Wallet,
} from '@/components/icons';
import { RestrictionSummary } from '@/components/restrictions/restricted-state';
import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import DashboardFilterBar from '@/components/admin-dashboard/dashboard-filter-bar';
import MetricCard from '@/components/admin-dashboard/metric-card';
import {
    DashboardSection,
    SimpleList,
    withComparison,
} from '@/components/admin-dashboard/overview-blocks';
import AreaTrend from '@/components/charts/area-trend';
import RadialBreakdown from '@/components/charts/radial-breakdown';
import Panel from '@/components/dashboard/panel';
import type { Shape } from '@/components/skeleton/section-skeleton';
import GreetingCard from '@/components/dashboard/greeting-card';
import LearningDashboardSection from '@/components/learning/learning-dashboard-section';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import LateSection from '@/components/skeleton/late-section';
import PageContainer from '@/components/page-container';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { DashboardGreeting } from '@/types';
import type { LearningDashboard } from '@/types/learning';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes/supplier';
import { index as fulfilment } from '@/routes/supplier/fulfilment';
import { create as kyc } from '@/routes/supplier/kyc';
import { index as listings } from '@/routes/supplier/listings';
import { index as offers } from '@/routes/supplier/offers';
import { index as payables } from '@/routes/supplier/payables';
import { index as stock } from '@/routes/supplier/stock';
import { mobile } from '@/routes/supplier/verification';
import { show as wallet } from '@/routes/supplier/wallet';
import type {
    DashboardFilterState,
    MetricValue,
} from '@/types/admin-dashboard';
import vendorSalesShape from '@/skeletons/vendor-sales.json';
import vendorSalesComparedShape from '@/skeletons/vendor-sales-compared.json';
import vendorChartsShape from '@/skeletons/vendor-charts.json';
import vendorListsShape from '@/skeletons/vendor-lists.json';
import type { ChartAxisTick, ChartSeries, ChartSlice } from '@/types/chart';
import { show as fulfilmentShow } from '@/routes/supplier/fulfilment';
import { transactions as walletTransactions } from '@/routes/supplier/wallet';

const TONES: Record<string, StatusTone> = {
    approved: 'success',
    rejected: 'danger',
    suspended: 'danger',
    closed: 'danger',
    correction_required: 'warning',
    under_review: 'info',
    awaiting_approval: 'info',
    kyc_pending: 'info',
    verification_pending: 'info',
    draft: 'neutral',
};

type Snapshot = {
    active_listings: number;
    pending_listings: number;
    active_offers: number;
    stock_available: number;
    withdrawals_pending: number;
    payables: {
        pending: Money;
        eligible: Money;
        settled: Money;
        earned: Money;
        withdrawn: Money;
    };
    wallet: {
        total: Money;
        available: Money;
        reserved: Money;
        recovery: Money;
        has_outstanding_recovery: boolean;
    } | null;
    /** Where the vendor's orders stand (D131). */
    orders: {
        new: number;
        in_progress: number;
        ready: number;
        awaiting_check: number;
    };
};

/** A Vendor's own sales over the chosen period, each against the one before. */
type Charts = {
    error?: boolean;
    trend?: {
        granularity: string;
        series: ChartSeries[];
        orders: ChartSeries[];
        ticks: ChartAxisTick[];
    };
    orders?: { total: number; slices: ChartSlice[] };
};

type Lists = {
    error?: boolean;
    best_sellers?: { name: string; quantity: number; amount: string }[];
    recent_orders?: {
        id: string;
        reference: string;
        product: string;
        quantity: number;
        status_label: string;
        status_tone: StatusTone;
    }[];
    transactions?: {
        id: string;
        reference: string;
        type_label: string;
        description: string | null;
        is_credit: boolean;
        amount: Money;
        created_at: string;
    }[];
};

type Sales = {
    error?: boolean;
    sales?: MetricValue;
    orders?: MetricValue;
    delivered?: MetricValue;
    earnings?: MetricValue;
};

export default function SupplierDashboard({
    greeting,
    status,
    statusLabel,
    isOperational,
    snapshot,
    filters,
    sales,
    charts,
    lists,
    learning,
}: {
    greeting: DashboardGreeting;
    status: string;
    statusLabel: string;
    isOperational: boolean;
    snapshot: Snapshot | null;
    /** Only for a Vendor open for business. */
    filters?: DashboardFilterState;
    /** Deferred: undefined until it lands. */
    sales?: Sales;
    /** Deferred: the period's trend and where the orders stand. */
    charts?: Charts;
    /** Deferred: best sellers, recent orders and wallet movements. */
    lists?: Lists;
    /** Deferred, once the account is open: the newest videos for vendors (D112). */
    learning?: LearningDashboard;
}) {
    const { t, locale } = useTranslation();

    const action = nextStep(status, t);

    return (
        <>
            <Head title={t('supplier.dashboard.title')} />

            <PageContainer>
                {/* Who this is and how the account stands, as on the Partner
                    dashboard: the status beside the greeting, and the one
                    thing to do about it when there is something to do. */}
                <GreetingCard
                    greeting={greeting}
                    subtitle={t(
                        isOperational
                            ? 'supplier.dashboard.subtitle'
                            : 'supplier.dashboard.subtitle_pending',
                    )}
                    aside={
                        <>
                            <StatusPill
                                tone={TONES[status] ?? 'neutral'}
                                label={statusLabel}
                            />
                            {action && (
                                <Button asChild size="sm">
                                    <Link href={action.href} prefetch>
                                        {action.label}
                                        <ArrowRight
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                {/* What staff have restricted, and until when (D137). */}
                <RestrictionSummary />

                {/* Until the account is open, what happens next is said first. */}
                {!isOperational && (
                    <Notice
                        tone={
                            status === 'correction_required'
                                ? 'warning'
                                : 'info'
                        }
                        title={t('supplier.dashboard.next_step')}
                        data-test="vendor-next-step"
                    >
                        {t(`supplier.dashboard.steps.${status}`)}
                    </Notice>
                )}

                {filters && (
                    <DashboardSection
                        title={t('dashboard.partner.overview')}
                        actions={
                            <DashboardFilterBar
                                filters={filters}
                                partners={[]}
                                websites={[]}
                                url={dashboard().url}
                            />
                        }
                    >
                        <LateSection
                            {...withComparison(
                                'vendor-sales',
                                {
                                    plain: vendorSalesShape,
                                    compared: vendorSalesComparedShape,
                                },
                                filters,
                            )}
                            data="sales"
                        >
                            <SalesCards sales={sales} />
                        </LateSection>

                        <LateSection
                            name="vendor-charts"
                            shape={vendorChartsShape as Shape}
                            data="charts"
                        >
                            <VendorCharts charts={charts} />
                        </LateSection>
                    </DashboardSection>
                )}

                {/* What happened lately, as the Partner dashboard's activity. */}
                {filters && (
                    <LateSection
                        name="vendor-lists"
                        shape={vendorListsShape as Shape}
                        data="lists"
                    >
                        {lists && !lists.error ? (
                            <DashboardSection
                                title={t('dashboard.partner.activity')}
                            >
                                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 md:gap-6">
                                    <Panel
                                        title={t(
                                            'dashboard.admin.lists.best_sellers',
                                        )}
                                        description={t(
                                            'supplier.dashboard.lists.best_sellers_basis',
                                        )}
                                    >
                                        <SimpleList
                                            ranked
                                            empty={t(
                                                'dashboard.admin.lists.empty',
                                            )}
                                            rows={(
                                                lists.best_sellers ?? []
                                            ).map((row, index) => ({
                                                key: `${row.name}-${index}`,
                                                primary: row.name,
                                                value: t(
                                                    'dashboard.admin.lists.units',
                                                    { count: row.quantity },
                                                ),
                                                extra: row.amount,
                                            }))}
                                        />
                                    </Panel>
                                    <Panel
                                        title={t(
                                            'supplier.dashboard.lists.recent_orders',
                                        )}
                                    >
                                        <SimpleList
                                            empty={t(
                                                'dashboard.admin.lists.empty',
                                            )}
                                            rows={(
                                                lists.recent_orders ?? []
                                            ).map((row) => ({
                                                key: row.id,
                                                primary: row.reference,
                                                mono: true,
                                                href: fulfilmentShow(row.id)
                                                    .url,
                                                secondary: `${row.product} × ${row.quantity.toLocaleString(locale)}`,
                                                value: row.status_label,
                                            }))}
                                        />
                                    </Panel>
                                </div>
                            </DashboardSection>
                        ) : lists?.error ? (
                            <Notice tone="danger">
                                {t('dashboard.admin.widget_error')}
                            </Notice>
                        ) : null}
                    </LateSection>
                )}

                {snapshot && (
                    <>
                        <DashboardSection title={t('nav.groups.orders')}>
                            <StatCardGrid>
                                {(
                                    [
                                        ['new', Inbox, 'warning'],
                                        ['in_progress', PackageOpen, 'info'],
                                        ['ready', PackageCheck, 'brand'],
                                        [
                                            'awaiting_check',
                                            ClipboardCheck,
                                            'neutral',
                                        ],
                                    ] as const
                                ).map(([key, icon, tone]) => (
                                    <FigureLink key={key} href={fulfilment()}>
                                        <StatCard
                                            label={t(
                                                `supplier.dashboard.orders.${key}`,
                                            )}
                                            value={snapshot.orders[key]}
                                            icon={icon}
                                            tone={tone}
                                            className={LINKED}
                                        />
                                    </FigureLink>
                                ))}
                            </StatCardGrid>
                        </DashboardSection>

                        <DashboardSection title={t('nav.groups.products')}>
                            <StatCardGrid>
                                <FigureLink href={offers()}>
                                    <StatCard
                                        label={t(
                                            'supplier.dashboard.snapshot.active_offers',
                                        )}
                                        value={snapshot.active_offers}
                                        icon={BookMarked}
                                        tone="info"
                                        className={LINKED}
                                    />
                                </FigureLink>
                                <FigureLink href={listings()}>
                                    <StatCard
                                        label={t(
                                            'supplier.dashboard.snapshot.active_listings',
                                        )}
                                        value={snapshot.active_listings}
                                        icon={Tag}
                                        tone="brand"
                                        className={LINKED}
                                    />
                                </FigureLink>
                                <FigureLink href={listings()}>
                                    <StatCard
                                        label={t(
                                            'supplier.dashboard.snapshot.awaiting_review',
                                        )}
                                        value={snapshot.pending_listings}
                                        icon={Hourglass}
                                        tone="warning"
                                        className={LINKED}
                                    />
                                </FigureLink>
                                <FigureLink href={stock()}>
                                    <StatCard
                                        label={t(
                                            'supplier.dashboard.snapshot.stock_available',
                                        )}
                                        value={snapshot.stock_available}
                                        icon={Boxes}
                                        tone="neutral"
                                        className={LINKED}
                                    />
                                </FigureLink>
                            </StatCardGrid>
                        </DashboardSection>

                        <DashboardSection title={t('nav.groups.finance')}>
                            <div className="grid grid-cols-1 gap-4 md:gap-6 lg:grid-cols-2">
                                <FigureLink href={wallet()}>
                                    <FiguresCard
                                        title={t(
                                            'supplier.dashboard.snapshot.wallet',
                                        )}
                                        empty={
                                            snapshot.wallet
                                                ? null
                                                : t(
                                                      'supplier.dashboard.snapshot.wallet_none',
                                                  )
                                        }
                                        figures={[
                                            ...(snapshot.wallet
                                                ? (
                                                      [
                                                          'available',
                                                          'reserved',
                                                          'recovery',
                                                      ] as const
                                                  ).map((key) => ({
                                                      key,
                                                      label: t(
                                                          `supplier.dashboard.snapshot.wallet_${key}`,
                                                      ),
                                                      value: (
                                                          <MoneyAmount
                                                              amount={
                                                                  snapshot
                                                                      .wallet![
                                                                      key
                                                                  ]
                                                              }
                                                          />
                                                      ),
                                                  }))
                                                : []),
                                            {
                                                key: 'withdrawals_pending',
                                                label: t(
                                                    'supplier.dashboard.snapshot.withdrawals_pending',
                                                ),
                                                value: snapshot.withdrawals_pending,
                                            },
                                        ]}
                                    />
                                </FigureLink>
                                <FigureLink href={payables()}>
                                    <FiguresCard
                                        title={t(
                                            'supplier.dashboard.snapshot.payables',
                                        )}
                                        figures={(
                                            [
                                                'pending',
                                                'settled',
                                                'earned',
                                                'withdrawn',
                                            ] as const
                                        ).map((key) => ({
                                            key,
                                            label: t(
                                                `supplier.dashboard.snapshot.payables_${key}`,
                                            ),
                                            value: (
                                                <MoneyAmount
                                                    amount={
                                                        snapshot.payables[key]
                                                    }
                                                />
                                            ),
                                        }))}
                                    />
                                </FigureLink>
                            </div>

                            {/* The newest movements in the wallet. */}
                            {lists && !lists.error && (
                                <Panel
                                    title={t(
                                        'supplier.dashboard.lists.transactions',
                                    )}
                                    action={
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            asChild
                                        >
                                            <Link href={walletTransactions()}>
                                                {t(
                                                    'supplier.wallet.view_all_transactions',
                                                )}
                                            </Link>
                                        </Button>
                                    }
                                >
                                    <SimpleList
                                        empty={t(
                                            'supplier.wallet.empty_activity',
                                        )}
                                        rows={(lists.transactions ?? []).map(
                                            (row) => ({
                                                key: row.id,
                                                primary: row.type_label,
                                                secondary: new Date(
                                                    row.created_at,
                                                ).toLocaleDateString(locale),
                                                value: `${row.is_credit ? '+' : '−'}${row.amount.formatted}`,
                                            }),
                                        )}
                                    />
                                </Panel>
                            )}
                        </DashboardSection>
                    </>
                )}

                {isOperational && (
                    <LearningDashboardSection learning={learning} />
                )}
            </PageContainer>
        </>
    );
}

/** How a figure that opens its page looks when pointed at. */
const LINKED = 'hover:bg-accent/50 transition-colors';

/** A figure, or a card of figures, that opens the page behind it. */
function FigureLink({
    href,
    children,
}: {
    href: { url: string; method: 'get' };
    children: ReactNode;
}) {
    return (
        <Link
            href={href}
            prefetch
            className="focus-visible:ring-ring block h-full rounded-xl focus-visible:ring-2 focus-visible:outline-none"
        >
            {children}
        </Link>
    );
}

/**
 * A titled card of a few figures, label then amount: the Payables panel's
 * look, which every money card here shares. On a phone each figure is a line,
 * label at the start and amount at the end, so a large amount never runs into
 * its neighbour.
 */
function FiguresCard({
    title,
    figures,
    empty = null,
}: {
    title: string;
    figures: { key: string; label: string; value: ReactNode }[];
    empty?: string | null;
}) {
    return (
        <SectionCard title={title} className={cn('h-full', LINKED)}>
            {empty ? (
                <p className="text-muted-foreground text-sm">{empty}</p>
            ) : (
                <dl
                    className={cn(
                        'grid grid-cols-1 gap-3 sm:gap-4',
                        figures.length > 3
                            ? 'sm:grid-cols-4'
                            : 'sm:grid-cols-3',
                    )}
                >
                    {figures.map((figure) => (
                        <div
                            key={figure.key}
                            className="flex items-baseline justify-between gap-3 sm:block"
                        >
                            <dt className="text-muted-foreground text-xs">
                                {figure.label}
                            </dt>
                            <dd className="tabular font-semibold sm:mt-1">
                                {figure.value}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}
        </SectionCard>
    );
}

/** The one thing to do while the account is not yet open, if there is one. */
function nextStep(
    status: string,
    t: (key: string) => string,
): { href: { url: string; method: 'get' }; label: string } | null {
    if (status === 'verification_pending') {
        return { href: mobile(), label: t('supplier.verification.title') };
    }

    if (
        [
            'kyc_pending',
            'correction_required',
            'under_review',
            'awaiting_approval',
            'rejected',
        ].includes(status)
    ) {
        return { href: kyc(), label: t('supplier.dashboard.open_kyc') };
    }

    return null;
}

SupplierDashboard.layout = {
    breadcrumbs: [{ title: 'supplier.nav.dashboard', href: dashboard() }],
};

/** Sales, orders, what was delivered, and what is left after COD fees. */
function SalesCards({ sales }: { sales?: Sales }) {
    const { t } = useTranslation();

    if (!sales) {
        return null;
    }

    if (sales.error) {
        return (
            <Notice tone="danger">{t('dashboard.admin.widget_error')}</Notice>
        );
    }

    const cards = [
        { key: 'sales', icon: ShoppingCart, tone: 'brand' },
        { key: 'orders', icon: ClipboardList, tone: 'info' },
        { key: 'delivered', icon: PackageCheck, tone: 'success' },
        { key: 'earnings', icon: Wallet, tone: 'success' },
    ] as const;

    return (
        <StatCardGrid>
            {cards.map((card) => {
                const metric = sales[card.key];

                return metric ? (
                    <MetricCard
                        key={card.key}
                        label={t(
                            `supplier.dashboard.sales.metrics.${card.key}`,
                        )}
                        metric={metric}
                        icon={card.icon}
                        tone={card.tone}
                    />
                ) : null;
            })}
        </StatCardGrid>
    );
}

/**
 * The period's trend, what came in and what was earned, beside where the
 * vendor's orders stand: the Partner dashboard's charts, with vendor figures.
 */
function VendorCharts({ charts }: { charts?: Charts }) {
    const { t } = useTranslation();

    if (!charts) {
        return null;
    }

    if (charts.error) {
        return (
            <Notice tone="danger">{t('dashboard.admin.widget_error')}</Notice>
        );
    }

    return (
        <div className="grid grid-cols-1 gap-4 md:gap-6 lg:grid-cols-3">
            {charts.trend && (
                <Panel
                    className="lg:col-span-2"
                    title={t('supplier.dashboard.charts.title')}
                    description={t(
                        `supplier.dashboard.charts.by_${charts.trend.granularity}`,
                    )}
                >
                    <AreaTrend
                        series={charts.trend.series}
                        ticks={charts.trend.ticks}
                        height={260}
                        emptyMessage={t('dashboard.admin.sales_trend.empty')}
                    />
                </Panel>
            )}
            {charts.orders && (
                <Panel
                    title={t('supplier.dashboard.charts.stages.title')}
                    description={t(
                        'supplier.dashboard.charts.stages.description',
                        {
                            count: charts.orders.total,
                        },
                    )}
                >
                    <RadialBreakdown
                        slices={charts.orders.slices}
                        size={150}
                        emptyMessage={t('dashboard.admin.stages.empty')}
                    />
                </Panel>
            )}
        </div>
    );
}
