import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PayoutMethodsPanel from '@/components/payout/payout-methods-panel';
import type { PayoutPanelProps } from '@/components/payout/payout-methods-panel';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/payout-methods';

/** The payout methods on their own; the same panel sits on the Withdrawals page. */
export default function ErpPayoutMethodsIndex(props: PayoutPanelProps) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('payout.index.title')} />

            <PageContainer>
                <PageHeader title={t('payout.index.title')} />
                <PayoutMethodsPanel {...props} />
            </PageContainer>
        </>
    );
}

ErpPayoutMethodsIndex.layout = {
    breadcrumbs: [{ title: 'payout.nav.payout_methods', href: index() }],
};
