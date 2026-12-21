import { Head, router } from '@inertiajs/react';
import { CheckCheck, Library } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ProductRow } from '@/components/content-library/collection-parts';
import LibraryToolbar from '@/components/content-library/library-toolbar';
import PartnerCollection from '@/components/content-library/partner-collection';
import TablePagination from '@/components/data-table/table-pagination';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { forgetContentPages } from '@/hooks/use-content-page';
import { useOpenRows } from '@/hooks/use-open-rows';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import {
    askServer,
    countsLine,
    totalOf,
    whenLabel,
} from '@/lib/content-library';
import { index as contentLibrary, readAll } from '@/routes/content-library';
import type { Paginator } from '@/types';
import type { ContentPage, ContentProduct } from '@/types/content-library';

/**
 * The Partner's Content Library (D90, D92): every product with content on one
 * line, the most recently released first, opened in place.
 */
export default function ContentLibraryIndex({
    products,
    opened,
    focus,
    new_count: newCount,
}: {
    products: Paginator<ContentProduct>;
    /** The first page of each product the address says is open. */
    opened: Record<string, ContentPage>;
    /** What a notification points at, when it is not on this page. */
    focus: ContentProduct | null;
    new_count: number;
}) {
    const { t, locale } = useTranslation();
    const query = useTableQuery({
        only: ['products', 'opened', 'focus', 'new_count'],
    });
    const [open, toggle] = useOpenRows();
    const release =
        typeof window === 'undefined'
            ? null
            : new URLSearchParams(window.location.search).get('release');
    // What was used since the server last counted, by product.
    const [used, setUsed] = useState<Record<string, number>>({});

    useEffect(() => setUsed({}), [products]);

    // A notification leads to its product, wherever it stands on the page.
    useEffect(() => {
        if (release !== null) {
            document
                .querySelector('[data-open-product]')
                ?.scrollIntoView({ block: 'center' });
        }
        // Once, on arriving.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const rows = focus === null ? products.data : [focus, ...products.data];
    const usedInAll = Object.values(used).reduce((sum, one) => sum + one, 0);
    const left = Math.max(0, newCount - usedInAll);
    const narrowed =
        query.search !== '' ||
        ['group', 'from', 'to', 'new'].some((key) => query.getFilter(key));

    /** The server counts a ZIP's items as it is saved, a moment from now. */
    const countAgain = () =>
        window.setTimeout(
            () => router.reload({ only: ['products', 'new_count'] }),
            1500,
        );

    const markAllRead = async () => {
        try {
            const { message } = await askServer<{ message: string }>(
                readAll.url(),
                { method: 'POST' },
            );
            forgetContentPages();
            toast.success(message);
            router.reload({ only: ['products', 'opened', 'new_count'] });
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
                        left > 0 && (
                            <StatusPill
                                tone="info"
                                label={t('content_library.new_count', {
                                    count: left,
                                })}
                            />
                        )
                    }
                    actions={
                        left > 0 && (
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

                <LibraryToolbar query={query} />

                {rows.length === 0 ? (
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
                    <div className="bg-card overflow-hidden rounded-xl border shadow-xs">
                        <ul className="divide-y" data-test="content-products">
                            {rows.map((product) => {
                                const isOpen = open.has(product.slug);
                                const fresh = Math.max(
                                    0,
                                    product.new_count -
                                        (used[product.slug] ?? 0),
                                );

                                return (
                                    <ProductRow
                                        key={product.slug}
                                        name={product.name}
                                        bpc={product.bpc}
                                        image={product.image}
                                        open={isOpen}
                                        onToggle={() => toggle(product.slug)}
                                        detail={countsLine(product.counts, t)}
                                        badges={
                                            fresh > 0 && (
                                                <StatusPill
                                                    tone="info"
                                                    label={t(
                                                        'content_library.new_count',
                                                        { count: fresh },
                                                    )}
                                                />
                                            )
                                        }
                                        aside={
                                            <time dateTime={product.latest_at}>
                                                {whenLabel(
                                                    product.latest_at,
                                                    locale,
                                                    t,
                                                )}
                                            </time>
                                        }
                                    >
                                        <div data-open-product="">
                                            <PartnerCollection
                                                slug={product.slug}
                                                total={totalOf(product.counts)}
                                                initial={opened[product.slug]}
                                                release={release}
                                                onArchived={countAgain}
                                                onSeen={() =>
                                                    setUsed((now) => ({
                                                        ...now,
                                                        [product.slug]:
                                                            (now[
                                                                product.slug
                                                            ] ?? 0) + 1,
                                                    }))
                                                }
                                            />
                                        </div>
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
        </>
    );
}

ContentLibraryIndex.layout = {
    breadcrumbs: [{ title: 'nav.content_library', href: contentLibrary() }],
};
