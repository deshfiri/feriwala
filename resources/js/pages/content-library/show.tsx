import { Head, Link } from '@inertiajs/react';
import BlockView from '@/components/content-library/block-view';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import PagedList from '@/components/paged-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { show as productShow } from '@/routes/catalog';
import { index as contentLibrary } from '@/routes/content-library';
import type { ContentProduct, LibraryContent } from '@/types/content-library';

/** One product's content, the newest release first and marked as such. */
export default function ContentLibraryProduct({
    product,
    releases,
}: {
    product: ContentProduct;
    releases: LibraryContent[];
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={product.name} />

            <PageContainer>
                <PageHeader
                    title={product.name}
                    description={`${product.bpc} · ${product.category}`}
                    back={{
                        href: contentLibrary(),
                        label: t('content_library.title'),
                    }}
                    actions={
                        <Button asChild variant="outline">
                            <Link href={productShow(product.slug)}>
                                {t('partner_products.actions.view')}
                            </Link>
                        </Button>
                    }
                />

                <PagedList items={releases} pageKey="releases_page">
                    {(shown) => (
                        <div className="space-y-4" data-test="releases">
                            {shown.map((release) => (
                                <SectionCard
                                    key={release.id}
                                    title={release.title}
                                    description={new Date(
                                        release.published_at,
                                    ).toLocaleString(locale, {
                                        dateStyle: 'medium',
                                        timeStyle: 'short',
                                    })}
                                    badge={
                                        release.id === releases[0].id ? (
                                            <StatusPill
                                                tone="success"
                                                label={t(
                                                    'content_library.partner.latest',
                                                )}
                                            />
                                        ) : undefined
                                    }
                                >
                                    <BlockView blocks={release.blocks} />
                                </SectionCard>
                            ))}
                        </div>
                    )}
                </PagedList>
            </PageContainer>
        </>
    );
}

ContentLibraryProduct.layout = {
    breadcrumbs: [{ title: 'nav.content_library', href: contentLibrary() }],
};
