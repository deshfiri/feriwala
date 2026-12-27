import { Head } from '@inertiajs/react';
import PackageNotIncluded from '@/components/packages/package-not-included';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { useTranslation } from '@/hooks/use-translation';

/**
 * A page the account's package does not include (D136), shown in its place:
 * its name, and the way to a bigger package. None of its own data is sent.
 */
export default function NotIncluded({ feature }: { feature: string }) {
    const { t } = useTranslation();
    const name = t(`package.not_included.names.${feature}`);

    return (
        <>
            <Head title={name} />

            <PageContainer>
                <PageHeader title={name} />
                <PackageNotIncluded feature={feature} />
            </PageContainer>
        </>
    );
}
