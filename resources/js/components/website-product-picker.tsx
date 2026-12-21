import { router } from '@inertiajs/react';
import { Plus, Search } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { ProductThumb } from '@/components/product-search-select';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import StatusPill from '@/components/status-pill';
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
import productPickerShape from '@/skeletons/product-picker.json';

export type ProductCandidate = {
    id: string;
    name: string;
    sku: string | null;
    image: string | null;
    /** Already sold on this storefront. */
    selected: boolean;
};

/**
 * Adding catalogue products to a partner's storefront, for platform staff: the
 * right-hand panel every other product list in Banij is picked from (owner,
 * 2026-12-21). It opens already listing products, those not on the shop yet
 * first; typing narrows them, and "Add" puts one on the shop with the panel
 * left open for the next.
 *
 * The server lists only what the partner could have chosen themselves, and
 * adding goes through the same checks as the partner's own: every refusal is
 * the server's, shown on the product it is about.
 */
export default function WebsiteProductPicker({
    onClose,
    searchUrl,
    storeUrl,
}: {
    onClose: () => void;
    /** Takes `q`, `page` and `added`; answers `{ data, has_more }`. */
    searchUrl: string;
    storeUrl: string;
}) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [products, setProducts] = useState<ProductCandidate[] | null>(null);
    const [hasMore, setHasMore] = useState(false);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const [adding, setAdding] = useState<string | null>(null);
    const [refused, setRefused] = useState<{
        id: string;
        message: string;
    } | null>(null);
    // Added since the panel opened. The server leaves these where they were in
    // the list, so the next page follows on from this one.
    const added = useRef<string[]>([]);

    useEffect(() => {
        const controller = new AbortController();
        // Typing waits a moment; the first list and "Load more" do not.
        const timer = window.setTimeout(
            async () => {
                setFailed(false);
                setLoading(true);

                const params = new URLSearchParams({
                    q: query.trim(),
                    page: String(page),
                });
                added.current.forEach((id) => params.append('added[]', id));

                try {
                    const response = await fetch(
                        `${searchUrl}?${params.toString()}`,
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
                        data: ProductCandidate[];
                        has_more: boolean;
                    };

                    setProducts((current) =>
                        page === 1
                            ? body.data
                            : [...(current ?? []), ...body.data],
                    );
                    setHasMore(body.has_more);
                    setLoading(false);
                } catch (error) {
                    if ((error as Error).name !== 'AbortError') {
                        setFailed(true);
                        setLoading(false);
                    }
                }
            },
            query === '' || page > 1 ? 0 : 300,
        );

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [query, page, searchUrl]);

    const add = (product: ProductCandidate) =>
        router.post(
            storeUrl,
            { product: product.id },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => {
                    setAdding(product.id);
                    setRefused(null);
                },
                onSuccess: () => {
                    added.current.push(product.id);
                    setProducts(
                        (current) =>
                            current?.map((shown) =>
                                shown.id === product.id
                                    ? { ...shown, selected: true }
                                    : shown,
                            ) ?? null,
                    );
                },
                onError: (errors) =>
                    setRefused({
                        id: product.id,
                        message: Object.values(errors)[0] ?? '',
                    }),
                onFinish: () => setAdding(null),
            },
        );

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent side="right" className="w-full sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>
                        {t('website.products.picker_title')}
                    </SheetTitle>
                    <SheetDescription>
                        {t('website.products.picker_hint')}
                    </SheetDescription>
                </SheetHeader>

                <div className="relative mx-4">
                    <Search
                        className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                        aria-hidden="true"
                    />
                    <Input
                        type="search"
                        value={query}
                        onChange={(event) => {
                            setQuery(event.target.value);
                            setPage(1);
                        }}
                        placeholder={t('website.products.picker_search')}
                        aria-label={t('website.products.picker_search')}
                        maxLength={100}
                        className="pl-9"
                        autoFocus
                    />
                </div>

                <div
                    className="min-h-0 flex-1 space-y-3 overflow-y-auto px-4"
                    aria-live="polite"
                >
                    {failed && (
                        <p role="alert" className="text-danger text-sm">
                            {t('product_links.search.failed')}
                        </p>
                    )}

                    {!failed && products?.length === 0 && (
                        <p
                            className="text-muted-foreground text-sm"
                            data-test="picker-none"
                        >
                            {t('website.products.picker_none')}
                        </p>
                    )}

                    {!failed && products?.length !== 0 && (
                        <FetchedSection
                            as="ul"
                            name="website-product-picker"
                            shape={productPickerShape as Shape}
                            content={products}
                            className="divide-border divide-y rounded-lg border"
                            data-test="picker"
                        >
                            {products?.map((product) => (
                                <li
                                    key={product.id}
                                    className="flex items-center gap-3 p-3"
                                >
                                    <ProductThumb
                                        src={product.image}
                                        label={product.name}
                                        className="size-11 rounded-lg"
                                    />
                                    <div className="min-w-0 flex-1 space-y-0.5">
                                        <p className="truncate text-sm font-medium">
                                            {product.name}
                                        </p>
                                        {product.sku && (
                                            <p className="text-muted-foreground truncate font-mono text-xs">
                                                {product.sku}
                                            </p>
                                        )}
                                        {refused?.id === product.id && (
                                            <InputError
                                                message={refused.message}
                                            />
                                        )}
                                    </div>

                                    {product.selected ? (
                                        <StatusPill
                                            tone="success"
                                            label={t(
                                                'website.products.picker_added',
                                            )}
                                            className="shrink-0"
                                        />
                                    ) : (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            disabled={adding !== null}
                                            onClick={() => add(product)}
                                            aria-label={`${t('website.products.picker_add')}: ${product.name}`}
                                            data-test="picker-add"
                                        >
                                            {adding === product.id ? (
                                                <Spinner />
                                            ) : (
                                                <Plus aria-hidden="true" />
                                            )}
                                            {t('website.products.picker_add')}
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </FetchedSection>
                    )}

                    {hasMore && !failed && (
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
                    <Button type="button" onClick={onClose}>
                        {t('content_library.picker.done')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
