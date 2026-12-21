import { Check, Plus, Search, X } from 'lucide-react';
import { useState } from 'react';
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
import { cn } from '@/lib/utils';
import productPickerShape from '@/skeletons/product-picker.json';
import type { CouponChoice } from '@/types/website';

/** How many chosen ones show as tags before the rest wait behind "+3". */
const TAGS = 12;

type Props = {
    kind: 'products' | 'categories' | 'brands';
    picked: CouponChoice[];
    onChange: (next: CouponChoice[]) => void;
    /** The whole list, when the page already has it. */
    options?: CouponChoice[];
    /** Where the list is fetched from, page by page, when it does not. */
    searchUrl?: string;
};

/**
 * What a coupon is limited to. Products, categories and brands are all chosen
 * the same way (owner, 2026-12-21): a button that opens Banij's right-hand
 * panel, and the chosen ones as tags beside it, each with a way to take it off.
 */
export default function WebsiteCouponPicker(props: Props) {
    const { kind, picked, onChange } = props;
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [all, setAll] = useState(false);
    const tags = all ? picked : picked.slice(0, TAGS);

    return (
        <div className="space-y-3">
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setOpen(true)}
                data-test="coupon-choose"
            >
                <Plus aria-hidden="true" />
                {t(`website.coupons.choose.${kind}`)}
            </Button>

            {picked.length > 0 && (
                <ul
                    className="flex flex-wrap gap-2"
                    aria-label={t('content_library.picker.count', {
                        count: picked.length,
                    })}
                    data-test="coupon-picked"
                >
                    {tags.map((item) => (
                        <li
                            key={item.id}
                            className="bg-surface-subtle flex h-9 max-w-full min-w-0 items-center gap-2 rounded-lg border pl-2 text-sm sm:max-w-72"
                        >
                            {kind === 'products' && (
                                <ProductThumb
                                    src={item.image ?? null}
                                    label={item.name}
                                    className="size-6"
                                />
                            )}
                            <span className="truncate" title={item.name}>
                                {item.name}
                            </span>
                            <button
                                type="button"
                                className="text-muted-foreground hover:text-foreground focus-visible:ring-ring/50 grid h-full w-8 shrink-0 place-items-center rounded-r-lg outline-none focus-visible:ring-[3px] focus-visible:ring-inset"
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
                                <X aria-hidden="true" className="size-4" />
                            </button>
                        </li>
                    ))}
                    {tags.length < picked.length && (
                        <li>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="h-9"
                                onClick={() => setAll(true)}
                            >
                                {t('website.coupons.more_picked', {
                                    count: picked.length - tags.length,
                                })}
                            </Button>
                        </li>
                    )}
                </ul>
            )}

            {open && <Panel {...props} onClose={() => setOpen(false)} />}
        </div>
    );
}

function Panel({
    kind,
    picked,
    onChange,
    options,
    searchUrl,
    onClose,
}: Props & { onClose: () => void }) {
    const { t } = useTranslation();
    const list = usePickerList<CouponChoice>(searchUrl ?? null);
    const needle = list.query.trim().toLowerCase();
    const shown = options
        ? options.filter((item) => item.name.toLowerCase().includes(needle))
        : list.items;

    const isPicked = (item: CouponChoice) =>
        picked.some((chosen) => chosen.id === item.id);
    const unpicked = (shown ?? []).filter((item) => !isPicked(item));

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent side="right" className="w-full sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>
                        {t(`website.coupons.choose.${kind}`)}
                    </SheetTitle>
                    <SheetDescription>
                        {t('website.coupons.section.scope_help')}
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
                                needle === '' && kind !== 'products'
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
                                    onToggle={() =>
                                        onChange(
                                            isPicked(item)
                                                ? picked.filter(
                                                      (chosen) =>
                                                          chosen.id !== item.id,
                                                  )
                                                : [...picked, item],
                                        )
                                    }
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
                    <p className="text-muted-foreground text-center text-sm">
                        {t('content_library.picker.count', {
                            count: picked.length,
                        })}
                    </p>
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
