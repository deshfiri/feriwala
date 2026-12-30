import { useState } from 'react';
import { Check, Plus, Search, X } from '@/components/icons';
import { ProductThumb } from '@/components/product-search-select';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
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
import { usePickerList } from '@/hooks/use-picker-list';
import { useTranslation } from '@/hooks/use-translation';
import { matchesSearch } from '@/lib/search';
import { cn } from '@/lib/utils';
import productPickerShape from '@/skeletons/product-picker.json';
import type { CouponChoice } from '@/types/website';

/** How many chosen ones are listed before the rest wait behind "+3 more". */
const ROWS = 5;

type Props = {
    kind: 'products' | 'categories' | 'brands';
    picked: CouponChoice[];
    onChange: (next: CouponChoice[]) => void;
    /** The whole list, when the page already has it. */
    options?: CouponChoice[];
    /** Where the list is fetched from, page by page, when it does not. */
    searchUrl?: string;
    /** What the panel says under its title; a website coupon's own words by default. */
    description?: string;
    /** Ids the panel does not offer, such as those already in the opposite list. */
    unavailable?: string[];
    /** One thing only: picking it chooses it and closes the panel. */
    single?: boolean;
    /** The button's words, in place of "Choose products" and the like. */
    chooseLabel?: string;
};

/**
 * What a coupon is limited to. Products, categories and brands are all chosen
 * the same way (owner, 2026-12-21): a button that opens Banij's right-hand
 * panel, and the chosen ones in rows under it, as New order lists its products.
 * It sits in a two-column form: the button beside "Applies to", the rows below
 * both.
 */
export default function WebsiteCouponPicker(props: Props) {
    const { kind, picked, onChange, chooseLabel } = props;
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [all, setAll] = useState(false);
    const rows = all ? picked : picked.slice(0, ROWS);

    return (
        <>
            <Button
                type="button"
                variant="outline"
                className="self-end justify-self-start max-sm:w-full"
                onClick={() => setOpen(true)}
                data-test="coupon-choose"
            >
                <Plus aria-hidden="true" />
                {chooseLabel ?? t(`website.coupons.choose.${kind}`)}
            </Button>

            {picked.length > 0 && (
                <ul
                    className="divide-y rounded-lg border sm:col-span-2"
                    aria-label={t('content_library.picker.count', {
                        count: picked.length,
                    })}
                    data-test="coupon-picked"
                >
                    {rows.map((item) => (
                        <li
                            key={item.id}
                            className="flex items-center gap-3 py-1.5 pr-1.5 pl-3 text-sm"
                        >
                            {kind === 'products' && (
                                <ProductThumb
                                    src={item.image ?? null}
                                    label={item.name}
                                    className="size-9 rounded-lg"
                                />
                            )}
                            <span className="min-w-0 flex-1">
                                <span
                                    className="block truncate font-medium"
                                    title={item.name}
                                >
                                    {item.name}
                                </span>
                                {item.sku && (
                                    <span className="text-muted-foreground block truncate font-mono text-xs">
                                        {item.sku}
                                    </span>
                                )}
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="text-muted-foreground"
                                aria-label={t('website.coupons.remove_item', {
                                    name: item.name,
                                })}
                                onClick={() =>
                                    onChange(
                                        picked.filter(
                                            (chosen) => chosen.id !== item.id,
                                        ),
                                    )
                                }
                            >
                                <X aria-hidden="true" />
                            </Button>
                        </li>
                    ))}
                    {rows.length < picked.length && (
                        <li>
                            <button
                                type="button"
                                className="hover:bg-muted/60 focus-visible:ring-ring/50 w-full rounded-b-lg px-3 py-2.5 text-sm font-medium outline-none focus-visible:ring-[3px]"
                                onClick={() => setAll(true)}
                            >
                                {t('website.coupons.more_picked', {
                                    count: picked.length - rows.length,
                                })}
                            </button>
                        </li>
                    )}
                </ul>
            )}

            {open && <Panel {...props} onClose={() => setOpen(false)} />}
        </>
    );
}

function Panel({
    kind,
    picked,
    onChange,
    options,
    searchUrl,
    description,
    unavailable = [],
    single = false,
    chooseLabel,
    onClose,
}: Props & { onClose: () => void }) {
    const { t } = useTranslation();
    const list = usePickerList<CouponChoice>(searchUrl ?? null);
    const offered = (items: CouponChoice[] | null) =>
        items?.filter((item) => !unavailable.includes(item.id)) ?? null;
    const shown = offered(
        options
            ? options.filter((item) =>
                  matchesSearch(list.query, item.name, item.sku),
              )
            : list.items,
    );

    const isPicked = (item: CouponChoice) =>
        picked.some((chosen) => chosen.id === item.id);
    const unpicked = (shown ?? []).filter((item) => !isPicked(item));

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent side="right" className="w-full sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>
                        {chooseLabel ?? t(`website.coupons.choose.${kind}`)}
                    </SheetTitle>
                    <SheetDescription>
                        {description ?? t('website.coupons.section.scope_help')}
                    </SheetDescription>
                </SheetHeader>

                <div className="flex items-center gap-2 px-4 max-sm:flex-col max-sm:items-stretch">
                    <div className="relative min-w-0 flex-1">
                        <Search
                            className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                            aria-hidden="true"
                        />
                        <Input
                            type="search"
                            value={list.query}
                            onChange={(event) =>
                                list.search(event.target.value)
                            }
                            placeholder={t(`website.coupons.search_in.${kind}`)}
                            aria-label={t(`website.coupons.search_in.${kind}`)}
                            maxLength={120}
                            className="pl-9"
                            autoFocus
                        />
                    </div>
                    {!single && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="max-sm:h-10"
                            disabled={unpicked.length === 0}
                            onClick={() => onChange([...picked, ...unpicked])}
                        >
                            {t('content_library.picker.select_all')}
                        </Button>
                    )}
                </div>

                <div
                    className="min-h-0 flex-1 space-y-3 overflow-y-auto px-4"
                    aria-live="polite"
                >
                    {list.failed && (
                        <p role="alert" className="text-danger text-sm">
                            {t('product_links.search.failed')}
                        </p>
                    )}

                    {!list.failed && shown?.length === 0 && (
                        <p className="text-muted-foreground text-sm">
                            {t(
                                list.query.trim() === '' && kind !== 'products'
                                    ? `website.coupons.no_${kind}`
                                    : 'website.coupons.none_found',
                            )}
                        </p>
                    )}

                    {!list.failed && shown?.length !== 0 && (
                        <FetchedSection
                            as="ul"
                            name="website-coupon-picker"
                            shape={productPickerShape as Shape}
                            content={shown}
                            className="divide-border divide-y overflow-hidden rounded-lg border"
                        >
                            {shown?.map((item) => (
                                <Row
                                    key={item.id}
                                    item={item}
                                    photo={kind === 'products'}
                                    picked={isPicked(item)}
                                    onToggle={() => {
                                        if (single) {
                                            onChange(
                                                isPicked(item) ? [] : [item],
                                            );

                                            if (!isPicked(item)) {
                                                onClose();
                                            }

                                            return;
                                        }

                                        onChange(
                                            isPicked(item)
                                                ? picked.filter(
                                                      (chosen) =>
                                                          chosen.id !== item.id,
                                                  )
                                                : [...picked, item],
                                        );
                                    }}
                                />
                            ))}
                        </FetchedSection>
                    )}

                    {list.hasMore && !list.failed && (
                        <div className="flex justify-center pb-3">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={list.loading}
                                onClick={list.loadMore}
                            >
                                {list.loading && <Spinner />}
                                {t('content_library.picker.load_more')}
                            </Button>
                        </div>
                    )}
                </div>

                <SheetFooter>
                    {!single && (
                        <p className="text-muted-foreground text-center text-sm">
                            {t('content_library.picker.count', {
                                count: picked.length,
                            })}
                        </p>
                    )}
                    <Button type="button" onClick={onClose}>
                        {t('content_library.picker.done')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

/** One thing to choose: the whole row is the button. */
function Row({
    item,
    photo,
    picked,
    onToggle,
}: {
    item: CouponChoice;
    photo: boolean;
    picked: boolean;
    onToggle: () => void;
}) {
    return (
        <li>
            <button
                type="button"
                aria-pressed={picked}
                onClick={onToggle}
                className={cn(
                    'focus-visible:ring-ring/50 flex w-full items-center gap-3 p-3 text-left text-sm transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-inset',
                    picked ? 'bg-brand-subtle' : 'hover:bg-muted/60',
                )}
            >
                {photo && (
                    <ProductThumb
                        src={item.image ?? null}
                        label={item.name}
                        className="size-11 rounded-lg"
                    />
                )}
                <span className="min-w-0 flex-1">
                    <span className="block truncate font-medium">
                        {item.name}
                    </span>
                    {item.sku && (
                        <span className="text-muted-foreground block truncate font-mono text-xs">
                            {item.sku}
                        </span>
                    )}
                </span>
                <span
                    aria-hidden="true"
                    className={cn(
                        'grid size-5 shrink-0 place-items-center rounded-md border',
                        picked
                            ? 'border-brand bg-brand text-brand-foreground'
                            : 'border-input bg-background',
                    )}
                >
                    {picked && <Check className="size-3.5" />}
                </span>
            </button>
        </li>
    );
}
