import { useEffect, useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { ImageOff, Search, X } from '@/components/icons';
import MoneyAmount from '@/components/money-amount';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';
import matchesShape from '@/skeletons/product-matches.json';

export type ProductOption = {
    sku: string;
    label: string;
    price: Money;
    /** The product's (or its variation's) photo, when it has one. */
    image?: string | null;
    /** Units left to sell, as the storefront's inventory answers; null when unknown. */
    stock?: number | null;
    /** The least it is sold in, on a wholesale order. */
    minimum?: number;
};

/**
 * A product picker you can type into.
 *
 * Typing asks the server for matching products (name or SKU) after a short
 * pause, so a storefront with thousands of products never loads them all. The
 * list shows each product's selling price as the server sent it. Arrow keys,
 * Enter and Escape work; a chosen product shows as a chip that clears with one
 * click.
 */
export default function ProductSearchSelect({
    value,
    selectedLabel,
    selected,
    onSelect,
    onClear,
    searchUrl,
    disabled,
    ariaLabel,
    inline = false,
}: {
    /** The chosen SKU, or an empty string. */
    value: string;
    /** What to call the chosen product. */
    selectedLabel: string | null;
    /**
     * The chosen product in full: shown as a product row (photo, name, SKU and
     * price) with a Change button, the way the search results show it.
     */
    selected?: ProductOption | null;
    onSelect: (option: ProductOption) => void;
    onClear: () => void;
    /** Builds the request for a search term; the answer is `{ data: ProductOption[] }`. */
    searchUrl: (term: string) => string;
    disabled?: boolean;
    ariaLabel: string;
    /**
     * Shows the results under the field, pushing what follows down, instead
     * of floating over it. Inside a dialog that scrolls, a floating list is
     * cut off by the dialog's edge; an inline one never is.
     */
    inline?: boolean;
}) {
    const { t } = useTranslation();
    const listId = useId();
    const box = useRef<HTMLDivElement>(null);
    const field = useRef<HTMLInputElement>(null);
    // Change was pressed: the search box takes the focus once it is shown.
    const focusSearch = useRef(false);
    const [term, setTerm] = useState('');
    const [open, setOpen] = useState(false);
    const [results, setResults] = useState<ProductOption[]>([]);
    const [loading, setLoading] = useState(false);
    const [active, setActive] = useState(0);

    useEffect(() => {
        if (!open || disabled) {
            return;
        }

        // From the first letter on, not from when the server is asked: until
        // then the list said there were no matches.
        setLoading(true);

        const search = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(searchUrl(term), {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: search.signal,
                });
                const body = (await response.json()) as {
                    data: ProductOption[];
                };

                if (!search.signal.aborted) {
                    setResults(body.data);
                    setActive(0);
                }
            } catch {
                if (!search.signal.aborted) {
                    setResults([]);
                }
            } finally {
                if (!search.signal.aborted) {
                    setLoading(false);
                }
            }
        }, 200);

        return () => {
            window.clearTimeout(timer);
            search.abort();
        };
    }, [open, term, disabled, searchUrl]);

    useEffect(() => {
        const close = (event: MouseEvent) => {
            if (!box.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, []);

    const choose = (option: ProductOption) => {
        onSelect(option);
        setTerm('');
        setOpen(false);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setActive((index) => Math.min(index + 1, results.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter' && open && results[active]) {
            event.preventDefault();
            choose(results[active]);
        } else if (event.key === 'Escape' && open) {
            event.stopPropagation();
            setOpen(false);
        }
    };

    useEffect(() => {
        if (value === '' && focusSearch.current) {
            focusSearch.current = false;
            field.current?.focus();
        }
    }, [value]);

    if (value !== '' && selected) {
        // On a phone the price moves under the name, so the name keeps room
        // to be read beside the photo and the Change button.
        return (
            <div
                className="bg-surface-subtle flex items-center gap-3 rounded-lg border p-2.5 text-sm max-sm:grid max-sm:grid-cols-[auto_minmax(0,1fr)_auto] max-sm:gap-y-1"
                data-test="product-search-selected"
            >
                <ProductThumb
                    src={selected.image ?? null}
                    label={selected.label}
                    className="size-11 rounded-lg max-sm:row-span-2"
                />
                <span className="min-w-0 flex-1 space-y-1">
                    <span className="block truncate font-medium">
                        {selected.label}
                    </span>
                    <span className="text-muted-foreground block font-mono text-xs">
                        {selected.sku}
                    </span>
                </span>
                <span className="shrink-0 text-end font-medium max-sm:col-start-2 max-sm:row-start-2 max-sm:text-start">
                    <MoneyAmount amount={selected.price} />
                </span>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => {
                        focusSearch.current = true;
                        onClear();
                    }}
                    disabled={disabled}
                    aria-label={`${t('store_orders.create.change')}: ${selected.label}`}
                    className="max-sm:col-start-3 max-sm:row-span-2 max-sm:row-start-1"
                >
                    {t('store_orders.create.change')}
                </Button>
            </div>
        );
    }

    if (value !== '') {
        return (
            <div className="border-input bg-surface-subtle flex h-9 items-center justify-between gap-2 rounded-lg border px-3 text-sm max-sm:h-10">
                <span className="min-w-0 truncate">
                    {selectedLabel ?? value}{' '}
                    <span className="text-muted-foreground text-xs">
                        ({value})
                    </span>
                </span>
                <button
                    type="button"
                    onClick={onClear}
                    disabled={disabled}
                    className="text-muted-foreground hover:text-foreground shrink-0 pointer-coarse:-me-2 pointer-coarse:rounded-md pointer-coarse:p-2"
                    aria-label={t('store_orders.create.change_product')}
                >
                    <X className="size-4" aria-hidden="true" />
                </button>
            </div>
        );
    }

    return (
        <div ref={box} className="relative">
            <Search
                className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                aria-hidden="true"
            />
            <Input
                ref={field}
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-label={ariaLabel}
                autoComplete="off"
                className="h-10 pl-9"
                placeholder={t('common.search.products')}
                title={t('store_orders.create.product_search')}
                value={term}
                disabled={disabled}
                onChange={(event) => {
                    setTerm(event.target.value);
                    setOpen(true);
                }}
                onFocus={() => setOpen(true)}
                onKeyDown={onKeyDown}
                data-test="product-search"
            />

            {open && !disabled && (
                <FetchedSection
                    as="ul"
                    name="product-matches"
                    shape={matchesShape as Shape}
                    // The last matches stay until the next ones are here.
                    content={loading && results.length === 0 ? null : results}
                    remember={results.length > 0}
                    id={listId}
                    role="listbox"
                    className={cn(
                        'bg-popover text-popover-foreground mt-1.5 max-h-80 w-full overflow-y-auto rounded-xl border p-1',
                        inline ? 'relative' : 'absolute z-50 shadow-lg',
                    )}
                >
                    {results.length === 0 ? (
                        <li className="text-muted-foreground px-3 py-3 text-sm">
                            {t('store_orders.create.no_products')}
                        </li>
                    ) : (
                        results.map((option, index) => (
                            <li
                                key={option.sku}
                                role="option"
                                aria-selected={index === active}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    choose(option);
                                }}
                                onMouseEnter={() => setActive(index)}
                                className={cn(
                                    'flex cursor-pointer items-center gap-3 rounded-lg px-2.5 py-2 text-sm',
                                    index === active && 'bg-accent',
                                )}
                            >
                                <ProductThumb
                                    src={option.image ?? null}
                                    label={option.label}
                                    className="size-11 rounded-lg"
                                />
                                <span className="min-w-0 flex-1 space-y-1">
                                    <span className="block truncate font-medium">
                                        {option.label}
                                    </span>
                                    <span className="flex flex-wrap items-center gap-2">
                                        <span className="text-muted-foreground font-mono text-xs">
                                            {option.sku}
                                        </span>
                                        {typeof option.stock === 'number' && (
                                            <StatusPill
                                                tone={
                                                    option.stock > 0
                                                        ? 'success'
                                                        : 'danger'
                                                }
                                                label={
                                                    option.stock > 0
                                                        ? t(
                                                              'store_orders.create.in_stock',
                                                              {
                                                                  count: option.stock,
                                                              },
                                                          )
                                                        : t(
                                                              'store_orders.create.out_of_stock',
                                                          )
                                                }
                                            />
                                        )}
                                    </span>
                                </span>
                                <span className="shrink-0 text-end font-medium">
                                    <MoneyAmount amount={option.price} />
                                </span>
                            </li>
                        ))
                    )}
                </FetchedSection>
            )}
        </div>
    );
}

/** A product's small photo, or a quiet placeholder when it has none. */
export function ProductThumb({
    src,
    label,
    className,
}: {
    src: string | null;
    label: string;
    className?: string;
}) {
    // A photo that cannot be fetched shows the same mark as no photo at all.
    const [failed, setFailed] = useState<string | null>(null);

    return src && failed !== src ? (
        <img
            src={src}
            alt=""
            title={label}
            loading="lazy"
            onError={() => setFailed(src)}
            className={cn(
                'bg-muted size-10 shrink-0 rounded-md border object-cover',
                className,
            )}
        />
    ) : (
        <span
            aria-hidden="true"
            className={cn(
                'bg-muted text-muted-foreground flex size-10 shrink-0 items-center justify-center rounded-md border',
                className,
            )}
        >
            <ImageOff className="size-4" />
        </span>
    );
}
