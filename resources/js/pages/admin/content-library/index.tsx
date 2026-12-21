import { Head, Link, router } from '@inertiajs/react';
import { Library, Plus } from 'lucide-react';
import { useEffect } from 'react';
import {
    LibraryCard,
    ListHead,
    ProductRow,
} from '@/components/content-library/collection-parts';
import LibraryToolbar from '@/components/content-library/library-toolbar';
import TablePagination from '@/components/data-table/table-pagination';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import {
    countsLine,
    takeLibraryChanged,
    whenLabel,
} from '@/lib/content-library';
import { create } from '@/routes/admin/content-library';
import { show } from '@/routes/admin/content-library/products';
import type { Paginator } from '@/types';
import type {
    AdminContentProduct,
    ContentAbilities,
} from '@/types/content-library';

type Props = {
    products: Paginator<AdminContentProduct>;
    /** Pictures of before D92 nobody has said are posters or not. */
    to_review: number;
    can: ContentAbilities;
};

const CARRIED = ['status', 'review', 'from', 'to'];
const NARROWING = ['group', 'status', 'review', 'from', 'to'];

/** Figures from `xl` up; below it the line under the name says the same. */
const FIGURES =
    'hidden w-84 shrink-0 grid-cols-5 text-right text-sm tabular-nums xl:grid';

/**
 * The Content Library as staff manage it (D92): every product that has content on
 * one line, whatever stands in it. Each opens on a page of its own.
 */
export default function ContentLibraryIndex({
    products,
    to_review: toReview,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const query = useTableQuery({ only: ['products', 'to_review'] });

    // Back from a product where something was changed: the figures are behind.
    useEffect(() => {
        if (takeLibraryChanged()) {
            router.reload({ only: ['products', 'to_review'] });
        }
    }, []);

    const narrowing = NARROWING.map((key) => query.getFilter(key) ?? '').join(
        '|',
    );
    const narrowed = query.search !== '' || narrowing !== '||||';

    // What the list is narrowed to holds on the product's page too.
    const carried = Object.fromEntries(
        CARRIED.flatMap((key) => {
            const value = query.getFilter(key);

            return value === undefined ? [] : [[key, value]];
        }),
    );

    return (
        <>
            <Head title={t('content_library.title')} />

            <PageContainer>
                <PageHeader
                    title={t('content_library.title')}
                    description={t('content_library.description')}
                    actions={
                        can.publish && (
                            <Button size="sm" asChild>
                                <Link href={create()}>
                                    <Plus aria-hidden="true" />
                                    {t('content_library.admin.add')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {toReview > 0 && query.getFilter('review') !== '1' && (
                    <Notice tone="info">
                        <span className="flex flex-wrap items-center gap-x-3 gap-y-2">
                            {t('content_library.admin.review', {
                                count: toReview,
                            })}
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => query.setFilter('review', 1)}
                            >
                                {t('content_library.admin.review_show')}
                            </Button>
                        </span>
                    </Notice>
                )}

                <LibraryCard>
                    <div className="border-b p-3 sm:px-4">
                        <LibraryToolbar query={query} staff />
                    </div>
                    {products.data.length === 0 ? (
                        <EmptyState
                            icon={Library}
                            title={t(
                                narrowed
                                    ? 'content_library.no_matches'
                                    : 'content_library.admin.empty',
                            )}
                            description={t(
                                narrowed
                                    ? 'content_library.no_matches_help'
                                    : can.publish
                                      ? 'content_library.admin.empty_help'
                                      : 'content_library.admin.empty_read_only',
                            )}
                            action={
                                !narrowed && can.publish ? (
                                    <Button asChild>
                                        <Link href={create()}>
                                            <Plus aria-hidden="true" />
                                            {t('content_library.admin.add')}
                                        </Link>
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <>
                            <ListHead>
                                <span className="flex-1">
                                    {t('content_library.columns.product')}
                                </span>
                                <span
                                    className={FIGURES.replace('text-sm', '')}
                                >
                                    {[
                                        'videos',
                                        'posters',
                                        'images',
                                        'other',
                                        'total',
                                    ].map((column) => (
                                        <span key={column}>
                                            {t(
                                                `content_library.columns.${column}`,
                                            )}
                                        </span>
                                    ))}
                                </span>
                                <span className="text-right xl:w-28">
                                    {t('content_library.columns.latest')}
                                </span>
                                {/* As wide as the button and arrow of a row, in any language. */}
                                {can.publish && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className="invisible h-0 tracking-normal normal-case"
                                        asChild
                                    >
                                        <span>
                                            <Plus />
                                            {t('content_library.admin.add')}
                                        </span>
                                    </Button>
                                )}
                                <span className="w-5 shrink-0" />
                            </ListHead>
                            <ul
                                className="divide-y"
                                data-test="content-products"
                            >
                                {products.data.map((product) => {
                                    const {
                                        videos = 0,
                                        posters = 0,
                                        images = 0,
                                    } = product.counts;

                                    return (
                                        <ProductRow
                                            key={product.id}
                                            href={show(product.id, {
                                                query: carried,
                                            })}
                                            name={product.name}
                                            bpc={product.bpc}
                                            image={product.image}
                                            detail={countsLine(
                                                product.counts,
                                                t,
                                            )}
                                            // The figures beside it say the same there.
                                            detailClassName="xl:hidden"
                                            badges={
                                                product.waiting > 0 && (
                                                    <StatusPill
                                                        tone="neutral"
                                                        label={t(
                                                            'content_library.admin.waiting',
                                                            {
                                                                count: product.waiting,
                                                            },
                                                        )}
                                                    />
                                                )
                                            }
                                            aside={
                                                <span className="flex items-center gap-3">
                                                    <span className={FIGURES}>
                                                        {[
                                                            videos,
                                                            posters,
                                                            images,
                                                            product.total -
                                                                videos -
                                                                posters -
                                                                images,
                                                            product.total,
                                                        ].map(
                                                            (
                                                                figure,
                                                                column,
                                                            ) => (
                                                                <span
                                                                    key={column}
                                                                    className={
                                                                        column ===
                                                                        4
                                                                            ? 'text-foreground font-medium'
                                                                            : undefined
                                                                    }
                                                                >
                                                                    {figure}
                                                                </span>
                                                            ),
                                                        )}
                                                    </span>
                                                    <span className="text-right max-md:hidden xl:w-28">
                                                        {product.latest_at &&
                                                            whenLabel(
                                                                product.latest_at,
                                                                locale,
                                                                t,
                                                            )}
                                                    </span>
                                                </span>
                                            }
                                            actions={
                                                can.publish && (
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        asChild
                                                    >
                                                        <Link
                                                            href={create({
                                                                query: {
                                                                    product:
                                                                        product.id,
                                                                },
                                                            })}
                                                            aria-label={`${t('content_library.admin.add')}: ${product.name}`}
                                                        >
                                                            <Plus aria-hidden="true" />
                                                            <span className="max-sm:sr-only">
                                                                {t(
                                                                    'content_library.admin.add',
                                                                )}
                                                            </span>
                                                        </Link>
                                                    </Button>
                                                )
                                            }
                                        />
                                    );
                                })}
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

ContentLibraryIndex.layout = {
    breadcrumbs: [{ title: 'nav.content_library' }],
};
