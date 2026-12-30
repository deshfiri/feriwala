import { useEffect, useState } from 'react';
import { Check, Plus, Search } from '@/components/icons';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import ProductSummary from '@/components/product-links/product-summary';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { ProductLinkSummary } from '@/types';
import productPickerShape from '@/skeletons/product-picker.json';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The Products chosen so far, in the order picked. */
    selected: ProductLinkSummary[];
    onChange: (next: ProductLinkSummary[]) => void;
    /** An endpoint taking `q` and `page` that lists every Product page by page. */
    searchUrl: string;
    /** Choose exactly one Product: picking a row selects it and closes the panel. */
    single?: boolean;
    /** Products that must not be offered, e.g. the one already being worked on. */
    excludeIds?: string[];
    title?: string;
    description?: string;
};

/**
 * A right-hand panel that opens already listing Products. Searching narrows the
 * list by BPC, title, SKU or barcode, "Load more" pages through all of them, and
 * each row toggles in or out of the selection, so any number of Products can be
 * chosen without leaving the panel.
 */
export default function ProductPickerSheet({
    open,
    onOpenChange,
    selected,
    onChange,
    searchUrl,
    single = false,
    excludeIds = [],
    title,
    description,
}: Props) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [results, setResults] = useState<ProductLinkSummary[] | null>(null);
    const [hasMore, setHasMore] = useState(false);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);

    // A new search starts again from the first page.
    useEffect(() => {
        setPage(1);
    }, [query, open]);

    useEffect(() => {
        if (!open) {
            setQuery('');
            setResults(null);
            setHasMore(false);
            setFailed(false);

            return;
        }

        const controller = new AbortController();
        // Typing waits a moment; the first, empty load and "load more" do not.
        const timer = window.setTimeout(
            async () => {
                setFailed(false);
                setLoading(true);

                if (page === 1) {
                    setResults(null);
                }

                try {
                    const response = await fetch(
                        `${searchUrl}?${new URLSearchParams({ q: query.trim(), page: String(page) }).toString()}`,
                        {
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                            signal: controller.signal,
                        },
                    );

                    if (!response.ok) {
                        throw new Error('listing failed');
                    }

                    const body = (await response.json()) as {
                        data: ProductLinkSummary[];
                        has_more: boolean;
                    };

                    setResults((current) =>
                        page === 1
                            ? body.data
                            : [...(current ?? []), ...body.data],
                    );
                    setHasMore(body.has_more);
                } catch (error) {
                    if ((error as Error).name !== 'AbortError') {
                        setFailed(true);
                    }
                } finally {
                    setLoading(false);
                }
            },
            query === '' || page > 1 ? 0 : 300,
        );

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [open, query, page, searchUrl]);

    const isSelected = (product: ProductLinkSummary) =>
        selected.some((candidate) => candidate.id === product.id);

    const toggle = (product: ProductLinkSummary) => {
        if (single) {
            onChange([product]);
            onOpenChange(false);

            return;
        }

        onChange(
            isSelected(product)
                ? selected.filter((candidate) => candidate.id !== product.id)
                : [...selected, product],
        );
    };

    const shown = (results ?? []).filter(
        (product) => !excludeIds.includes(product.id),
    );

    // Every listed Product that is not yet chosen, in one press.
    const selectAllShown = () =>
        onChange([
            ...selected,
            ...shown.filter((product) => !isSelected(product)),
        ]);

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>
                        {title ?? t('content_library.picker.title')}
                    </SheetTitle>
                    <SheetDescription className="sr-only">
                        {description ?? t('content_library.picker.description')}
                    </SheetDescription>
                </SheetHeader>

                <div className="flex items-center gap-2 px-4">
                    <div className="relative flex-1">
                        <Search
                            className="text-muted-foreground absolute top-2.5 left-3 size-4"
                            aria-hidden="true"
                        />
                        <Input
                            type="search"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder={t('common.search.products')}
                            title={t('product_links.search.placeholder')}
                            aria-label={t('product_links.search.placeholder')}
                            className="pl-9"
                            autoFocus
                        />
                    </div>
                    {!single && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={shown.length === 0}
                            onClick={selectAllShown}
                        >
                            {t('content_library.picker.select_all')}
                        </Button>
                    )}
                </div>

                <div
                    className="min-h-0 flex-1 space-y-2 overflow-y-auto px-4"
                    aria-live="polite"
                >
                    {failed && (
                        <p role="alert" className="text-danger text-sm">
                            {t('product_links.search.failed')}
                        </p>
                    )}

                    {results !== null && shown.length === 0 && (
                        <p className="text-muted-foreground text-sm">
                            {t('product_links.search.none')}
                        </p>
                    )}

                    {!failed && (results === null || shown.length > 0) && (
                        <FetchedSection
                            as="ul"
                            name="product-picker"
                            shape={productPickerShape as Shape}
                            content={results}
                            className="divide-border divide-y rounded-md border"
                        >
                            {shown.map((product) => (
                                <li key={product.id} className="p-3">
                                    <ProductSummary
                                        product={product}
                                        action={
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant={
                                                    isSelected(product)
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                                aria-pressed={isSelected(
                                                    product,
                                                )}
                                                onClick={() => toggle(product)}
                                            >
                                                {isSelected(product) ? (
                                                    <Check
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                ) : (
                                                    <Plus
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                )}
                                                {isSelected(product)
                                                    ? t(
                                                          'content_library.picker.selected',
                                                      )
                                                    : t(
                                                          'content_library.picker.select',
                                                      )}
                                            </Button>
                                        }
                                    />
                                </li>
                            ))}
                        </FetchedSection>
                    )}

                    {hasMore && (
                        <div className="flex justify-center pb-3">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={loading}
                                onClick={() =>
                                    setPage((current) => current + 1)
                                }
                            >
                                {loading && <Spinner />}
                                {t('content_library.picker.load_more')}
                            </Button>
                        </div>
                    )}
                </div>

                <SheetFooter>
                    <p className="text-muted-foreground me-auto self-center text-sm">
                        {single
                            ? ''
                            : t('content_library.picker.count', {
                                  count: selected.length,
                              })}
                    </p>
                    <Button type="button" onClick={() => onOpenChange(false)}>
                        {t('content_library.picker.done')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
