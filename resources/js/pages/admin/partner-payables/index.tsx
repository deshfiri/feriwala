import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PayablesTable from '@/components/partner-payables/payables-table';
import type {
    PartnerPayableFilters,
    PartnerPayableRow,
    PartnerPayableTotals,
} from '@/components/partner-payables/types';
import { useTranslation } from '@/hooks/use-translation';
import { index, show } from '@/routes/admin/partner-payables';
import type { Paginator } from '@/types';

/**
 * What every Partner owes for sales below their wholesale price (D72), with
 * `wallet.view`. Read-only: the sale raises it and the wallet pays it.
 */
export default function AdminPartnerPayables(props: {
    payables: Paginator<PartnerPayableRow>;
    totals: PartnerPayableTotals;
    filters: PartnerPayableFilters;
    statuses: { value: string; label: string }[];
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('payables.admin_title')} />

            <PageContainer>
                <PageHeader
                    title={t('payables.admin_title')}
                    description={t('payables.admin_description')}
                />

                <PayablesTable
                    {...props}
                    staff
                    caption={t('payables.admin_title')}
                    detailUrl={(row) => show(row.id).url}
                />
            </PageContainer>
        </>
    );
}

AdminPartnerPayables.layout = {
    breadcrumbs: [{ title: 'payables.admin_title', href: index() }],
};
