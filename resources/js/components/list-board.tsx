import { Link } from '@inertiajs/react';
import {
    useRef,
    type ComponentProps,
    type MouseEvent,
    type ReactNode,
    type RefObject,
} from 'react';
import { TAB_ROW, tabLook } from '@/components/tab-look';
import { useLitChoice } from '@/hooks/use-lit-choice';
import { useSlidingLine } from '@/hooks/use-sliding-line';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type BoardItem = {
    key: string;
    label: string;
    /** How many the choice holds; left out where there is nothing to count. */
    count?: number;
    active: boolean;
    /** A page of its own, or a choice made on this one. */
    href?: string;
    prefetch?: boolean;
    onSelect?: () => void;
    test?: string;
};

/** `tabs` narrow a list, `nav` are pages of their own, `toggles` a choice inside a form row. */
type BoardKind = 'tabs' | 'nav' | 'toggles';

/**
 * Which part of a list is shown, at the top of the list's own card (the
 * `board` of a `DataTable`; owner, 2026-12-29):
 * the sections of a list as tabs ({@see BoardSections}), and a
 * thin tile for each status with how many it holds ({@see BoardTiles}). The
 * same board on every panel, for staff, partners and vendors alike: no icons,
 * nothing that scrolls sideways, and the open choice in the brand colour.
 * `framed` gives it a card of its own, over a list that is not in one.
 */
export default function ListBoard({
    framed = false,
    className,
    ...props
}: ComponentProps<'div'> & { framed?: boolean }) {
    return (
        <div
            className={cn(
                '@container',
                framed
                    ? 'bg-card overflow-hidden rounded-xl border shadow-sm'
                    : 'border-b',
                className,
            )}
            {...props}
        />
    );
}

/**
 * How many, exact up to 9,999 and short from there ("12K", "1.23M"), so the
 * board keeps its shape however many there are. The exact number shows on
 * hover and is what a screen reader says.
 */
export function BoardCount({ value }: { value: number }) {
    const { locale } = useTranslation();
    const exact = value.toLocaleString(locale);

    if (value < 10_000) {
        return exact;
    }

    return (
        <span title={exact}>
            <span aria-hidden="true">
                {value.toLocaleString(locale, {
                    notation: 'compact',
                    maximumSignificantDigits: value < 100_000 ? 2 : 3,
                })}
            </span>
            <span className="sr-only">{exact}</span>
        </span>
    );
}

/**
 * The sections of a list along the top edge of the card, as tabs: a line in the
 * brand colour under the open one, and its count on the brand's own pale ground
 * (owner, 2026-12-31). On a phone they share the width of the card.
 */
export function BoardSections({
    items,
    label,
    kind = 'tabs',
    ...props
}: {
    items: BoardItem[];
    label: string;
    kind?: BoardKind;
    /** Kept as it is while the next page of the same frame opens. */
    'data-stays'?: string;
}) {
    const lit = useLitItems(items);
    const row = useRef<HTMLElement>(null);

    useSlidingLine(
        row,
        items.map(({ key }) => key).join(),
        lit.find((item) => item.active)?.key,
    );

    return (
        <BoardRow
            rowRef={row}
            kind={kind}
            label={label}
            className={cn(
                TAB_ROW,
                // The first word stands over the first tile.
                'px-4 last:shadow-none @min-[44rem]:gap-1 @min-[44rem]:px-1',
            )}
            {...props}
        >
            {lit.map((item) => (
                <BoardChoice
                    key={item.key}
                    item={item}
                    kind={kind}
                    className={cn(
                        'focus-visible:ring-ring flex grow items-center justify-center gap-1 px-1 text-xs after:inset-x-1 focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset @min-[22rem]:text-[13px] @min-[44rem]:grow-0 @min-[44rem]:gap-2 @min-[44rem]:px-3 @min-[44rem]:text-sm @min-[44rem]:after:inset-x-3',
                        tabLook(item.active),
                    )}
                >
                    {item.label}
                    {item.count !== undefined && (
                        <span
                            className={cn(
                                'rounded-full text-xs tabular-nums transition-colors @min-[22rem]:px-1 @min-[44rem]:px-1.5',
                                item.active
                                    ? 'text-brand-strong @min-[22rem]:bg-brand-subtle'
                                    : '@min-[22rem]:bg-muted-foreground/10 font-normal',
                                // No room for three of them on the smallest phones.
                                item.count >= 10_000 && '@max-[19rem]:hidden',
                            )}
                        >
                            <BoardCount value={item.count} />
                        </span>
                    )}
                </BoardChoice>
            ))}
        </BoardRow>
    );
}

/**
 * One thin tile for each status: two to a row on a phone (the first takes the
 * whole row when they are an odd number), and side by side, filling the row,
 * from a tablet up.
 */
export function BoardTiles({
    items,
    label,
    kind = 'tabs',
    className,
    ...props
}: {
    items: BoardItem[];
    label: string;
    kind?: BoardKind;
    className?: string;
    'data-test'?: string;
}) {
    const lit = useLitItems(items);

    return (
        <BoardRow
            kind={kind}
            label={label}
            className={cn(
                'grid grid-cols-2 gap-1 px-4 py-3 sm:grid-cols-4 @max-[22rem]:grid-cols-[repeat(2,minmax(0,auto))] @min-[44rem]:flex @min-[44rem]:flex-wrap @min-[44rem]:gap-1.5 max-sm:[&>:first-child:nth-last-child(odd)]:col-span-2',
                className,
            )}
            {...props}
        >
            {lit.map((item) => (
                <BoardTile
                    key={item.key}
                    item={item}
                    kind={kind}
                    // Two long names to a row on a phone: tighter there.
                    className="gap-1 px-1.5 text-[13px] tracking-tight @max-[22rem]:text-xs @min-[44rem]:flex-auto @min-[44rem]:gap-1.5 @min-[44rem]:px-2.5 @min-[44rem]:tracking-normal"
                />
            ))}
        </BoardRow>
    );
}

/** The choices, with the one just pressed lit before its rows are here. */
function useLitItems(items: BoardItem[]): BoardItem[] {
    const active = items.find((item) => item.active)?.key ?? '';
    const [lit, press] = useLitChoice(active);

    return items.map((item) => ({
        ...item,
        active: item.key === lit,
        onSelect: () => {
            press(item.key);
            item.onSelect?.();
        },
    }));
}

/** One thin tile: the name, and how many at its end. */
export function BoardTile({
    item,
    kind = 'tabs',
    className,
}: {
    item: BoardItem;
    kind?: BoardKind;
    className?: string;
}) {
    return (
        <BoardChoice
            item={item}
            kind={kind}
            className={cn(
                'focus-visible:ring-ring flex h-8 min-w-0 items-center justify-between gap-1.5 rounded-lg border px-2 font-medium whitespace-nowrap transition focus-visible:ring-2 focus-visible:outline-none active:translate-y-px',
                item.active
                    ? 'border-brand bg-brand text-brand-foreground'
                    : 'text-muted-foreground hover:border-brand-border hover:bg-brand-subtle active:border-brand-border active:bg-brand-subtle',
                className,
            )}
        >
            <span className="min-w-0 truncate" title={item.label}>
                {item.label}
            </span>
            {item.count !== undefined && (
                <span
                    className={cn(
                        'shrink-0 font-semibold tabular-nums',
                        !item.active && item.count > 0 && 'text-foreground',
                    )}
                >
                    <BoardCount value={item.count} />
                </span>
            )}
        </BoardChoice>
    );
}

function BoardRow({
    rowRef,
    kind,
    label,
    children,
    ...props
}: {
    rowRef?: RefObject<HTMLElement | null>;
    kind: BoardKind;
    label: string;
    children: ReactNode;
    className?: string;
}) {
    if (kind === 'nav') {
        return (
            <nav ref={rowRef} aria-label={label} {...props}>
                {children}
            </nav>
        );
    }

    return (
        <div
            ref={rowRef as RefObject<HTMLDivElement | null>}
            role={kind === 'tabs' ? 'tablist' : 'group'}
            aria-label={label}
            {...props}
        >
            {children}
        </div>
    );
}

function BoardChoice({
    item,
    kind,
    className,
    children,
}: {
    item: BoardItem;
    kind: BoardKind;
    className: string;
    children: ReactNode;
}) {
    const shared = {
        className,
        'data-test': item.test,
        ...(kind === 'tabs' && {
            role: 'tab',
            'aria-selected': item.active,
        }),
        ...(kind === 'nav' && {
            'aria-current': item.active ? ('page' as const) : undefined,
        }),
        ...(kind === 'toggles' && { 'aria-pressed': item.active }),
    };

    if (item.href !== undefined) {
        return (
            <Link
                href={item.href}
                preserveScroll
                onClick={(event: MouseEvent) => {
                    // Opened in a new tab, this list stays where it is.
                    if (!event.metaKey && !event.ctrlKey && !event.shiftKey) {
                        item.onSelect?.();
                    }
                }}
                {...(item.prefetch && { prefetch: true, cacheFor: '5s' })}
                {...shared}
            >
                {children}
            </Link>
        );
    }

    return (
        <button type="button" onClick={item.onSelect} {...shared}>
            {children}
        </button>
    );
}
