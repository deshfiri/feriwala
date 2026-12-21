import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { ProductHeader } from '@/components/content-library/collection-parts';
import PartnerReleases from '@/components/content-library/partner-releases';
import PageContainer from '@/components/page-container';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { index as contentLibrary } from '@/routes/content-library';
import type { ContentPage, ContentProduct } from '@/types/content-library';

/** One product's content for a Partner, release by release, the newest first. */
export default function ContentLibraryProduct({
    product,
    contents,
}: {
    product: ContentProduct;
    contents: ContentPage;
}) {
    const { t } = useTranslation();
    const [left, setLeft] = useState(product.new_count);
    const [release] = useState(() =>
        typeof window === 'undefined'
            ? null
            : new URLSearchParams(window.location.search).get('release'),
    );

    return (
        <>
            <Head title={product.name} />

            <PageContainer>
                <ProductHeader
                    back={contentLibrary()}
                    name={product.name}
                    bpc={product.bpc}
                    image={product.image}
                    meta={
                        left > 0 && (
                            <StatusPill
                                tone="info"
                                label={t('content_library.new_count', {
                                    count: left,
                                })}
                            />
                        )
                    }
                />
                <PartnerReleases
                    slug={product.slug}
                    contents={contents}
                    release={release}
                    onSeen={(many) => setLeft((now) => Math.max(0, now - many))}
                />
            </PageContainer>
        </>
    );
}

ContentLibraryProduct.layout = {
    breadcrumbs: [{ title: 'nav.content_library', href: contentLibrary() }],
};
