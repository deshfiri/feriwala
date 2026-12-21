import { Search } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { askServer } from '@/lib/content-library';
import { cn } from '@/lib/utils';
import { ProductPhoto } from '@/pages/catalog/products';
import { products as findProducts } from '@/routes/admin/content-library';
import type { UploadProduct } from '@/types/content-library';

/** A product as it is recognised: photo, name, BPC and how much it has already. */
export function ProductLine({ product }: { product: UploadProduct }) {
    const { t } = useTranslation();

    return (
        <span className="flex min-w-0 flex-1 items-center gap-3">
            <span className="bg-muted size-11 shrink-0 overflow-hidden rounded-lg border">
                <ProductPhoto url={product.image} compact label="" />
            </span>
            <span className="min-w-0">
                <span className="line-clamp-2 text-sm leading-5 font-medium">
                    {product.name}
                </span>
                <span className="text-muted-foreground block text-xs leading-5">
                    <span className="font-mono">{product.bpc}</span>
                    {' · '}
                    {t('content_library.counted.contents', {
                        count: product.existing,
                    })}
                </span>
            </span>
        </span>
    );
}

/**
 * A product found by any part of its name or BPC. The server searches, a moment
 * after the typing stops; the arrows, Enter and Escape work as in any list.
 */
export default function ProductSelect({
    onSelect,
    onCancel,
    autoFocus = false,
}: {
    onSelect: (product: UploadProduct) => void;
    /** Escape with the list shut: keep the product there was. */
    onCancel?: () => void;
    autoFocus?: boolean;
}) {
    const { t } = useTranslation();
    const listId = useId();
    const box = useRef<HTMLDivElement>(null);
    const [term, setTerm] = useState('');
    const [open, setOpen] = useState(autoFocus);
    const [found, setFound] = useState<UploadProduct[] | null>(null);
    const [failed, setFailed] = useState(false);
    const [active, setActive] = useState(0);

    useEffect(() => {
        if (!open) {
            return;
        }

        const stop = new AbortController();
        const timer = setTimeout(
            () => {
                askServer<{ data: UploadProduct[] }>(
                    findProducts.url({ query: { q: term.trim() } }),
                    { signal: stop.signal },
                ).then(
                    ({ data }) => {
                        setFound(data);
                        setFailed(false);
                        setActive(0);
                    },
                    () => !stop.signal.aborted && setFailed(true),
                );
            },
            term === '' ? 0 : 250,
        );

        return () => {
            clearTimeout(timer);
            stop.abort();
        };
    }, [open, term]);

    useEffect(() => {
        const close = (event: MouseEvent) => {
            if (!box.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);

        return () => document.removeEventListener('mousedown', close);
    }, []);

    const onKeyDown = (event: KeyboardEvent) => {
        const last = (found?.length ?? 0) - 1;

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setOpen(true);
            setActive((now) =>
                Math.max(
                    0,
                    Math.min(last, now + (event.key === 'ArrowDown' ? 1 : -1)),
                ),
            );
        } else if (event.key === 'Enter' && open && found?.[active]) {
            event.preventDefault();
            onSelect(found[active]);
        } else if (event.key === 'Escape') {
            if (open) {
                setOpen(false);
            } else {
                onCancel?.();
            }
        }
    };

    useEffect(() => {
        document
            .getElementById(`${listId}-${active}`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [active, listId]);

    return (
        <div ref={box} className="relative">
            <Search
                className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                aria-hidden="true"
            />
            <Input
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-activedescendant={
                    open && found?.[active] ? `${listId}-${active}` : undefined
                }
                aria-label={t('content_library.form.select_product')}
                placeholder={t('content_library.form.search')}
                autoComplete="off"
                autoFocus={autoFocus}
                value={term}
                onFocus={() => setOpen(true)}
                onChange={(event) => {
                    setTerm(event.target.value);
                    setOpen(true);
                }}
                onKeyDown={onKeyDown}
                className="h-10 pl-9"
            />
            {open && (
                <ul
                    id={listId}
                    role="listbox"
                    className="bg-popover absolute z-30 mt-1 max-h-80 w-full overflow-y-auto rounded-lg border p-1 shadow-md"
                >
                    {failed || found === null || found.length === 0 ? (
                        <li className="text-muted-foreground px-3 py-4 text-center text-sm">
                            {t(
                                failed
                                    ? 'content_library.load_failed'
                                    : found === null
                                      ? 'content_library.form.searching'
                                      : 'content_library.form.no_product_found',
                            )}
                        </li>
                    ) : (
                        found.map((product, index) => (
                            <li
                                key={product.id}
                                id={`${listId}-${index}`}
                                role="option"
                                aria-selected={index === active}
                                onMouseEnter={() => setActive(index)}
                                onClick={() => onSelect(product)}
                                className={cn(
                                    'cursor-pointer rounded-md px-2 py-1.5',
                                    index === active && 'bg-accent',
                                )}
                            >
                                <ProductLine product={product} />
                            </li>
                        ))
                    )}
                </ul>
            )}
        </div>
    );
}
