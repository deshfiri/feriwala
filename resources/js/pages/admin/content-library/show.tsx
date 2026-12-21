import { Head, Link } from '@inertiajs/react';
import { BarChart3, Plus, X } from 'lucide-react';
import { useState } from 'react';
import AdminReleases from '@/components/content-library/admin-releases';
import { ProductHeader } from '@/components/content-library/collection-parts';
import DownloadStatistics from '@/components/content-library/download-statistics';
import PageContainer from '@/components/page-container';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { create, index } from '@/routes/admin/content-library';
import { show } from '@/routes/admin/content-library/products';
import type {
    AdminContentPage,
    AdminContentProduct,
    ContentAbilities,
    ContentTypes,
} from '@/types/content-library';

/** What the list may have been narrowed to when the product was opened from it. */
const NARROWING = ['status', 'review', 'from', 'to'];

/** One product's content for staff, release by release: what waits, then the newest. */
export default function ContentLibraryProduct({
    product,
    contents,
    types,
    accepts,
    can,
}: {
    product: Pick<AdminContentProduct, 'id' | 'name' | 'bpc' | 'image'>;
    contents: AdminContentPage;
    types: ContentTypes;
    accepts: string[];
    can: ContentAbilities;
}) {
    const { t } = useTranslation();
    const [counts, setCounts] = useState(contents.counts);
    const [asking, setAsking] = useState(false);
    const [narrowed] = useState(
        () =>
            typeof window !== 'undefined' &&
            NARROWING.some((key) =>
                new URLSearchParams(window.location.search).has(key),
            ),
    );

    return (
        <>
            <Head title={product.name} />

            <PageContainer>
                <ProductHeader
                    back={index()}
                    name={product.name}
                    bpc={product.bpc}
                    image={product.image}
                    counts={counts}
                    actions={
                        <>
                            {narrowed && (
                                <Button size="sm" variant="ghost" asChild>
                                    <Link href={show(product.id)}>
                                        <X aria-hidden="true" />
                                        {t('content_library.filters.clear')}
                                    </Link>
                                </Button>
                            )}
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setAsking(true)}
                            >
                                <BarChart3 aria-hidden="true" />
                                {t('content_library.admin.statistics')}
                            </Button>
                            {can.publish && (
                                <Button size="sm" asChild>
                                    <Link
                                        href={create({
                                            query: { product: product.id },
                                        })}
                                    >
                                        <Plus aria-hidden="true" />
                                        {t('content_library.admin.add')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />
                <AdminReleases
                    productId={product.id}
                    productName={product.name}
                    contents={contents}
                    types={types}
                    accepts={accepts}
                    can={can}
                    onCounts={setCounts}
                />
            </PageContainer>

            <DownloadStatistics
                product={asking ? product : null}
                onClose={() => setAsking(false)}
            />
        </>
    );
}

ContentLibraryProduct.layout = {
    breadcrumbs: [{ title: 'nav.content_library', href: index() }],
};
