import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PayablesTable from '@/components/partner-payables/payables-table';
import type {
    PartnerPayableFilters,
    PartnerPayableRow,
    PartnerPayableTotals,
} from '@/components/partner-payables/types';
import type { PayerAddress } from '@/components/payer-address-fields';
import PayOwedButton from '@/components/wallet/pay-owed-button';
import { useTranslation } from '@/hooks/use-translation';
import { show as wallet } from '@/routes/wallet';
import { index, show } from '@/routes/wallet/payables';
import type { Paginator } from '@/types';

/**
 * What this business owes Banij for sales below their wholesale price (D72), and
 * paying it. Their own records only.
 */
export default function WalletPayables({
    pay,
    ...list
}: {
    payables: Paginator<PartnerPayableRow>;
    totals: PartnerPayableTotals;
    filters: PartnerPayableFilters;
    statuses: { value: string; label: string }[];
    /** Where "Pay now" goes (null when nothing is owed or this person may not pay). */
    pay: { pay_url: string | null; payer_address: PayerAddress | null };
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
                    actions={
                        pay.pay_url && (
                            <PayOwedButton
                                url={pay.pay_url}
                                payerAddress={pay.payer_address}
                            />
                        )
                    }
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
