import { Link } from '@inertiajs/react';
import type { ComponentProps, MouseEvent, ReactNode } from 'react';
import { useLitChoice } from '@/hooks/use-lit-choice';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type BoardItem = {
    key: string;
    label: string;
    /** How many the choice holds; left out where there is nothing to count. */
    count?: number;
    active: boolean;
    /** Some of them stand out: "3 waiting for you". `label` says it in words. */
    badge?: { count: number; label: string };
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
 * the sections of a list in a switch ({@see BoardSections}), and a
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
 * The sections of a list at the top of the board, as one switch: a grey bar in
 * the card, the open one white on it (owner, 2026-12-29). On a phone it runs
 * the width of the card.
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

    return (
        <BoardRow
            kind={kind}
            label={label}
            className="bg-muted mx-4 mt-3 flex h-9 gap-0.5 rounded-lg p-1 last:mb-3 @min-[44rem]:w-fit @min-[44rem]:gap-1"
            {...props}
        >
            {lit.map((item) => (
                <BoardChoice
                    key={item.key}
                    item={item}
                    kind={kind}
                    className={cn(
                        'focus-visible:ring-ring flex grow items-center justify-center gap-1 rounded-md px-1 text-xs font-medium whitespace-nowrap transition focus-visible:ring-2 focus-visible:outline-none @min-[22rem]:text-[13px] @min-[44rem]:gap-2 @min-[44rem]:px-3 @min-[44rem]:text-sm',
                        item.active
                            ? 'bg-background text-foreground shadow-sm'
                            : 'text-muted-foreground hover:text-foreground active:text-foreground',
                    )}
                >
                    {item.label}
                    {item.count !== undefined && (
                        <span
                            className={cn(
                                '@min-[22rem]:bg-muted-foreground/10 rounded-full text-xs font-normal tabular-nums @min-[22rem]:px-1 @min-[44rem]:px-1.5',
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
                    {item.badge && (
                        <>
                            <span className="sr-only"> {item.badge.label}</span>
                            <span
                                aria-hidden="true"
                                title={item.badge.label}
                                className="bg-warning text-warning-foreground ml-1 rounded-full px-1.5 py-px text-xs sm:ml-1.5"
                            >
                                <BoardCount value={item.badge.count} />
                            </span>
                        </>
                    )}
                </span>
            )}
        </BoardChoice>
    );
}

function BoardRow({
    kind,
    label,
    children,
    ...props
}: {
    kind: BoardKind;
    label: string;
    children: ReactNode;
    className?: string;
}) {
    if (kind === 'nav') {
        return (
            <nav aria-label={label} {...props}>
                {children}
            </nav>
        );
    }

    return (
        <div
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
