import { Head, Link } from '@inertiajs/react';
import { Banknote } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import DateField from '@/components/forms/date-field';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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
import { index, show } from '@/routes/admin/supplier-withdrawals';
import type { Column, Paginator } from '@/types';

const ALL = 'all';
const RELOAD_PROPS = ['withdrawals'];

type Row = {
    id: string;
    reference: string;
    supplier: string;
    supplier_id: string;
    amount: Money;
    currency: string;
    status: string;
    status_label: string;
    status_tone: string;
    requested_at: string;
};

export default function AdminSupplierWithdrawalsIndex({
    withdrawals,
    statuses,
}: {
    withdrawals: Paginator<Row>;
    statuses: { value: string; label: string }[];
}) {
    const { t, locale } = useTranslation();
    const { getFilter, setFilter } = useTableQuery({ only: RELOAD_PROPS });

    const columns: Column<Row>[] = [
        {
            key: 'reference',
            header: t('supplier.admin.withdrawals.columns.reference'),
            cell: (row) => row.reference,
        },
        {
            key: 'supplier',
            header: t('supplier.admin.withdrawals.columns.supplier'),
            cell: (row) => row.supplier,
        },
        {
            key: 'amount',
            header: t('supplier.admin.withdrawals.columns.amount'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.amount} />,
        },
        {
            key: 'status',
            header: t('supplier.admin.withdrawals.columns.status'),
            cell: (row) => (
                <StatusPill
                    tone={row.status_tone as never}
                    label={row.status_label}
                />
            ),
        },
        {
            key: 'requested_at',
            header: t('supplier.admin.withdrawals.columns.requested'),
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
                        {t('supplier.admin.suppliers.open')}
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title={t('supplier.admin.withdrawals.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.admin.withdrawals.title')}
                    description={t('supplier.admin.withdrawals.description')}
                />

                <DataTable
                    searchPlaceholder={t('common.search.withdrawals')}
                    searchHelp={t('supplier.search.withdrawals')}
                    columns={columns}
                    paginator={withdrawals}
                    rowKey={(row) => row.id}
                    caption={t('supplier.admin.withdrawals.title')}
                    onlyReload={RELOAD_PROPS}
                    activeFilters={
                        ['status', 'supplier', 'date_from', 'date_to'].filter(
                            (key) => getFilter(key) !== undefined,
                        ).length
                    }
                    filters={
                        <div className="flex flex-wrap items-center gap-2">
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
                                        'supplier.admin.withdrawals.columns.status',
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
                            <Input
                                className="h-8 w-40"
                                placeholder={t(
                                    'supplier.admin.allocations.supplier_filter',
                                )}
                                value={getFilter('supplier') ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'supplier',
                                        event.target.value || undefined,
                                    )
                                }
                            />
                            <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                <span className="text-muted-foreground">
                                    {t('cases.filters.from')}
                                </span>
                                <DateField
                                    size="sm"
                                    className="w-full md:w-40"
                                    aria-label={t(
                                        'supplier.admin.suppliers.submitted_from',
                                    )}
                                    value={getFilter('date_from') ?? ''}
                                    onChange={(value) =>
                                        setFilter(
                                            'date_from',
                                            value || undefined,
                                        )
                                    }
                                />
                            </label>
                            <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                <span className="text-muted-foreground">
                                    {t('cases.filters.to')}
                                </span>
                                <DateField
                                    size="sm"
                                    className="w-full md:w-40"
                                    aria-label={t(
                                        'supplier.admin.suppliers.submitted_to',
                                    )}
                                    value={getFilter('date_to') ?? ''}
                                    onChange={(value) =>
                                        setFilter('date_to', value || undefined)
                                    }
                                />
                            </label>
                        </div>
                    }
                    emptyState={
                        <ListEmptyState
                            icon={Banknote}
                            title={t('supplier.admin.withdrawals.empty_title')}
                            description={t(
                                'supplier.admin.withdrawals.empty_description',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminSupplierWithdrawalsIndex.layout = {
    breadcrumbs: [{ title: 'nav.supplier_withdrawals', href: index() }],
};
