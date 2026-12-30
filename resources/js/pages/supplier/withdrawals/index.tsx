import {
    Banknote,
    CircleCheck,
    Clock,
    CreditCard,
    Lock,
} from '@/components/icons';
import { useRestriction } from '@/lib/restrictions';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import SupplierPayoutMethodsPanel, {
    type SupplierPayoutPanelProps,
} from '@/pages/supplier/payout-methods/payout-methods-panel';
import { create, show } from '@/routes/supplier/withdrawals';
import type { Column, Paginator } from '@/types';

const ALL = 'all';
const RELOAD_PROPS = ['withdrawals'];

type Row = {
    id: string;
    reference: string;
    amount: Money;
    status: string;
    status_label: string;
    status_tone: string;
    payout_snapshot: {
        type_label: string | null;
        masked_number: string | null;
    };
    requested_at: string;
};

type Tab = 'withdrawals' | 'methods';

/**
 * Withdrawals and the payout methods they go to, in one place, as the
 * Partner panel has them.
 */
export default function SupplierWithdrawalsIndex({
    withdrawals,
    statuses,
    payout,
    figures,
}: {
    withdrawals: Paginator<Row>;
    statuses: { value: string; label: string }[];
    /** The payout methods panel: add a method here, then withdraw to it. */
    payout: SupplierPayoutPanelProps;
    /** What can be withdrawn now, what is on its way out, and what was paid out. */
    figures: { withdrawable: Money; in_progress: Money; paid: Money };
}) {
    const { t, locale } = useTranslation();
    const withdrawLocked = useRestriction('withdrawal_requests') !== null;
    const [tab, setTab] = useState<Tab>(() =>
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('tab') === 'methods'
            ? 'methods'
            : 'withdrawals',
    );

    const choose = (key: string) => {
        const next: Tab = key === 'methods' ? 'methods' : 'withdrawals';
        setTab(next);

        // Kept in the address, so a link can open the payout methods directly.
        const url = new URL(window.location.href);

        if (next === 'methods') {
            url.searchParams.set('tab', 'methods');
        } else {
            url.searchParams.delete('tab');
        }

        window.history.replaceState(window.history.state, '', url);
    };
    const { getFilter, setFilter } = useTableQuery({ only: RELOAD_PROPS });

    const columns: Column<Row>[] = [
        {
            key: 'reference',
            header: t('supplier.withdrawals.title'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="truncate font-medium">{row.reference}</div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.payout_snapshot.type_label} ·{' '}
                        {row.payout_snapshot.masked_number}
                    </div>
                </div>
            ),
        },
        {
            key: 'amount',
            header: t('supplier.withdrawals.amount'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.amount} />,
        },
        {
            key: 'status',
            header: t('supplier.withdrawals.status'),
            cell: (row) => (
                <StatusPill
                    tone={row.status_tone as never}
                    label={row.status_label}
                />
            ),
        },
        {
            key: 'requested_at',
            header: t('supplier.withdrawals.requested_at'),
            priority: 'secondary',
            cell: (row) =>
                new Date(row.requested_at).toLocaleDateString(locale),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <Button variant="ghost" size="sm" asChild>
                    <Link href={show(row.id)}>
                        {t('supplier.listings.open')}
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title={t('supplier.withdrawals.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.withdrawals.title')}
                    actions={
                        withdrawLocked ? (
                            <Button
                                size="sm"
                                disabled
                                data-test="restricted-action"
                            >
                                <Lock className="size-4" aria-hidden="true" />
                                {t('supplier.withdrawals.request')}
                            </Button>
                        ) : (
                            <Button size="sm" asChild>
                                <Link href={create()}>
                                    {t('supplier.withdrawals.request')}
                                </Link>
                            </Button>
                        )
                    }
                />
                <RestrictionNotices features={['withdrawal_requests']} />

                <StatCardGrid className="lg:grid-cols-3">
                    {(
                        [
                            ['withdrawable', Banknote, 'success'],
                            ['in_progress', Clock, 'warning'],
                            ['paid', CircleCheck, 'info'],
                        ] as const
                    ).map(([key, icon, tone]) => (
                        <StatCard
                            key={key}
                            label={t(`supplier.withdrawals.figures.${key}`)}
                            icon={icon}
                            tone={tone}
                            value={
                                <MoneyAmount
                                    amount={figures[key]}
                                    size="inherit"
                                />
                            }
                        />
                    ))}
                </StatCardGrid>

                <SectionTabs
                    items={[
                        {
                            key: 'withdrawals',
                            label: t('supplier.withdrawals.title'),
                            icon: Banknote,
                        },
                        {
                            key: 'methods',
                            label: t('supplier.payout_methods.title'),
                            icon: CreditCard,
                        },
                    ]}
                    active={tab}
                    onChange={choose}
                />

                <SectionTabPanel tab={tab} active={tab}>
                    {tab === 'methods' ? (
                        <SupplierPayoutMethodsPanel {...payout} />
                    ) : (
                        <DataTable
                            searchPlaceholder={t('common.search.withdrawals')}
                            searchHelp={t('supplier.search.own_withdrawals')}
                            columns={columns}
                            paginator={withdrawals}
                            rowKey={(row) => row.id}
                            caption={t('supplier.withdrawals.title')}
                            onlyReload={RELOAD_PROPS}
                            activeFilters={
                                getFilter('status') !== undefined ? 1 : 0
                            }
                            filters={
                                <Select
                                    value={getFilter('status') ?? ALL}
                                    onValueChange={(value) =>
                                        setFilter(
                                            'status',
                                            value === ALL ? undefined : value,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        size="sm"
                                        className="w-44"
                                        aria-label={t(
                                            'supplier.withdrawals.status',
                                        )}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>
                                            {t(
                                                'supplier.admin.suppliers.all_statuses',
                                            )}
                                        </SelectItem>
                                        {statuses.map((status) => (
                                            <SelectItem
                                                key={status.value}
                                                value={status.value}
                                            >
                                                {status.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            }
                            emptyState={
                                <ListEmptyState
                                    icon={Banknote}
                                    title={t(
                                        'supplier.withdrawals.empty_title',
                                    )}
                                    description={t(
                                        'supplier.withdrawals.empty_description',
                                    )}
                                />
                            }
                        />
                    )}
                </SectionTabPanel>
            </PageContainer>
        </>
    );
}
