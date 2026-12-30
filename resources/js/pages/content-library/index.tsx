import { CheckCheck, Library } from '@/components/icons';
import { RestrictedPage } from '@/components/restrictions/restricted-state';
import type { RestrictedPageProp } from '@/lib/restrictions';
import type { ComponentProps } from 'react';
import { Head, router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import {
    CountFigures,
    hasOther,
    LibraryCard,
    ListHead,
    ProductRow,
} from '@/components/content-library/collection-parts';
import LibraryToolbar from '@/components/content-library/library-toolbar';
import TablePagination from '@/components/data-table/table-pagination';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import {
    askServer,
    countsLine,
    takeLibraryChanged,
    whenLabel,
} from '@/lib/content-library';
import {
    index as contentLibrary,
    readAll,
    show,
} from '@/routes/content-library';
import type { Paginator } from '@/types';
import type { ContentProduct } from '@/types/content-library';

/** How much there is of each kind, across the middle; under the name where it is narrow. */
const FIGURES = 'w-1/2 @4xl:grid';

/**
 * The Partner's Content Library (D90, D92): every product with content on one
 * line, the most recently released first. Each opens on a page of its own.
 */
function ContentLibraryIndexPage({
    products,
    new_count: newCount,
}: {
    products: Paginator<ContentProduct>;
    new_count: number;
}) {
    const { t, locale } = useTranslation();
    const query = useTableQuery({ only: ['products', 'new_count'] });

    // Back from a product where something was used: what is new has changed.
    useEffect(() => {
        if (takeLibraryChanged()) {
            router.reload({ only: ['products', 'new_count'] });
        }
    }, []);

    const other = hasOther(products.data.map((product) => product.counts));
    const narrowed =
        query.search !== '' ||
        ['group', 'from', 'to', 'new'].some((key) => query.getFilter(key));

    const markAllRead = async () => {
        try {
            const { message } = await askServer<{ message: string }>(
                readAll.url(),
                { method: 'POST' },
            );
            toast.success(message);
            router.reload({ only: ['products', 'new_count'] });
        } catch {
            toast.error(t('content_library.errors.failed'));
        }
    };

    return (
        <>
            <Head title={t('content_library.title')} />

            <PageContainer>
                <PageHeader
                    title={t('content_library.title')}
                    description={t('content_library.partner.description')}
                    meta={
                        newCount > 0 && (
                            <StatusPill
                                tone="info"
                                label={t('content_library.new_count', {
                                    count: newCount,
                                })}
                            />
                        )
                    }
                    actions={
                        newCount > 0 && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => void markAllRead()}
                            >
                                <CheckCheck aria-hidden="true" />
                                {t('content_library.partner.read_all')}
                            </Button>
                        )
                    }
                />

                <LibraryCard>
                    <div className="border-b p-3 sm:px-4">
                        <LibraryToolbar query={query} />
                    </div>
                    {products.data.length === 0 ? (
                        <EmptyState
                            icon={Library}
                            title={t(
                                narrowed
                                    ? 'content_library.no_matches'
                                    : 'content_library.partner.empty',
                            )}
                            description={t(
                                narrowed
                                    ? 'content_library.no_matches_help'
                                    : 'content_library.partner.empty_help',
                            )}
                        />
                    ) : (
                        <>
                            <ListHead>
                                <span className="flex-1">
                                    {t('content_library.columns.product')}
                                </span>
                                <CountFigures
                                    other={other}
                                    className={FIGURES}
                                />
                                <span className="w-28 text-right">
                                    {t('content_library.columns.latest')}
                                </span>
                                <span className="w-5" />
                            </ListHead>
                            <ul
                                className="divide-y"
                                data-test="content-products"
                            >
                                {products.data.map((product) => (
                                    <ProductRow
                                        key={product.slug}
                                        href={show(product.slug)}
                                        name={product.name}
                                        bpc={product.bpc}
                                        image={product.image}
                                        detail={countsLine(product.counts, t)}
                                        // The figures beside it say the same there.
                                        detailClassName="@4xl:hidden"
                                        figures={
                                            <CountFigures
                                                counts={product.counts}
                                                other={other}
                                                className={FIGURES}
                                            />
                                        }
                                        badges={
                                            product.new_count > 0 && (
                                                <StatusPill
                                                    tone="info"
                                                    label={t(
                                                        'content_library.new_count',
                                                        {
                                                            count: product.new_count,
                                                        },
                                                    )}
                                                />
                                            )
                                        }
                                        aside={
                                            <time
                                                dateTime={product.latest_at}
                                                className="block text-right md:w-28"
                                            >
                                                {whenLabel(
                                                    product.latest_at,
                                                    locale,
                                                    t,
                                                )}
                                            </time>
                                        }
                                    />
                                ))}
                            </ul>
                            <TablePagination
                                paginator={products}
                                onPageChange={query.goToPage}
                            />
                        </>
                    )}
                </LibraryCard>
            </PageContainer>
        </>
    );
}

/**
 * Restricted by staff (D137), the page holds only the locked state, under its
 * own heading; none of its data was sent.
 */
export default function ContentLibraryIndex(
    props: ComponentProps<typeof ContentLibraryIndexPage> & {
        restricted?: RestrictedPageProp;
    },
) {
    const { t } = useTranslation();

    if (props.restricted) {
        return (
            <RestrictedPage
                title={t('content_library.title')}
                restriction={props.restricted}
            />
        );
    }

    return <ContentLibraryIndexPage {...props} />;
}

ContentLibraryIndex.layout = {
    breadcrumbs: [{ title: 'nav.content_library', href: contentLibrary() }],
};
