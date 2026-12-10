import { Head } from '@inertiajs/react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import SignatureForm from '@/components/support/signature-form';
import type {
    SignatureParts,
    SignatureProfile,
} from '@/components/support/signature-form';
import { useTranslation } from '@/hooks/use-translation';
import SupportSignatureController from '@/actions/App/Http/Controllers/Admin/SupportSignatureController';
import { index as supportIndex } from '@/routes/admin/support';

type Props = {
    agent: { name: string; email: string };
    profile: SignatureProfile;
    parts: SignatureParts;
    preview: string;
};

/**
 * Support → My signature: how the emails this agent's replies send to
 * partners are signed. Empty fields sign with the company signature.
 */
export default function SupportSignature({ agent, profile, parts }: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('support.signatures.my_title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('support.signatures.my_title')}
                    description={t('support.signatures.my_description')}
                    back={{
                        href: supportIndex(),
                        label: t('support.back_queue'),
                    }}
                />

                <SectionCard title={agent.name} description={agent.email}>
                    <SignatureForm
                        form={SupportSignatureController.update.form()}
                        profile={profile}
                        parts={parts}
                        accountName={agent.name}
                    />
                </SectionCard>
            </PageContainer>
        </>
    );
}

SupportSignature.layout = {
    breadcrumbs: [{ title: 'nav.support_tickets', href: supportIndex() }],
};
