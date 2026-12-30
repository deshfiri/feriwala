import { Head, Link } from '@inertiajs/react';
import { Coins } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index, show } from '@/routes/admin/supplier-offers';
import type { Column, Paginator } from '@/types';
import SupplierPageTabs from '@/components/suppliers/supplier-page-tabs';

type Row = {
    id: string;
    reference: string;
    supplier: string;
    product_name: string;
    variant_sku: string | null;
    status: string;
    is_preferred: boolean;
    /** The vendor marked it unavailable for supply (D131). */
    is_available: boolean;
    /** The vendor asked Banij to make it available again. */
    availability_requested_at: string | null;
    supplier_rate: Money;
    platform_rate: Money;
    platform_margin: Money;
};

export default function AdminSupplierOffersIndex({
    offers,
}: {
    offers: Paginator<Row>;
}) {
    const { t } = useTranslation();

    const columns: Column<Row>[] = [
        {
            key: 'product',
            header: t('supplier.admin.offers.columns.product'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="truncate font-medium">
                        {row.product_name}
                    </div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.reference}
                        {row.variant_sku ? ` · ${row.variant_sku}` : ''}
                    </div>
                </div>
            ),
        },
        {
            key: 'supplier',
            header: t('supplier.admin.offers.columns.supplier'),
            priority: 'secondary',
            cell: (row) => row.supplier,
        },
        {
            key: 'supplier_rate',
            header: t('supplier.admin.offers.columns.supplier_rate'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.supplier_rate} />,
        },
        {
            key: 'platform_rate',
            header: t('supplier.admin.offers.columns.platform_rate'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.platform_rate} />,
        },
        {
            key: 'margin',
            header: t('supplier.admin.offers.columns.margin'),
            align: 'end',
            priority: 'secondary',
            cell: (row) => <MoneyAmount amount={row.platform_margin} />,
        },
        {
            key: 'status',
            header: t('supplier.admin.offers.columns.status'),
            cell: (row) => (
                <div className="flex flex-wrap gap-1">
                    <StatusPill
                        tone={row.status === 'active' ? 'success' : 'danger'}
                        label={
                            row.status === 'active'
                                ? t('supplier.offers.state_active')
                                : t('supplier.offers.state_suspended')
                        }
                    />
                    {row.is_preferred && (
                        <StatusPill
                            tone="info"
                            label={t('supplier.admin.offers.preferred')}
                        />
                    )}
                    {!row.is_available && (
                        <StatusPill
                            tone="warning"
                            label={t(
                                row.availability_requested_at
                                    ? 'supplier.admin.offers.availability.requested'
                                    : 'supplier.offers.unavailable',
                            )}
                        />
                    )}
                </div>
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
            <Head title={t('supplier.admin.offers.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.admin.offers.title')}
                    description={t('supplier.admin.offers.description')}
                />

                <SupplierPageTabs set="products" />

                <DataTable
                    searchPlaceholder={t('common.search.offers')}
                    searchHelp={t('supplier.search.offers')}
                    columns={columns}
                    paginator={offers}
                    rowKey={(row) => row.id}
                    caption={t('supplier.admin.offers.title')}
                    onlyReload={['offers']}
                    emptyState={
                        <ListEmptyState
                            icon={Coins}
                            title={t('supplier.admin.offers.empty_title')}
                            description={t(
                                'supplier.admin.offers.empty_description',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminSupplierOffersIndex.layout = {
    breadcrumbs: [{ title: 'nav.supplier_offers', href: index() }],
};
