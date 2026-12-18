import { Head, Link } from '@inertiajs/react';
import {
    Banknote,
    Boxes,
    ClipboardList,
    Package,
    PackageCheck,
    ShoppingCart,
    Wallet,
} from 'lucide-react';
import DashboardFilterBar from '@/components/admin-dashboard/dashboard-filter-bar';
import MetricCard from '@/components/admin-dashboard/metric-card';
import {
    DashboardSection,
    withComparison,
} from '@/components/admin-dashboard/overview-blocks';
import GreetingCard from '@/components/dashboard/greeting-card';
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
import type { StatusTone } from '@/lib/status';
import { dashboard } from '@/routes/supplier';
import { create as kyc } from '@/routes/supplier/kyc';
import { index as listings } from '@/routes/supplier/listings';
import { index as offers } from '@/routes/supplier/offers';
import { index as payables } from '@/routes/supplier/payables';
import { index as stock } from '@/routes/supplier/stock';
import { mobile } from '@/routes/supplier/verification';
import { show as wallet } from '@/routes/supplier/wallet';
import { index as withdrawals } from '@/routes/supplier/withdrawals';
import type {
    DashboardFilterState,
    MetricValue,
} from '@/types/admin-dashboard';
import vendorSalesShape from '@/skeletons/vendor-sales.json';
import vendorSalesComparedShape from '@/skeletons/vendor-sales-compared.json';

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
    payables: { pending: Money; eligible: Money; settled: Money };
    wallet: {
        total: Money;
        available: Money;
        reserved: Money;
        recovery: Money;
        has_outstanding_recovery: boolean;
    } | null;
};

/** A Vendor's own sales over the chosen period, each against the one before. */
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
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('supplier.dashboard.title')} />

            <PageContainer>
                <GreetingCard
                    greeting={greeting}
                    subtitle={t(
                        isOperational
                            ? 'supplier.dashboard.subtitle'
                            : 'supplier.dashboard.subtitle_pending',
                    )}
                />

                <SectionCard title={t('supplier.dashboard.status')}>
                    <div className="space-y-4">
                        <StatusPill
                            tone={TONES[status] ?? 'neutral'}
                            label={statusLabel}
                        />

                        <div>
                            <h3 className="text-sm font-semibold">
                                {t('supplier.dashboard.next_step')}
                            </h3>
                            <p className="text-muted-foreground mt-1 text-sm">
                                {t(`supplier.dashboard.steps.${status}`)}
                            </p>
                        </div>

                        {/* The next step is the full width of a phone. */}
                        <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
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
                            {isOperational && (
                                <Button asChild>
                                    <Link href={listings()}>
                                        {t('supplier.dashboard.open_listings')}
                                    </Link>
                                </Button>
                            )}
                        </div>
                    </div>
                </SectionCard>

                {snapshot && (
                    <>
                        <StatCardGrid>
                            <Link
                                href={listings()}
                                className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <StatCard
                                    label={t(
                                        'supplier.dashboard.snapshot.active_listings',
                                    )}
                                    value={snapshot.active_listings}
                                    hint={t(
                                        'supplier.dashboard.snapshot.pending_listings',
                                        { count: snapshot.pending_listings },
                                    )}
                                    icon={ClipboardList}
                                    tone="brand"
                                    className="hover:bg-accent/50 transition-colors"
                                />
                            </Link>

                            <Link
                                href={offers()}
                                className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <StatCard
                                    label={t(
                                        'supplier.dashboard.snapshot.active_offers',
                                    )}
                                    value={snapshot.active_offers}
                                    icon={PackageCheck}
                                    tone="info"
                                    className="hover:bg-accent/50 transition-colors"
                                />
                            </Link>

                            <Link
                                href={stock()}
                                className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <StatCard
                                    label={t(
                                        'supplier.dashboard.snapshot.stock_available',
                                    )}
                                    value={snapshot.stock_available}
                                    icon={Boxes}
                                    tone="neutral"
                                    className="hover:bg-accent/50 transition-colors"
                                />
                            </Link>

                            <Link
                                href={withdrawals()}
                                className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <StatCard
                                    label={t(
                                        'supplier.dashboard.snapshot.withdrawals_pending',
                                    )}
                                    value={snapshot.withdrawals_pending}
                                    icon={Banknote}
                                    tone="warning"
                                    className="hover:bg-accent/50 transition-colors"
                                />
                            </Link>
                        </StatCardGrid>

                        <div className="grid grid-cols-1 gap-4 md:gap-6 lg:grid-cols-2">
                            <Link
                                href={payables()}
                                className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <SectionCard
                                    title={t(
                                        'supplier.dashboard.snapshot.payables',
                                    )}
                                    className="hover:bg-accent/30 transition-colors"
                                >
                                    {/* On a phone each figure is a line,
                                        label at the start and amount at the
                                        end, so a large amount never runs into
                                        its neighbour. */}
                                    <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4">
                                        {(
                                            [
                                                'pending',
                                                'eligible',
                                                'settled',
                                            ] as const
                                        ).map((key) => (
                                            <div
                                                key={key}
                                                className="flex items-baseline justify-between gap-3 sm:block"
                                            >
                                                <dt className="text-muted-foreground text-xs">
                                                    {t(
                                                        `supplier.dashboard.snapshot.payables_${key}`,
                                                    )}
                                                </dt>
                                                <dd className="tabular font-semibold sm:mt-1">
                                                    <MoneyAmount
                                                        amount={
                                                            snapshot.payables[
                                                                key
                                                            ]
                                                        }
                                                    />
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </SectionCard>
                            </Link>

                            <Link
                                href={wallet()}
                                className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <SectionCard
                                    title={t(
                                        'supplier.dashboard.snapshot.wallet',
                                    )}
                                    className="hover:bg-accent/30 transition-colors"
                                >
                                    {(() => {
                                        const walletBalances = snapshot.wallet;

                                        if (!walletBalances) {
                                            return (
                                                <p className="text-muted-foreground text-sm">
                                                    {t(
                                                        'supplier.dashboard.snapshot.wallet_none',
                                                    )}
                                                </p>
                                            );
                                        }

                                        return (
                                            <dl className="grid grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4">
                                                {(
                                                    [
                                                        'available',
                                                        'reserved',
                                                        'recovery',
                                                    ] as const
                                                ).map((key) => (
                                                    <div
                                                        key={key}
                                                        className="flex items-baseline justify-between gap-3 sm:block"
                                                    >
                                                        <dt className="text-muted-foreground text-xs">
                                                            {t(
                                                                `supplier.dashboard.snapshot.wallet_${key}`,
                                                            )}
                                                        </dt>
                                                        <dd className="tabular font-semibold sm:mt-1">
                                                            <MoneyAmount
                                                                amount={
                                                                    walletBalances[
                                                                        key
                                                                    ]
                                                                }
                                                            />
                                                        </dd>
                                                    </div>
                                                ))}
                                            </dl>
                                        );
                                    })()}
                                </SectionCard>
                            </Link>
                        </div>
                    </>
                )}

                {filters && (
                    <DashboardSection
                        title={t('supplier.dashboard.sales.title')}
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
                    </DashboardSection>
                )}
            </PageContainer>
        </>
    );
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
        { key: 'orders', icon: Package, tone: 'info' },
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
