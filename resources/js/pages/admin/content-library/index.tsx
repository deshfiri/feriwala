import { Head, Link, router } from '@inertiajs/react';
import {
    BarChart3,
    History,
    Library,
    MoreHorizontal,
    Plus,
    Upload,
} from 'lucide-react';
import { useState } from 'react';
import AdminCollection from '@/components/content-library/admin-collection';
import { ProductRow } from '@/components/content-library/collection-parts';
import LibraryToolbar from '@/components/content-library/library-toolbar';
import {
    DownloadStatistics,
    ReleaseHistory,
} from '@/components/content-library/product-sheets';
import TablePagination from '@/components/data-table/table-pagination';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { forgetContentPages } from '@/hooks/use-content-page';
import { useOpenRows } from '@/hooks/use-open-rows';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { countsLine, whenLabel } from '@/lib/content-library';
import { create } from '@/routes/admin/content-library';
import type { Paginator } from '@/types';
import type {
    AdminContentPage,
    AdminContentProduct,
    ContentAbilities,
    ContentTypes,
} from '@/types/content-library';

type Props = {
    products: Paginator<AdminContentProduct>;
    /** The first page of each product the address says is open. */
    opened: Record<string, AdminContentPage>;
    /** Pictures of before D92 nobody has said are posters or not. */
    to_review: number;
    types: ContentTypes;
    accepts: string[];
    can: ContentAbilities;
};

const NARROWING = ['group', 'status', 'review', 'from', 'to'];

/** Figures from `xl` up; below it the line under the name says the same. */
const FIGURES =
    'hidden w-84 shrink-0 grid-cols-5 text-right text-sm tabular-nums xl:grid';

/**
 * The Content Library as staff manage it (D92): every product that has content on
 * one line, whatever stands in it, opened in place.
 */
export default function ContentLibraryIndex({
    products,
    opened,
    to_review: toReview,
    types,
    accepts,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const query = useTableQuery({ only: ['products', 'opened', 'to_review'] });
    const [open, toggle] = useOpenRows();
    const [history, setHistory] = useState<AdminContentProduct | null>(null);
    const [numbers, setNumbers] = useState<AdminContentProduct | null>(null);
    // An opened product asks for its content again when a filter changes, or when
    // its releases were changed beside it.
    const [turn, setTurn] = useState(0);
    const narrowing = NARROWING.map((key) => query.getFilter(key) ?? '').join(
        '|',
    );
    const narrowed = query.search !== '' || narrowing !== '||||';

    const refresh = () =>
        router.reload({ only: ['products', 'opened', 'to_review'] });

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
                                    <Upload aria-hidden="true" />
                                    {t('content_library.admin.upload')}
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

                <LibraryToolbar query={query} staff />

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
                                        <Upload aria-hidden="true" />
                                        {t('content_library.admin.upload')}
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="bg-card overflow-hidden rounded-xl border shadow-xs">
                        <div
                            aria-hidden="true"
                            className="text-muted-foreground hidden items-center gap-3 border-b px-4 py-2 text-xs font-medium xl:flex"
                        >
                            <span className="flex-1">
                                {t('content_library.columns.product')}
                            </span>
                            <span className={FIGURES.replace('text-sm', '')}>
                                {[
                                    'videos',
                                    'posters',
                                    'images',
                                    'other',
                                    'total',
                                ].map((column) => (
                                    <span key={column}>
                                        {t(`content_library.columns.${column}`)}
                                    </span>
                                ))}
                            </span>
                            <span className="w-28 text-right">
                                {t('content_library.columns.latest')}
                            </span>
                            <span className="w-50" />
                        </div>
                        <ul className="divide-y" data-test="content-products">
                            {products.data.map((product) => {
                                const {
                                    videos = 0,
                                    posters = 0,
                                    images = 0,
                                } = product.counts;

                                return (
                                    <ProductRow
                                        key={product.id}
                                        name={product.name}
                                        bpc={product.bpc}
                                        image={product.image}
                                        open={open.has(product.id)}
                                        onToggle={() => toggle(product.id)}
                                        detail={countsLine(product.counts, t)}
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
                                                    ].map((figure, column) => (
                                                        <span
                                                            key={column}
                                                            className={
                                                                column === 4
                                                                    ? 'text-foreground font-medium'
                                                                    : undefined
                                                            }
                                                        >
                                                            {figure}
                                                        </span>
                                                    ))}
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
                                            <>
                                                {can.publish && (
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        className="xl:w-33"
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
                                                )}
                                                <DropdownMenu>
                                                    <DropdownMenuTrigger
                                                        asChild
                                                    >
                                                        <Button
                                                            size="icon"
                                                            variant="ghost"
                                                            className="size-8"
                                                            aria-label={`${t('content_library.actions.more')}: ${product.name}`}
                                                        >
                                                            <MoreHorizontal />
                                                        </Button>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent align="end">
                                                        <DropdownMenuItem
                                                            onSelect={() =>
                                                                setHistory(
                                                                    product,
                                                                )
                                                            }
                                                        >
                                                            <History aria-hidden="true" />
                                                            {t(
                                                                'content_library.admin.history',
                                                            )}
                                                        </DropdownMenuItem>
                                                        <DropdownMenuItem
                                                            onSelect={() =>
                                                                setNumbers(
                                                                    product,
                                                                )
                                                            }
                                                        >
                                                            <BarChart3 aria-hidden="true" />
                                                            {t(
                                                                'content_library.admin.statistics',
                                                            )}
                                                        </DropdownMenuItem>
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                            </>
                                        }
                                    >
                                        <AdminCollection
                                            key={`${narrowing}:${turn}`}
                                            productId={product.id}
                                            productName={product.name}
                                            total={product.total}
                                            initial={
                                                turn === 0
                                                    ? opened[product.id]
                                                    : undefined
                                            }
                                            types={types}
                                            accepts={accepts}
                                            can={can}
                                            onChanged={refresh}
                                        />
                                    </ProductRow>
                                );
                            })}
                        </ul>
                        <TablePagination
                            paginator={products}
                            onPageChange={query.goToPage}
                        />
                    </div>
                )}
            </PageContainer>

            <ReleaseHistory
                product={history}
                can={can}
                onClose={() => setHistory(null)}
                onChanged={() => {
                    forgetContentPages();
                    setTurn((now) => now + 1);
                    refresh();
                }}
            />
            <DownloadStatistics
                product={numbers}
                onClose={() => setNumbers(null)}
            />
        </>
    );
}

ContentLibraryIndex.layout = {
    breadcrumbs: [{ title: 'nav.content_library' }],
};
