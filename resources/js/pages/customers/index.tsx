import { Head, Link } from '@inertiajs/react';
import { Contact } from '@/components/icons';
import PhoneText from '@/components/phone-text';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import MoneyAmount from '@/components/money-amount';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/customers';
import type { Column, Paginator } from '@/types';
import type { BusinessCustomerRow } from '@/types/stores';

type Props = {
    customers: Paginator<BusinessCustomerRow>;
    filters: {
        search: string | null;
        source: string | null;
        store: string | null;
        audience: 'registered' | 'guests' | 'all';
    };
    stores: { value: string; label: string }[];
};

/**
 * The people who bought from the business, store by store (D29).
 *
 * A customer is always one store's customer — the same phone number in two
 * stores is two rows, never merged on a guess.
 */
export default function CustomersIndex({ customers, filters, stores }: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: ['customers', 'filters'] });
    const when = (value: string | null) =>
        value ? new Date(value).toLocaleDateString(locale) : '—';
    // The filters tucked into the phone's filter sheet that are in force.
    const activeFilters = [
        filters.audience !== 'registered',
        Boolean(filters.source),
        Boolean(filters.store),
    ].filter(Boolean).length;

    const columns: Column<BusinessCustomerRow>[] = [
        {
            key: 'name',
            header: t('orders.customers.columns.name'),
            priority: 'primary',
            cell: (row) => (
                <Link
                    href={row.href}
                    className="text-sm font-medium underline-offset-4 hover:underline"
                >
                    {row.name ?? t('orders.customers.unnamed')}
                </Link>
            ),
        },
        {
            key: 'contact',
            header: t('orders.customers.columns.contact'),
            cell: (row) => (
                <div className="text-sm">
                    <div>
                        <PhoneText number={row.phone} />
                    </div>
                    {row.email && (
                        <div className="text-muted-foreground text-xs">
                            {row.email}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'store',
            header: t('orders.customers.columns.store'),
            cell: (row) => (
                <div className="text-sm">
                    <div>{row.store}</div>
                    <div className="text-muted-foreground text-xs">
                        {row.kind_label}
                    </div>
                </div>
            ),
        },
        {
            key: 'orders',
            header: t('orders.customers.columns.orders'),
            align: 'end',
            cell: (row) => (
                <span className="tabular text-sm">
                    {row.orders_count.toLocaleString(locale)}
                </span>
            ),
        },
        {
            key: 'spent',
            header: t('orders.customers.columns.spent'),
            align: 'end',
            cell: (row) =>
                row.total_spent ? (
                    <MoneyAmount amount={row.total_spent} direction="neutral" />
                ) : (
                    <span className="text-muted-foreground text-sm">—</span>
                ),
        },
        {
            key: 'registered',
            header: t('orders.customers.columns.registered'),
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {row.registered_at
                        ? when(row.registered_at)
                        : t('orders.customers.guest')}
                </span>
            ),
        },
        {
            key: 'last_order',
            header: t('orders.customers.columns.last_order'),
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {when(row.last_order_at)}
                </span>
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <Button variant="ghost" size="sm" asChild>
                    <Link href={row.href}>{t('orders.customers.open')}</Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title={t('orders.customers.title')} />

            <PageContainer>
                <PageHeader
                    title={t('orders.customers.title')}
                    description={t('orders.customers.description')}
                />

                <DataTable
                    columns={columns}
                    paginator={customers}
                    rowKey={(row) => `${row.kind}-${row.id}`}
                    caption={t('orders.customers.title')}
                    searchPlaceholder={t('common.search.customers')}
                    searchHelp={t('orders.customers.search')}
                    onlyReload={['customers', 'filters']}
                    activeFilters={activeFilters}
                    filters={
                        <div className="flex flex-wrap gap-2">
                            <NativeSelect
                                size="sm"
                                className="w-44"
                                aria-label={t('orders.customers.audience')}
                                value={filters.audience}
                                onChange={(event) =>
                                    setFilter('audience', event.target.value)
                                }
                            >
                                <option value="registered">
                                    {t('orders.customers.audiences.registered')}
                                </option>
                                <option value="guests">
                                    {t('orders.customers.audiences.guests')}
                                </option>
                                <option value="all">
                                    {t('orders.customers.audiences.all')}
                                </option>
                            </NativeSelect>
                            <NativeSelect
                                size="sm"
                                className="w-44"
                                aria-label={t('orders.unified.columns.source')}
                                value={filters.source ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'source',
                                        event.target.value || undefined,
                                    )
                                }
                            >
                                <option value="">
                                    {t('orders.customers.all_sources')}
                                </option>
                                <option value="website">
                                    {t('orders.unified.sources.website')}
                                </option>
                                <option value="external">
                                    {t('orders.unified.sources.external')}
                                </option>
                            </NativeSelect>
                            {stores.length > 0 && (
                                <NativeSelect
                                    size="sm"
                                    className="w-44"
                                    aria-label={t(
                                        'orders.customers.columns.store',
                                    )}
                                    value={filters.store ?? ''}
                                    onChange={(event) =>
                                        setFilter(
                                            'store',
                                            event.target.value || undefined,
                                        )
                                    }
                                >
                                    <option value="">
                                        {t('orders.customers.all_stores')}
                                    </option>
                                    {stores.map((store) => (
                                        <option
                                            key={store.value}
                                            value={store.value}
                                        >
                                            {store.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </div>
                    }
                    renderCard={(row) => (
                        <div className="space-y-1">
                            {/* The name, and what they have spent beside it. */}
                            <div className="flex items-start justify-between gap-3">
                                <Link
                                    href={row.href}
                                    className="min-w-0 text-sm font-medium break-words underline-offset-4 hover:underline"
                                >
                                    {row.name ?? t('orders.customers.unnamed')}
                                </Link>
                                {row.total_spent && (
                                    <MoneyAmount
                                        amount={row.total_spent}
                                        direction="neutral"
                                        className="shrink-0"
                                    />
                                )}
                            </div>
                            <div className="text-muted-foreground text-xs break-words">
                                <PhoneText number={row.phone} /> · {row.store}
                            </div>
                            <div className="text-muted-foreground text-xs">
                                {t('orders.customers.columns.orders')}:{' '}
                                {row.orders_count.toLocaleString(locale)} ·{' '}
                                {when(row.last_order_at)}
                            </div>
                            <div className="text-muted-foreground text-xs">
                                {row.registered_at
                                    ? `${t('orders.customers.columns.registered')}: ${when(row.registered_at)}`
                                    : t('orders.customers.guest')}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <ListEmptyState
                            icon={Contact}
                            title={t('orders.customers.empty')}
                            description={t('orders.customers.empty_help')}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

CustomersIndex.layout = {
    breadcrumbs: [{ title: 'nav.customers', href: index() }],
};
