import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PayableDetail from '@/components/partner-payables/payable-detail';
import SettlePayableButton from '@/components/partner-payables/settle-payable';
import type {
    PartnerPayableDetail,
    SettlePayable,
} from '@/components/partner-payables/types';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { show as wallet } from '@/routes/wallet';
import { index } from '@/routes/wallet/payables';

/** One record of what this business owes (D72): why, and what has been paid. */
export default function WalletPayable({
    payable,
    settle,
}: {
    payable: PartnerPayableDetail;
    settle: SettlePayable | null;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={payable.reference} />

            <PageContainer>
                <PageHeader
                    title={payable.reference}
                    back={{ href: index(), label: t('payables.back') }}
                    meta={
                        <StatusPill
                            tone={payable.status_tone}
                            label={payable.status_label}
                        />
                    }
                    actions={settle && <SettlePayableButton settle={settle} />}
                />

                <PayableDetail payable={payable} />
            </PageContainer>
        </>
    );
}

WalletPayable.layout = {
    breadcrumbs: [
        { title: 'nav.wallet', href: wallet() },
        { title: 'payables.title', href: index() },
    ],
};
