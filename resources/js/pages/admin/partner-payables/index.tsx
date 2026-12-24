import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import AddDueButton from '@/components/partner-payables/add-due-dialog';
import PayablesTable from '@/components/partner-payables/payables-table';
import type {
    DuePartnerOption,
    PartnerPayableFilters,
    PartnerPayableRow,
    PartnerPayableTotals,
} from '@/components/partner-payables/types';
import { useTranslation } from '@/hooks/use-translation';
import { index, show } from '@/routes/admin/partner-payables';
import type { Paginator } from '@/types';

/**
 * What every Partner owes, with `wallet.view`: for sales below their wholesale
 * price (D72), which the sale raises and the wallet pays, and dues added here
 * by hand (D122), with `wallet.adjust_wallet`.
 */
export default function AdminPartnerPayables({
    can_add,
    partners,
    ...props
}: {
    payables: Paginator<PartnerPayableRow>;
    totals: PartnerPayableTotals;
    filters: PartnerPayableFilters;
    statuses: { value: string; label: string }[];
    can_add: boolean;
    partners?: DuePartnerOption[];
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('payables.admin_title')} />

            <PageContainer>
                <PageHeader
                    title={t('payables.admin_title')}
                    description={t('payables.admin_description')}
                    actions={can_add && <AddDueButton partners={partners} />}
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
