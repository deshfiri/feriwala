import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import AdjustPayable from '@/components/partner-payables/adjust-payable';
import PayableDetail from '@/components/partner-payables/payable-detail';
import type { PartnerPayableDetail } from '@/components/partner-payables/types';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/partner-payables';

/**
 * One Partner's payable in full: a sale's (D72) or a due Banij added (D122).
 * Those who may adjust wallets can adjust or cancel it until it is cancelled
 * (D125).
 */
export default function AdminPartnerPayable({
    payable,
    can_adjust,
}: {
    payable: PartnerPayableDetail;
    can_adjust: boolean;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={payable.reference} />

            <PageContainer>
                <PageHeader
                    title={payable.reference}
                    description={payable.partner?.name}
                    back={{ href: index(), label: t('payables.back') }}
                    meta={
                        <StatusPill
                            tone={payable.status_tone}
                            label={payable.status_label}
                        />
                    }
                    actions={can_adjust && <AdjustPayable payable={payable} />}
                />

                <PayableDetail payable={payable} />
            </PageContainer>
        </>
    );
}

AdminPartnerPayable.layout = {
    breadcrumbs: [{ title: 'payables.admin_title', href: index() }],
};
