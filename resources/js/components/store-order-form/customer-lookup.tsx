import { History, Search } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import type { AddressPlace } from '@/components/address-book/area-picker';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import matchesShape from '@/skeletons/customer-matches.json';

/** A saved address as the order form takes it. */
export type OrderFormAddress = {
    place: AddressPlace | null;
    line1: string;
    postcode: string;
};

/** An earlier customer of the storefront, with the address of their latest order. */
export type EarlierCustomer = {
    id: string;
    name: string;
    mobile: string;
    email: string | null;
    last_order_at: string | null;
    address: OrderFormAddress | null;
};

/**
 * Find an earlier customer of the chosen storefront by name or mobile number,
 * and fill the order from them: their details and the address of their latest
 * order. Typing asks the server after a short pause; arrow keys, Enter and
 * Escape work.
 */
export default function CustomerLookup({
    searchUrl,
    disabled,
    onPick,
}: {
    /** Builds the request for a term; the answer is `{ data: EarlierCustomer[] }`. */
    searchUrl: (term: string) => string;
    disabled: boolean;
    onPick: (customer: EarlierCustomer) => void;
}) {
    const { t, locale } = useTranslation();
    const listId = useId();
    const box = useRef<HTMLDivElement>(null);
    const [term, setTerm] = useState('');
    const [open, setOpen] = useState(false);
    const [results, setResults] = useState<EarlierCustomer[]>([]);
    const [loading, setLoading] = useState(false);
    const [active, setActive] = useState(0);

    useEffect(() => {
        if (!open || disabled || term.trim().length < 2) {
            setResults([]);

            return;
        }

        // From the first letters on, not from when the server is asked: until
        // then the list said there was nobody.
        setLoading(true);

        let current = true;
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(searchUrl(term.trim()), {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const body = (await response.json()) as {
                    data: EarlierCustomer[];
                };

                if (current) {
                    setResults(body.data);
                    setActive(0);
                }
            } catch {
                if (current) {
                    setResults([]);
                }
            } finally {
                if (current) {
                    setLoading(false);
                }
            }
        }, 250);

        return () => {
            current = false;
            window.clearTimeout(timer);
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

    const choose = (customer: EarlierCustomer) => {
        onPick(customer);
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

    const date = (iso: string) =>
        new Date(iso).toLocaleDateString(locale === 'bn' ? 'bn-BD' : 'en-GB', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
        });

    return (
        <div ref={box} className="relative grid gap-2">
            <Label htmlFor="new-order-customer-search">
                {t('store_orders.create.customer_search')}
            </Label>
            <div className="relative">
                <Search
                    className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                    aria-hidden="true"
                />
                <Input
                    id="new-order-customer-search"
                    role="combobox"
                    aria-expanded={open}
                    aria-controls={listId}
                    aria-autocomplete="list"
                    autoComplete="off"
                    className="pl-9"
                    placeholder={
                        disabled
                            ? t(
                                  'store_orders.create.customer_search_pick_store',
                              )
                            : t(
                                  'store_orders.create.customer_search_placeholder',
                              )
                    }
                    value={term}
                    disabled={disabled}
                    onChange={(event) => {
                        setTerm(event.target.value);
                        setOpen(true);
                    }}
                    onFocus={() => setOpen(true)}
                    onKeyDown={onKeyDown}
                    data-test="customer-lookup"
                />
            </div>

            {open && !disabled && term.trim().length >= 2 && (
                <FetchedSection
                    as="ul"
                    name="customer-matches"
                    shape={matchesShape as Shape}
                    // The last matches stay until the next ones are here.
                    content={loading && results.length === 0 ? null : results}
                    remember={results.length > 0}
                    id={listId}
                    role="listbox"
                    className="bg-popover text-popover-foreground absolute top-full z-50 mt-1 max-h-72 w-full overflow-y-auto rounded-md border shadow-md"
                >
                    {results.length === 0 ? (
                        <li className="text-muted-foreground px-3 py-2 text-sm">
                            {t('store_orders.create.customer_search_none')}
                        </li>
                    ) : (
                        results.map((customer, index) => (
                            <li
                                key={customer.id}
                                role="option"
                                aria-selected={index === active}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    choose(customer);
                                }}
                                onMouseEnter={() => setActive(index)}
                                className={cn(
                                    'flex cursor-pointer items-center gap-3 px-3 py-2 text-sm',
                                    index === active && 'bg-accent',
                                )}
                            >
                                <History
                                    className="text-muted-foreground size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate font-medium">
                                        {customer.name}
                                    </span>
                                    <span className="text-muted-foreground block truncate text-xs">
                                        {customer.mobile}
                                        {customer.address?.line1
                                            ? ` · ${customer.address.line1}`
                                            : ''}
                                    </span>
                                </span>
                                {customer.last_order_at && (
                                    <span className="text-muted-foreground shrink-0 text-xs">
                                        {t(
                                            'store_orders.create.customer_last_order',
                                            {
                                                date: date(
                                                    customer.last_order_at,
                                                ),
                                            },
                                        )}
                                    </span>
                                )}
                            </li>
                        ))
                    )}
                </FetchedSection>
            )}
        </div>
    );
}
