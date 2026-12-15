import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PayableDetail from '@/components/partner-payables/payable-detail';
import type { PartnerPayableDetail } from '@/components/partner-payables/types';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/partner-payables';

/** One Partner's payable in full (D71). */
export default function AdminPartnerPayable({
    payable,
}: {
    payable: PartnerPayableDetail;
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
                />

                <PayableDetail payable={payable} />
            </PageContainer>
        </>
    );
}

AdminPartnerPayable.layout = {
    breadcrumbs: [{ title: 'payables.admin_title', href: index() }],
};
