import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PayablesTable from '@/components/partner-payables/payables-table';
import SettlePayableButton from '@/components/partner-payables/settle-payable';
import type {
    PartnerPayableFilters,
    PartnerPayableRow,
    PartnerPayableTotals,
    SettlePayable,
} from '@/components/partner-payables/types';
import { useTranslation } from '@/hooks/use-translation';
import { show as wallet } from '@/routes/wallet';
import { index, show } from '@/routes/wallet/payables';
import type { Paginator } from '@/types';

/**
 * What this business owes Banij for sales below their wholesale price (D72), and
 * paying it. Their own records only.
 */
export default function WalletPayables({
    settle,
    ...list
}: {
    payables: Paginator<PartnerPayableRow>;
    totals: PartnerPayableTotals;
    filters: PartnerPayableFilters;
    statuses: { value: string; label: string }[];
    settle: SettlePayable | null;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('payables.title')} />

            <PageContainer>
                <PageHeader
                    title={t('payables.title')}
                    description={t('payables.description')}
                    back={{
                        href: wallet(),
                        label: t('payables.back_to_wallet'),
                    }}
                    actions={settle && <SettlePayableButton settle={settle} />}
                />

                <PayablesTable
                    {...list}
                    caption={t('payables.title')}
                    detailUrl={(row) => show(row.id).url}
                />
            </PageContainer>
        </>
    );
}

WalletPayables.layout = {
    breadcrumbs: [
        { title: 'nav.wallet', href: wallet() },
        { title: 'payables.title', href: index() },
    ],
};
