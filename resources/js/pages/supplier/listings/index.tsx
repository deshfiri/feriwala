import { useRestriction } from '@/lib/restrictions';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Head, Link } from '@inertiajs/react';
import { ClipboardList, Lock, Plus } from 'lucide-react';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { create, show } from '@/routes/supplier/listings';
import type { Column, Paginator } from '@/types';

type Row = {
    id: string;
    reference: string;
    product_name: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    updated_at: string;
};

export default function SupplierListingsIndex({
    listings,
}: {
    listings: Paginator<Row>;
}) {
    const { t, locale } = useTranslation();
    const submitLocked = useRestriction('product_submission') !== null;

    const columns: Column<Row>[] = [
        {
            key: 'reference',
            header: t('supplier.listings.columns.reference'),
            // On a phone's card the product heads it; the reference is a line.
            card: 'field',
            cell: (row) => row.reference,
        },
        {
            key: 'product',
            header: t('supplier.listings.columns.product'),
            card: 'title',
            cell: (row) => (
                <span className="font-medium">{row.product_name}</span>
            ),
        },
        {
            key: 'status',
            header: t('supplier.listings.columns.status'),
            cell: (row) => (
                <StatusPill tone={row.status_tone} label={row.status_label} />
            ),
        },
        {
            key: 'updated',
            header: t('supplier.listings.columns.updated'),
            priority: 'secondary',
            cell: (row) => new Date(row.updated_at).toLocaleDateString(locale),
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
            <Head title={t('supplier.listings.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.listings.title')}
                    description={t('supplier.listings.description')}
                    actions={
                        submitLocked ? (
                            <Button disabled data-test="restricted-action">
                                <Lock className="size-4" aria-hidden="true" />
                                {t('supplier.listings.new')}
                            </Button>
                        ) : (
                            <Button asChild>
                                <Link href={create()}>
                                    <Plus
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('supplier.listings.new')}
                                </Link>
                            </Button>
                        )
                    }
                />
                <RestrictionNotices
                    features={['product_submission', 'product_modification']}
                />

                <DataTable
                    searchPlaceholder={t('common.search.requests')}
                    searchHelp={t('supplier.search.own_listings')}
                    columns={columns}
                    paginator={listings}
                    rowKey={(row) => row.id}
                    caption={t('supplier.listings.title')}
                    onlyReload={['listings']}
                    emptyState={
                        <ListEmptyState
                            icon={ClipboardList}
                            title={t('supplier.listings.empty_title')}
                            description={t(
                                'supplier.listings.empty_description',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}
