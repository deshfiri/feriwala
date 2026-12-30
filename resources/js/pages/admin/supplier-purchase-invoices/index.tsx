import { Head, Link } from '@inertiajs/react';
import { ReceiptText } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { index, show } from '@/routes/admin/supplier-purchase-invoices';
import type { Column, Paginator } from '@/types';

import type { PurchaseInvoiceRow } from '@/pages/supplier/purchase-invoices/index';

/**
 * Every vendor's purchase invoices, for staff (D131, release 4).
 */
export default function AdminSupplierPurchaseInvoicesIndex({
    invoices,
}: {
    invoices: Paginator<PurchaseInvoiceRow>;
}) {
    const { t, locale } = useTranslation();

    const columns: Column<PurchaseInvoiceRow>[] = [
        {
            key: 'number',
            header: t('supplier.purchase_invoices.columns.number'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="font-medium whitespace-nowrap">
                        {row.number}
                    </div>
                    <div className="text-muted-foreground text-xs md:truncate">
                        {row.supplier}
                    </div>
                    <div className="text-muted-foreground text-xs md:truncate">
                        {row.product_name}
                        {row.variant_label ? ` · ${row.variant_label}` : ''}
                    </div>
                </div>
            ),
        },
        {
            key: 'quantity',
            header: t('supplier.purchase_invoices.columns.quantity'),
            align: 'end',
            cell: (row) => row.quantity.toLocaleString(locale),
        },
        {
            key: 'total',
            header: t('supplier.purchase_invoices.columns.total'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.total} />,
        },
        {
            key: 'issued',
            header: t('supplier.purchase_invoices.columns.issued'),
            priority: 'secondary',
            cell: (row) => new Date(row.issued_at).toLocaleDateString(locale),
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
            <Head title={t('supplier.purchase_invoices.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.purchase_invoices.title')}
                    description={t(
                        'supplier.purchase_invoices.staff_description',
                    )}
                />

                <DataTable
                    searchPlaceholder={t('common.search.invoices')}
                    searchHelp={t('supplier.search.invoices')}
                    columns={columns}
                    paginator={invoices}
                    rowKey={(row) => row.id}
                    caption={t('supplier.purchase_invoices.title')}
                    onlyReload={['invoices']}
                    emptyState={
                        <ListEmptyState
                            icon={ReceiptText}
                            title={t('supplier.purchase_invoices.empty_title')}
                            description={t(
                                'supplier.purchase_invoices.empty_description',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminSupplierPurchaseInvoicesIndex.layout = {
    breadcrumbs: [{ title: 'nav.supplier_purchase_invoices', href: index() }],
};
