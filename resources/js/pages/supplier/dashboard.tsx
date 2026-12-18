import { Head, Link } from '@inertiajs/react';
import { Boxes, ClipboardPen, PackageCheck, PauseCircle } from 'lucide-react';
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
import Queues from '@/components/dashboard/queues';
import Segments from '@/components/dashboard/segments';
import TodayStrip, { type TodayCell } from '@/components/dashboard/today-strip';
import DashboardToolbar from '@/components/dashboard/toolbar';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import LateSection from '@/components/skeleton/late-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import BalancePill from '@/components/wallet/balance-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { dashboard } from '@/routes/supplier';
import { index as allocations } from '@/routes/supplier/allocations';
import { create as kyc } from '@/routes/supplier/kyc';
import { index as listings } from '@/routes/supplier/listings';
import { index as offers } from '@/routes/supplier/offers';
import { index as stock } from '@/routes/supplier/stock';
import { mobile } from '@/routes/supplier/verification';
import { quickView, show as wallet } from '@/routes/supplier/wallet';
import { index as withdrawals } from '@/routes/supplier/withdrawals';
import vendorDetailShape from '@/skeletons/vendor-detail.json';
import vendorListsShape from '@/skeletons/vendor-lists.json';
import vendorPerformanceShape from '@/skeletons/vendor-performance.json';
import vendorPerformanceComparedShape from '@/skeletons/vendor-performance-compared.json';
import vendorTodayShape from '@/skeletons/vendor-today.json';
import type {
    DashboardFilterState,
    InsightsData,
    Loaded,
    MetricValue,
    PerformanceData,
    ProductLeader,
    RecentOrder,
    Segment,
} from '@/types/business-dashboard';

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

const ATTENTION_ICONS = {
    confirm: PackageCheck,
    out_of_stock: Boxes,
    corrections: ClipboardPen,
    on_hold: PauseCircle,
};

type Snapshot = {
    active_listings: number;
    pending_listings: number;
    active_offers: number;
    stock_available: number;
    withdrawals_pending: number;
};

type TodayData = Loaded<{
    sales: MetricValue;
    orders: MetricValue;
    month: MetricValue;
    ready: MetricValue & { count: number };
}>;

type PayoutsData = Loaded<{
    stages: Segment[];
    total: number;
    paid: MetricValue;
    fees: MetricValue;
}>;

type Props = {
    status: string;
    statusLabel: string;
    isOperational: boolean;
    snapshot: Snapshot | null;
    /** Sent only to a vendor open for business. */
    attention?: {
        key: keyof typeof ATTENTION_ICONS;
        label: string;
        value: number;
        href: string;
    }[];
    filters?: DashboardFilterState;
    today?: TodayData;
    performance?: PerformanceData;
    payouts?: PayoutsData;
    insights?: InsightsData;
    lists?: Loaded<{
        best_sellers: ProductLeader[];
        recent_orders: RecentOrder[];
    }>;
};

/**
 * The Vendor portal's landing screen (D25, P13-1).
 *
 * Until the vendor is approved it says where the application stands and the one
 * thing to do about it. From then on it reads as every Banij dashboard does:
 * what needs them, what happened today, how the chosen period is going, where
 * their money is, and what came in last.
 */
export default function SupplierDashboard({
    status,
    statusLabel,
    isOperational,
    snapshot,
    attention = [],
    filters,
    today,
    performance,
    payouts,
    insights,
    lists,
}: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('supplier.dashboard.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.dashboard.title')}
                    description={
                        isOperational
                            ? t('supplier.dashboard.description')
                            : undefined
                    }
                />

                {!isOperational && (
                    <ApplicationCard
                        status={status}
                        statusLabel={statusLabel}
                    />
                )}

                {snapshot && filters && (
                    <>
                        {/* The top bar holds this from `md` up. */}
                        <BalancePill
                            url={quickView.url()}
                            details={wallet()}
                            className="md:hidden"
                        />

                        {attention.length > 0 && (
                            <Queues
                                title={t('supplier.dashboard.attention.title')}
                                queues={attention.map((one) => ({
                                    ...one,
                                    icon: ATTENTION_ICONS[one.key],
                                    urgent: one.key === 'out_of_stock',
                                }))}
                            />
                        )}

                        <LateSection
                            name="vendor-today"
                            shape={vendorTodayShape as Shape}
                            data="today"
                        >
                            <Today today={today} />
                        </LateSection>

                        <DashboardToolbar
                            filters={filters}
                            url={dashboard().url}
                        />

                        {/* A line taller with a period before it, so each is a
                            look of its own. */}
                        <LateSection
                            {...(filters.previous_from
                                ? {
                                      name: 'vendor-performance-compared',
                                      shape: vendorPerformanceComparedShape as Shape,
                                  }
                                : {
                                      name: 'vendor-performance',
                                      shape: vendorPerformanceShape as Shape,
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
                            name="vendor-detail"
                            shape={vendorDetailShape as Shape}
                            data="insights"
                        >
                            <DetailRow>
                                <PayoutsCard payouts={payouts} />
                                <CatalogueCard snapshot={snapshot} />
                                <InsightsCard insights={insights} />
                            </DetailRow>
                        </LateSection>

                        <LateSection
                            name="vendor-lists"
                            shape={vendorListsShape as Shape}
                            data="lists"
                        >
                            <Lists lists={lists} />
                        </LateSection>
                    </>
                )}
            </PageContainer>
        </>
    );
}

/** Where the application stands, and the one thing to do about it. */
function ApplicationCard({
    status,
    statusLabel,
}: {
    status: string;
    statusLabel: string;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard
            title={t('supplier.dashboard.status')}
            actions={
                <StatusPill
                    tone={TONES[status] ?? 'neutral'}
                    label={statusLabel}
                />
            }
        >
            <div className="space-y-4">
                <div>
                    <h3 className="text-sm font-semibold">
                        {t('supplier.dashboard.next_step')}
                    </h3>
                    <p className="text-muted-foreground mt-1 text-sm">
                        {t(`supplier.dashboard.steps.${status}`)}
                    </p>
                </div>

                {/* The next step is the full width of a phone. */}
                <div className="flex flex-col gap-2 empty:hidden sm:flex-row sm:flex-wrap">
                    {status === 'verification_pending' && (
                        <Button asChild>
                            <Link href={mobile()}>
                                {t('supplier.verification.title')}
                            </Link>
                        </Button>
                    )}
                    {[
                        'kyc_pending',
                        'correction_required',
                        'under_review',
                        'awaiting_approval',
                        'rejected',
                    ].includes(status) && (
                        <Button asChild>
                            <Link href={kyc()}>
                                {t('supplier.dashboard.open_kyc')}
                            </Link>
                        </Button>
                    )}
                </div>
            </div>
        </SectionCard>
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

    const cells: TodayCell[] = [
        ...(['sales', 'orders', 'month'] as const).map((key) => ({
            key,
            label: t(`supplier.dashboard.today.${key}`),
            metric: today[key],
            hint: t(
                key === 'month'
                    ? 'dashboard.kit.last_month'
                    : 'dashboard.kit.yesterday',
                { value: today[key].previous ?? '' },
            ),
        })),
        {
            key: 'ready',
            label: t('supplier.dashboard.today.ready'),
            metric: today.ready,
            hint:
                today.ready.count > 0
                    ? t('supplier.dashboard.today.ready_hint', {
                          count: today.ready.count,
                      })
                    : t('supplier.dashboard.today.ready_none'),
        },
    ];

    return <TodayStrip cells={cells} />;
}

/** Everything Banij owes the vendor, by how far along it is. */
function PayoutsCard({ payouts }: { payouts?: PayoutsData }) {
    const { t } = useTranslation();

    if (!payouts) {
        return null;
    }

    if (payouts.error) {
        return <LoadError only={['payouts']} />;
    }

    return (
        <Panel
            title={t('supplier.dashboard.payouts.title')}
            description={t('supplier.dashboard.payouts.description')}
            contentClassName="flex flex-col"
        >
            {payouts.total === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('supplier.dashboard.payouts.empty')}
                </p>
            ) : (
                <Segments segments={payouts.stages} />
            )}
            <dl className="mt-auto space-y-2 border-t pt-4 text-sm not-first:mt-4">
                {(['paid', 'fees'] as const).map((key) => (
                    <div
                        key={key}
                        className="flex items-baseline justify-between gap-3"
                    >
                        <dt className="text-muted-foreground">
                            {t(`supplier.dashboard.payouts.${key}`)}
                        </dt>
                        <dd className="tabular font-medium">
                            {payouts[key].formatted}
                        </dd>
                    </div>
                ))}
            </dl>
        </Panel>
    );
}

/** What the vendor has with Banij now, each line the way to its page. */
function CatalogueCard({ snapshot }: { snapshot: Snapshot }) {
    const { t, locale } = useTranslation();

    const rows = [
        {
            label: t('supplier.dashboard.snapshot.active_listings'),
            value: snapshot.active_listings,
            href: listings(),
        },
        {
            label: t('supplier.dashboard.catalogue.pending'),
            value: snapshot.pending_listings,
            href: listings(),
        },
        {
            label: t('supplier.dashboard.snapshot.active_offers'),
            value: snapshot.active_offers,
            href: offers(),
        },
        {
            label: t('supplier.dashboard.snapshot.stock_available'),
            value: snapshot.stock_available,
            href: stock(),
        },
        {
            label: t('supplier.dashboard.catalogue.withdrawals'),
            value: snapshot.withdrawals_pending,
            href: withdrawals(),
        },
    ];

    return (
        <Panel
            title={t('supplier.dashboard.catalogue.title')}
            description={t('supplier.dashboard.catalogue.description')}
        >
            <ul className="divide-y text-sm">
                {rows.map((row) => (
                    <li
                        key={row.label}
                        className="relative flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                    >
                        <Link
                            href={row.href}
                            className="text-muted-foreground underline-offset-4 after:absolute after:inset-0 hover:underline"
                        >
                            {row.label}
                        </Link>
                        <Figure
                            value={row.value.toLocaleString(locale)}
                            className="tabular font-semibold"
                        />
                    </li>
                ))}
            </ul>
        </Panel>
    );
}

function Lists({ lists }: { lists: Props['lists'] }) {
    const { t } = useTranslation();
    const when = useWhen();

    if (!lists) {
        return null;
    }

    if (lists.error) {
        return <LoadError only={['lists']} />;
    }

    return (
        <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-2">
            <Panel
                title={t('supplier.dashboard.recent.title')}
                description={t('dashboard.kit.recent.orders_basis')}
                action={<ViewAll href={allocations()} />}
            >
                <RecentList
                    empty={t('dashboard.kit.recent.empty')}
                    rows={lists.recent_orders.map((order) => ({
                        key: order.id,
                        title: order.reference,
                        note: `${t('supplier.dashboard.recent.units', {
                            product: order.product ?? '',
                            count: order.quantity ?? 0,
                        })} · ${when(order.placed_at)}`,
                        value: order.total,
                        status: order.stage,
                        tone: order.stage_tone,
                        href: order.href,
                    }))}
                />
            </Panel>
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
        </div>
    );
}

SupplierDashboard.layout = {
    breadcrumbs: [{ title: 'supplier.nav.dashboard', href: dashboard() }],
};
