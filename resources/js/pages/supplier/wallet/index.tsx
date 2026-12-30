import { Head, Link } from '@inertiajs/react';
import { Banknote, Coins, Wallet as WalletIcon } from '@/components/icons';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { isZero, type Money } from '@/lib/money';
import { transactions } from '@/routes/supplier/wallet';

type WalletSummary = {
    id: string;
    currency: string;
    total: Money;
    available: Money;
    /** The two kinds of money in the total: platform credit is never withdrawn. */
    platform_credit: Money;
    withdrawable: Money;
    available_for_withdrawal: Money;
    reserved: Money;
    recovery: Money;
    has_outstanding_recovery: boolean;
};

type Entry = {
    id: string;
    reference: string;
    type_label: string;
    is_credit: boolean;
    amount: Money;
    description: string;
    created_at: string;
};

type Props = {
    wallet: WalletSummary | null;
    payable_totals: {
        pending: Money;
        eligible: Money;
        settled: Money;
        earned: Money;
        platform_fees: Money;
        withdrawn: Money;
    };
    recent_entries: Entry[];
};

/**
 * A Supplier's own wallet dashboard (D25, P13-23).
 *
 * Every figure here is read straight from the server — nothing is added,
 * subtracted or recomputed in the browser.
 */
export default function SupplierWalletIndex({
    wallet,
    payable_totals: payableTotals,
    recent_entries: recentEntries,
}: Props) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={t('supplier.wallet.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.wallet.title')}
                    description={t('supplier.wallet.description')}
                />

                {wallet === null ? (
                    <EmptyState
                        icon={WalletIcon}
                        title={t('supplier.wallet.no_wallet_title')}
                        description={t('supplier.wallet.no_wallet_description')}
                    />
                ) : (
                    <>
                        {/* The three figures in the same tiles a Partner's
                            wallet opens with (2026-12-15: "make the UI same
                            to same"): side by side, their figures on one
                            line, each explained under its figure. */}
                        <StatCardGrid className="lg:grid-cols-3">
                            <StatCard
                                icon={WalletIcon}
                                tone="brand"
                                label={t('supplier.wallet.total')}
                                value={
                                    <MoneyAmount
                                        amount={wallet.total}
                                        size="inherit"
                                    />
                                }
                            />
                            <StatCard
                                icon={Coins}
                                tone="info"
                                label={t('supplier.wallet.usable')}
                                hint={t('supplier.wallet.usable_help')}
                                value={
                                    <MoneyAmount
                                        amount={wallet.available}
                                        size="inherit"
                                    />
                                }
                            />
                            <StatCard
                                icon={Banknote}
                                tone="success"
                                label={t('supplier.wallet.available')}
                                hint={t('supplier.wallet.available_help')}
                                value={
                                    <MoneyAmount
                                        amount={wallet.available_for_withdrawal}
                                        size="inherit"
                                        direction="credit"
                                    />
                                }
                            />
                        </StatCardGrid>

                        <SectionCard
                            title={t('supplier.wallet.details_title')}
                            description={t(
                                'supplier.wallet.details_description',
                            )}
                            headingLevel="h2"
                        >
                            <dl className="grid grid-cols-1 gap-x-8 gap-y-3 sm:grid-cols-2 xl:grid-cols-4">
                                {[
                                    {
                                        key: 'platform_credit',
                                        amount: wallet.platform_credit,
                                    },
                                    {
                                        key: 'withdrawable_part',
                                        amount: wallet.withdrawable,
                                    },
                                    {
                                        key: 'reserved',
                                        amount: wallet.reserved,
                                    },
                                    {
                                        key: 'recovery',
                                        amount: wallet.recovery,
                                    },
                                ].map((bucket) => (
                                    <div
                                        key={bucket.key}
                                        className="flex items-baseline justify-between gap-3"
                                        title={t(
                                            `supplier.wallet.${bucket.key}_help`,
                                        )}
                                    >
                                        <dt className="text-muted-foreground text-sm">
                                            {t(`supplier.wallet.${bucket.key}`)}
                                        </dt>
                                        <dd>
                                            <MoneyAmount
                                                amount={bucket.amount}
                                                direction={
                                                    bucket.key === 'recovery' &&
                                                    wallet.has_outstanding_recovery
                                                        ? 'debit'
                                                        : 'neutral'
                                                }
                                            />
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </SectionCard>

                        {wallet.has_outstanding_recovery && (
                            <p
                                className="text-warning-foreground text-sm font-medium"
                                role="status"
                            >
                                {t('supplier.wallet.recovery_warning')}
                            </p>
                        )}

                        <SectionCard
                            title={t('supplier.wallet.payable_totals')}
                        >
                            {/* On a phone each total is a line, its label
                                at the start and its amount at the end, so a
                                large amount never runs into its neighbour. */}
                            <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3 sm:gap-4">
                                <div className="flex items-baseline justify-between gap-3 sm:block">
                                    <dt className="text-muted-foreground text-xs">
                                        {t('supplier.wallet.pending_total')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={payableTotals.pending}
                                        />
                                    </dd>
                                </div>
                                <div className="flex items-baseline justify-between gap-3 sm:block">
                                    <dt className="text-muted-foreground text-xs">
                                        {t('supplier.wallet.eligible_total')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={payableTotals.eligible}
                                        />
                                    </dd>
                                </div>
                                <div className="flex items-baseline justify-between gap-3 sm:block">
                                    <dt className="text-muted-foreground text-xs">
                                        {t('supplier.wallet.settled_total')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={payableTotals.settled}
                                        />
                                    </dd>
                                </div>
                            </dl>
                        </SectionCard>

                        <SectionCard title={t('supplier.wallet.all_time')}>
                            <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-3 sm:gap-4">
                                <div className="flex items-baseline justify-between gap-3 sm:block">
                                    <dt className="text-muted-foreground text-xs">
                                        {t('supplier.wallet.earned_total')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={payableTotals.earned}
                                            direction="credit"
                                        />
                                    </dd>
                                </div>
                                {!isZero(payableTotals.platform_fees) && (
                                    <div className="flex items-baseline justify-between gap-3 sm:block">
                                        <dt className="text-muted-foreground text-xs">
                                            {t(
                                                'supplier.wallet.platform_fees_total',
                                            )}
                                        </dt>
                                        <dd>
                                            <MoneyAmount
                                                amount={
                                                    payableTotals.platform_fees
                                                }
                                            />
                                        </dd>
                                    </div>
                                )}
                                <div className="flex items-baseline justify-between gap-3 sm:block">
                                    <dt className="text-muted-foreground text-xs">
                                        {t('supplier.wallet.withdrawn_total')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={payableTotals.withdrawn}
                                        />
                                    </dd>
                                </div>
                            </dl>
                        </SectionCard>

                        <SectionCard
                            title={t('supplier.wallet.recent_activity')}
                            actions={
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href={transactions()}>
                                        {t(
                                            'supplier.wallet.view_all_transactions',
                                        )}
                                    </Link>
                                </Button>
                            }
                        >
                            {recentEntries.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('supplier.wallet.empty_activity')}
                                </p>
                            ) : (
                                <ul className="divide-border divide-y text-sm">
                                    {recentEntries.map((entry) => (
                                        // On a phone the amount and the date
                                        // stay at the end of the line, one
                                        // over the other, and the description
                                        // wraps rather than being cut short.
                                        <li
                                            key={entry.id}
                                            className="flex items-start justify-between gap-3 py-2 first:pt-0 last:pb-0 sm:flex-wrap sm:items-center sm:gap-2"
                                        >
                                            <div className="min-w-0 max-sm:flex-1">
                                                <div className="truncate font-medium">
                                                    {entry.type_label}
                                                </div>
                                                <div className="text-muted-foreground text-xs break-words sm:truncate">
                                                    {entry.description}
                                                </div>
                                            </div>
                                            <div className="flex shrink-0 flex-col items-end gap-0.5 sm:flex-row sm:items-center sm:gap-2">
                                                <MoneyAmount
                                                    amount={entry.amount}
                                                    direction={
                                                        entry.is_credit
                                                            ? 'credit'
                                                            : 'debit'
                                                    }
                                                    showSign
                                                />
                                                <span className="text-muted-foreground text-xs whitespace-nowrap">
                                                    {new Date(
                                                        entry.created_at,
                                                    ).toLocaleDateString(
                                                        locale,
                                                    )}
                                                </span>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </SectionCard>
                    </>
                )}
            </PageContainer>
        </>
    );
}
