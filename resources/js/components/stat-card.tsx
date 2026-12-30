import type { ReactNode } from 'react';
import {
    ArrowDownRight,
    ArrowUpRight,
    Minus,
    type LucideIcon,
} from '@/components/icons';
import { Card } from '@/components/ui/card';
import { cn } from '@/lib/utils';

const changeClasses = {
    up: 'bg-success-subtle text-success',
    down: 'bg-danger-subtle text-danger',
    flat: 'bg-muted text-muted-foreground',
};

const changeIcons = {
    up: ArrowUpRight,
    down: ArrowDownRight,
    flat: Minus,
};

/**
 * The icon badge's colour, reusing the same five-tone vocabulary
 * {@see StatusTone} already teaches across the app, plus `brand` for a
 * card with no particular status connotation. Never a raw hex value — the
 * whole point is that a future brand-colour change only has to touch the
 * `--brand`/`--info`/etc. tokens in `app.css`, not every dashboard.
 */
export type StatCardTone =
    | 'brand'
    | 'success'
    | 'warning'
    | 'danger'
    | 'info'
    | 'neutral';

const toneIconClasses: Record<StatCardTone, string> = {
    brand: 'bg-brand-subtle text-brand',
    success: 'bg-success-subtle text-success',
    warning: 'bg-warning-subtle text-warning',
    danger: 'bg-danger-subtle text-danger',
    info: 'bg-info-subtle text-info',
    neutral: 'bg-neutral-status-subtle text-neutral-status',
};

/**
 * Whether the figure is words, such as an order's status. Words that do not
 * fit take a second and a third line, upwards into the label's spare room; an
 * amount or a count stays on one line, where it steps down instead.
 */
function isWords(value: ReactNode): value is string {
    return typeof value === 'string' && /\p{L}/u.test(value);
}

/**
 * How a long figure given as text steps down where cards are narrowest — two
 * to a row on a phone, four beside the rail between 1024 and 1280 — so it
 * fits: the figure is 18px there (20px elsewhere), and tabular digits at 18px
 * run out of room at about fourteen characters. Text is the only kind of
 * figure whose length can be read here; a `MoneyAmount` sizes itself.
 */
function narrowFigureSize(value: ReactNode) {
    if (typeof value !== 'string' && typeof value !== 'number') {
        return undefined;
    }

    const length = String(value).length;

    if (isWords(value) && length >= 20) {
        return 'max-sm:text-sm max-sm:leading-[18px] lg:max-xl:text-sm lg:max-xl:leading-[18px]';
    }

    return length >= 14 ? 'max-sm:text-base lg:max-xl:text-base' : undefined;
}

/**
 * A single figure at the top of a screen (§33.2).
 *
 * The value is a `<dd>` under a `<dt>` label, because a KPI row is a description
 * list and marking it up as one is what lets a screen reader read "Orders today,
 * 42" instead of two unrelated numbers.
 *
 * `change` never carries its meaning in colour alone (§33.9): the direction is
 * spelled out in the text, so a red figure and a green one still differ when the
 * reader cannot tell them apart. Pass an already-formatted string — a percentage
 * computed in the browser is a percentage the server cannot vouch for (§36.1).
 *
 * `tone` colours the icon tile only. It says what kind of figure this is at a
 * glance; it never says whether the figure is good.
 *
 * One look everywhere (owner, 2026-12-25, with the Store updates cards as the
 * reference): a 16px or 20px edge, the label in small muted type top left, a
 * 32px soft-tinted icon tile top right and a 20px figure under them (18px
 * where cards are narrowest). Every
 * figure card in Banij is this component, on a dashboard and a work page
 * alike, so no screen grows a second size; there is deliberately no size
 * prop. On a phone the card is a two-to-a-row tile and a long figure steps
 * down a size so a seven-figure amount still fits half a 360px screen.
 *
 * One height everywhere too (owner, 2026-12-26, with the Partner websites
 * cards as the reference, then 120px): the label always has three lines of
 * room, and the figure has one line that also carries its change and its note, so every
 * card in Banij is exactly the same height, whatever it holds: 120px on every
 * screen (owner, 2026-12-26: 16px edges, three lines of label room, a 6px
 * gap, a 26px figure line and the border; on a phone, where it must work
 * like an app tile, 12px edges and four smaller lines of label instead, and
 * a card that opens something presses in under the finger). A note with no
 * room beside the figure stands over it, in the room the label leaves (owner,
 * 2026-12-27: nothing cut on any device). A label longer than three lines, or
 * a note longer than its two small lines, ends in an ellipsis and shows whole
 * on hover. A card's one action takes the icon's place.
 */
export default function StatCard({
    label,
    value,
    hint,
    change,
    icon: Icon,
    tone = 'neutral',
    action,
    className,
}: {
    label: string;
    /** Pre-formatted server-side. Money should come through `MoneyAmount`. */
    value: ReactNode;
    hint?: string;
    change?: { label: string; direction: 'up' | 'down' | 'flat' };
    icon?: LucideIcon;
    tone?: StatCardTone;
    /** One thing to do about the figure, in the icon's place: "Pay now". */
    action?: ReactNode;
    className?: string;
}) {
    const ChangeIcon = change ? changeIcons[change.direction] : null;

    return (
        <Card
            className={cn(
                'h-full min-w-0 gap-0 px-3.5 py-3 sm:px-5 sm:py-4 lg:max-xl:px-4',
                // Pressed like an app tile when the card opens something.
                'transition-transform in-[a]:active:scale-[0.98] in-[button]:active:scale-[0.98]',
                className,
            )}
        >
            {/* Always three lines of room (four smaller ones on a phone, five
                on the narrowest), so a short label and a long one make cards
                of the same height.
                Words are never hyphenated: rows that would make a card too
                narrow for its words wrap onto a second row instead. */}
            <dt className="mb-1 flex h-16 items-start justify-between gap-2 sm:mb-1.5 sm:h-[54px] sm:gap-3 lg:max-xl:gap-2">
                <span
                    className="text-muted-foreground line-clamp-4 min-w-0 text-xs leading-4 font-medium break-words max-[22rem]:line-clamp-5 max-[22rem]:text-[11px] max-[22rem]:leading-[12.8px] sm:line-clamp-3 sm:text-sm sm:leading-[18px]"
                    title={label}
                >
                    {label}
                </span>

                {action ? (
                    <span className="shrink-0 [&_[data-slot=button]]:h-8 [&_[data-slot=button]]:px-2.5 [&_[data-slot=button]]:text-xs">
                        {action}
                    </span>
                ) : (
                    Icon && (
                        <span
                            aria-hidden="true"
                            className={cn(
                                'flex size-7 shrink-0 items-center justify-center rounded-lg sm:size-8',
                                toneIconClasses[tone],
                            )}
                        >
                            <Icon className="size-3.5 sm:size-4" />
                        </span>
                    )
                )}
            </dt>

            {/* One line, whatever comes with the figure: its change, and at
                the far end its note, on up to two small lines. The note asks
                for 96px (112px where cards are narrowest) or for all of itself
                when shorter, and never for less than its longest word; where
                the figure leaves less than that, it wraps upwards into the
                label's spare room instead of losing letters, and the figures
                of a row stay in line (under 352px the label needs that room
                itself, and the note is left out). It never makes the figure
                shrink: a figure that gives up a hair of a pixel loses its last
                digits. The figure's line is the full 26px and the note's lines
                stay 11px on every screen, so the tails of g, p and y are never
                cut off. */}
            <dd className="flex h-[26px] min-w-0 flex-wrap-reverse content-start items-center justify-between gap-x-2">
                <div className="flex min-w-0 items-center gap-2">
                    <div
                        className={cn(
                            'tabular min-w-0 text-lg font-semibold tracking-tight sm:text-xl lg:max-xl:text-lg',
                            // Either way 26px for one line, so a row's figures line up.
                            isWords(value)
                                ? 'line-clamp-3 py-[3px] leading-5 break-words'
                                : 'truncate leading-[26px]',
                            narrowFigureSize(value),
                        )}
                        title={isWords(value) ? value : undefined}
                    >
                        {value}
                    </div>

                    {change && ChangeIcon && (
                        <span
                            className={cn(
                                'inline-flex shrink-0 items-center gap-1 rounded-md px-1.5 text-xs leading-4 font-medium',
                                changeClasses[change.direction],
                            )}
                        >
                            <ChangeIcon aria-hidden="true" className="size-3" />
                            {change.label}
                        </span>
                    )}
                </div>

                {hint && (
                    <span
                        className="text-muted-foreground line-clamp-2 max-w-max min-w-min flex-1 basis-28 text-right text-[11px] leading-[13px] max-sm:text-left max-[22rem]:hidden sm:basis-24 lg:max-xl:basis-28 lg:max-xl:text-left"
                        title={hint}
                    >
                        {hint}
                    </span>
                )}
            </dd>
        </Card>
    );
}

/**
 * The responsive row a set of {@see StatCard}s sits in.
 *
 * A `<dl>`, so the labels and values above stay paired to anything reading the
 * page structurally rather than visually.
 *
 * Two to a row from a phone up, four from `lg` (a caller may set its own `sm:`,
 * `lg:` or `xl:` columns). On a phone an odd count gives the first figure —
 * the one a row leads with — the whole row, so the rest pair up instead of
 * leaving a hole at the end. Every card is the same height already (see
 * {@see StatCard}); each child of the grid should be a card or one element
 * holding a card, such as a link or a button.
 */
export function StatCardGrid({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <dl
            className={cn(
                'grid grid-cols-2 gap-4 lg:grid-cols-4',
                'max-sm:[&>:first-child:nth-last-child(odd)]:col-span-2',
                // One column exactly as wide as the card, so a long word in
                // a label cannot widen it and push the icon out to the edge.
                '[&>*]:min-w-0',
                className,
            )}
        >
            {children}
        </dl>
    );
}
