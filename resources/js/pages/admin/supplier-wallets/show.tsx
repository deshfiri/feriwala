import { Head } from '@inertiajs/react';
import {
    ArrowUpFromLine,
    CircleCheck,
    Coins,
    Landmark,
    Lock,
    Receipt,
    RotateCcw,
    Wallet as WalletIcon,
} from 'lucide-react';
import { useState } from 'react';
import SupplierWalletAdjustmentController from '@/actions/App/Http/Controllers/Admin/SupplierWalletAdjustmentController';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import AdjustWalletDialog from '@/pages/admin/wallets/adjust-wallet-dialog';
import ConvertBalanceDialog from '@/pages/admin/wallets/convert-balance-dialog';
import { index } from '@/routes/admin/supplier-wallets';
import type { Column, Paginator } from '@/types';

type Wallet = {
    id: string;
    supplier: string;
    supplier_reference: string;
    currency: string;
    total: Money;
    platform_credit: Money;
    withdrawable: Money;
    available: Money;
    available_for_withdrawal: Money;
    reserved: Money;
    recovery: Money;
    has_outstanding_recovery: boolean;
};

type Row = {
    id: string;
    reference: string;
    type_label: string;
    balance_type_label: string;
    is_credit: boolean;
    amount: Money;
    balance_after: Money;
    reserved_after: Money;
    recovery_after: Money;
    description: string;
    internal_note: string | null;
    related_payable_reference: string | null;
    related_withdrawal_reference: string | null;
    created_at: string;
};

export default function AdminSupplierWalletShow({
    wallet,
    can,
    entries,
}: {
    wallet: Wallet;
    can: { adjust: boolean; convert: boolean };
    entries: Paginator<Row>;
}) {
    const { t, locale } = useTranslation();
    const [adjusting, setAdjusting] = useState(false);
    const [converting, setConverting] = useState(false);

    const columns: Column<Row>[] = [
        {
            key: 'description',
            header: t('supplier.transactions.description_column'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="truncate font-medium">{row.type_label}</div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.reference} — {row.description}
                    </div>
                    {row.internal_note && (
                        <div className="text-muted-foreground truncate text-xs italic">
                            {t('supplier.admin.wallets.internal_note')}:{' '}
                            {row.internal_note}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'amount',
            header: t('supplier.transactions.amount'),
            align: 'end',
            cell: (row) => (
                <MoneyAmount
                    amount={row.amount}
                    direction={row.is_credit ? 'credit' : 'debit'}
                    showSign
                />
            ),
        },
        {
            key: 'balance_type',
            header: t('supplier.admin.wallets.columns.balance_type'),
            priority: 'secondary',
            cell: (row) => row.balance_type_label,
        },
        {
            key: 'balance_after',
            header: t('supplier.transactions.balance_after'),
            align: 'end',
            priority: 'secondary',
            cell: (row) => <MoneyAmount amount={row.balance_after} />,
        },
        {
            key: 'related',
            header: t('supplier.transactions.related'),
            priority: 'secondary',
            cell: (row) =>
                row.related_payable_reference ??
                row.related_withdrawal_reference ??
                '—',
        },
        {
            key: 'created_at',
            header: t('supplier.transactions.date'),
            priority: 'secondary',
            cell: (row) => new Date(row.created_at).toLocaleDateString(locale),
        },
    ];

    return (
        <>
            <Head
                title={t('supplier.admin.wallets.wallet_of', {
                    supplier: wallet.supplier,
                })}
            />

            <PageContainer>
                <PageHeader
                    title={t('supplier.admin.wallets.wallet_of', {
                        supplier: wallet.supplier,
                    })}
                    description={wallet.supplier_reference}
                    back={{
                        href: index(),
                        label: t('supplier.admin.wallets.back'),
                    }}
                    actions={
                        <>
                            {can.convert && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => setConverting(true)}
                                >
                                    {t('wallet.admin.convert.action')}
                                </Button>
                            )}

                            {can.adjust && (
                                <Button
                                    size="sm"
                                    onClick={() => setAdjusting(true)}
                                >
                                    {t('wallet.admin.adjust.action')}
                                </Button>
                            )}
                        </>
                    }
                />

                <StatCardGrid className="lg:grid-cols-3">
                    <StatCard
                        label={t(
                            'supplier.admin.wallets.columns.platform_credit',
                        )}
                        value={
                            <MoneyAmount
                                amount={wallet.platform_credit}
                                size="inherit"
                            />
                        }
                        icon={Coins}
                        tone="brand"
                    />
                    <StatCard
                        label={t(
                            'supplier.admin.wallets.columns.withdrawable_part',
                        )}
                        value={
                            <MoneyAmount
                                amount={wallet.withdrawable}
                                size="inherit"
                            />
                        }
                        icon={WalletIcon}
                        tone="info"
                    />
                    <StatCard
                        label={t(
                            'supplier.admin.wallets.columns.withdrawable_balance',
                        )}
                        value={
                            <MoneyAmount
                                amount={wallet.available_for_withdrawal}
                                size="inherit"
                                direction="credit"
                            />
                        }
                        icon={ArrowUpFromLine}
                        tone="success"
                    />
                </StatCardGrid>

                <StatCardGrid>
                    <StatCard
                        label={t('supplier.admin.wallets.columns.total')}
                        value={
                            <MoneyAmount amount={wallet.total} size="inherit" />
                        }
                        icon={Landmark}
                        tone="brand"
                    />
                    <StatCard
                        label={t('supplier.admin.wallets.columns.available')}
                        value={
                            <MoneyAmount
                                amount={wallet.available}
                                size="inherit"
                                direction="credit"
                            />
                        }
                        icon={CircleCheck}
                        tone="success"
                    />
                    <StatCard
                        label={t('supplier.admin.wallets.columns.reserved')}
                        value={
                            <MoneyAmount
                                amount={wallet.reserved}
                                size="inherit"
                            />
                        }
                        icon={Lock}
                        tone="warning"
                    />
                    <StatCard
                        label={t('supplier.admin.wallets.columns.recovery')}
                        value={
                            <MoneyAmount
                                amount={wallet.recovery}
                                size="inherit"
                                direction={
                                    wallet.has_outstanding_recovery
                                        ? 'debit'
                                        : 'neutral'
                                }
                            />
                        }
                        icon={RotateCcw}
                        tone={
                            wallet.has_outstanding_recovery
                                ? 'danger'
                                : 'neutral'
                        }
                    />
                </StatCardGrid>

                <SectionCard
                    title={t('supplier.admin.wallets.ledger')}
                    contentClassName="px-0 py-0"
                >
                    <DataTable
                        searchPlaceholder={t('common.search.transactions')}
                        searchHelp={t('supplier.search.entries')}
                        columns={columns}
                        paginator={entries}
                        rowKey={(row) => row.id}
                        caption={t('supplier.admin.wallets.ledger')}
                        onlyReload={['entries']}
                        emptyState={
                            <ListEmptyState
                                icon={Receipt}
                                title={t('supplier.transactions.empty_title')}
                                description={t(
                                    'supplier.transactions.empty_description',
                                )}
                            />
                        }
                    />
                </SectionCard>
            </PageContainer>

            {can.adjust && (
                <AdjustWalletDialog
                    form={SupplierWalletAdjustmentController.adjust.form(
                        wallet.id,
                    )}
                    account={wallet.supplier}
                    open={adjusting}
                    onOpenChange={setAdjusting}
                    withIdempotencyKey
                />
            )}

            {can.convert && (
                <ConvertBalanceDialog
                    form={SupplierWalletAdjustmentController.convert.form(
                        wallet.id,
                    )}
                    platformCredit={wallet.platform_credit}
                    open={converting}
                    onOpenChange={setConverting}
                />
            )}
        </>
    );
}

AdminSupplierWalletShow.layout = {
    breadcrumbs: [{ title: 'nav.supplier_wallets', href: index() }],
};
