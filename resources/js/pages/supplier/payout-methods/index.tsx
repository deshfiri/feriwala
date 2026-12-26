import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { useTranslation } from '@/hooks/use-translation';
import SupplierPayoutMethodsPanel, {
    type SupplierPayoutPanelProps,
} from '@/pages/supplier/payout-methods/payout-methods-panel';

/** The payout methods on their own; the same panel sits on the Withdrawals page. */
export default function SupplierPayoutMethodsIndex(
    props: SupplierPayoutPanelProps,
) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('supplier.payout_methods.title')} />

            <PageContainer>
                <PageHeader title={t('supplier.payout_methods.title')} />
                <SupplierPayoutMethodsPanel {...props} />
            </PageContainer>
        </>
    );
}
