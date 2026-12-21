import { Head, Link } from '@inertiajs/react';
import { Library, Search } from 'lucide-react';
import TablePagination from '@/components/data-table/table-pagination';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import { Input } from '@/components/ui/input';
import { useFullRows } from '@/hooks/use-full-rows';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { ProductPhoto } from '@/pages/catalog/products';
import {
    index as contentLibrary,
    show as contentShow,
} from '@/routes/content-library';
import type { Paginator } from '@/types';
import type { ContentProductCard } from '@/types/content-library';

/**
 * The Partner's Content Library: every product with content, the most recently
 * released first, found by its name or BPC. A card opens that product's content.
 */
export default function ContentLibraryIndex({
    products,
    filters,
}: {
    products: Paginator<ContentProductCard>;
    filters: { search: string };
}) {
    const { t, locale } = useTranslation();
    const { search, setSearch, goToPage } = useTableQuery({
        only: ['products', 'filters'],
    });
    useFullRows(products.per_page);

    return (
        <>
            <Head title={t('content_library.title')} />

            <PageContainer>
                <PageHeader
                    title={t('content_library.title')}
                    description={t('content_library.partner.description')}
                />

                <div className="relative max-w-md">
                    <Search
                        className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2"
                        aria-hidden="true"
                    />
                    <Input
                        type="search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={t('content_library.partner.search')}
                        aria-label={t('content_library.partner.search')}
                        className="pl-8"
                    />
                </div>

                {products.data.length === 0 ? (
                    <EmptyState
                        icon={Library}
                        title={t(
                            filters.search !== ''
                                ? 'content_library.no_matches'
                                : 'content_library.partner.empty',
                        )}
                        description={t(
                            filters.search !== ''
                                ? 'content_library.partner.no_matches_help'
                                : 'content_library.partner.empty_help',
                        )}
                    />
                ) : (
                    <div className="space-y-4">
                        <ul
                            className="grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5"
                            data-test="content-products"
                        >
                            {products.data.map((product) => (
                                <li key={product.slug} className="flex min-w-0">
                                    <Link
                                        href={contentShow(product.slug)}
                                        className="bg-card hover:border-primary/40 focus-visible:ring-ring flex w-full min-w-0 flex-col overflow-hidden rounded-xl border shadow-xs transition-colors focus-visible:ring-2 focus-visible:outline-none"
                                    >
                                        <span className="bg-muted block aspect-square w-full overflow-hidden">
                                            <ProductPhoto
                                                url={product.image}
                                                label={t(
                                                    'catalog.browse.no_image',
                                                )}
                                            />
                                        </span>
                                        <span className="flex flex-1 flex-col gap-3 p-3">
                                            <span className="min-w-0 space-y-1">
                                                <span className="text-muted-foreground block truncate font-mono text-[11px]">
                                                    {product.bpc}
                                                </span>
                                                <span className="line-clamp-2 text-sm leading-5 font-semibold">
                                                    {product.name}
                                                </span>
                                            </span>
                                            <span className="mt-auto space-y-1 border-t pt-2.5">
                                                <span className="line-clamp-2 text-sm leading-5">
                                                    {product.latest_title}
                                                </span>
                                                <span className="text-muted-foreground flex flex-wrap justify-between gap-x-2 text-xs">
                                                    <time
                                                        dateTime={
                                                            product.latest_at
                                                        }
                                                    >
                                                        {new Date(
                                                            product.latest_at,
                                                        ).toLocaleDateString(
                                                            locale,
                                                            {
                                                                dateStyle:
                                                                    'medium',
                                                            },
                                                        )}
                                                    </time>
                                                    <span>
                                                        {t(
                                                            product.releases_count ===
                                                                1
                                                                ? 'content_library.partner.one_release'
                                                                : 'content_library.partner.releases',
                                                            {
                                                                count: product.releases_count,
                                                            },
                                                        )}
                                                    </span>
                                                </span>
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                        <TablePagination
                            paginator={products}
                            onPageChange={goToPage}
                        />
                    </div>
                )}
            </PageContainer>
        </>
    );
}

ContentLibraryIndex.layout = {
    breadcrumbs: [{ title: 'nav.content_library', href: contentLibrary() }],
};
