import { Head, Link } from '@inertiajs/react';
import { PackagePlus } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import SupplierPageTabs from '@/components/suppliers/supplier-page-tabs';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { index, show } from '@/routes/admin/supplier-stock-orders';
import type { Column, Paginator } from '@/types';

type Row = {
    id: string;
    reference: string;
    supplier: string;
    product_name: string;
    variant: string | null;
    quantity: number;
    warehouse: string | null;
    total: Money | null;
    status_label: string;
    status_tone: StatusTone;
};

/**
 * Stock Banij ordered from vendors for its own warehouse (D131): each one a
 * vendor order the vendor accepts, prepares and hands over, and Banij checks.
 */
export default function AdminSupplierStockOrdersIndex({
    orders,
}: {
    orders: Paginator<Row>;
}) {
    const { t, locale } = useTranslation();

    const columns: Column<Row>[] = [
        {
            key: 'reference',
            header: t('supplier.admin.stock_orders.columns.reference'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="truncate font-medium">{row.reference}</div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.supplier}
                    </div>
                </div>
            ),
        },
        {
            key: 'product',
            header: t('supplier.admin.stock_orders.columns.product'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="truncate">{row.product_name}</div>
                    {row.variant && (
                        <div className="text-muted-foreground truncate text-xs">
                            {row.variant}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'quantity',
            header: t('supplier.admin.stock_orders.columns.quantity'),
            align: 'end',
            cell: (row) => row.quantity.toLocaleString(locale),
        },
        {
            key: 'warehouse',
            header: t('supplier.admin.stock_orders.columns.warehouse'),
            cell: (row) => row.warehouse ?? '—',
        },
        {
            key: 'total',
            header: t('supplier.admin.stock_orders.columns.total'),
            align: 'end',
            cell: (row) =>
                row.total ? <MoneyAmount amount={row.total} /> : '—',
        },
        {
            key: 'status',
            header: t('supplier.admin.stock_orders.columns.status'),
            cell: (row) => (
                <StatusPill tone={row.status_tone} label={row.status_label} />
            ),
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
            <Head title={t('supplier.admin.stock_orders.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.admin.stock_orders.title')}
                    description={t('supplier.admin.stock_orders.description')}
                />

                <SupplierPageTabs set="products" />

                <DataTable
                    searchPlaceholder={t('common.search.orders')}
                    searchHelp={t('supplier.search.stock_orders')}
                    columns={columns}
                    paginator={orders}
                    rowKey={(row) => row.id}
                    caption={t('supplier.admin.stock_orders.title')}
                    onlyReload={['orders']}
                    emptyState={
                        <ListEmptyState
                            icon={PackagePlus}
                            title={t('supplier.admin.stock_orders.empty_title')}
                            description={t(
                                'supplier.admin.stock_orders.empty_description',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminSupplierStockOrdersIndex.layout = {
    breadcrumbs: [{ title: 'nav.supplier_stock_orders', href: index() }],
};
