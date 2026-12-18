import {
    ArrowDownRight,
    ArrowUpRight,
    Minus,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';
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
 * How a long figure given as text steps down where cards are narrowest — two
 * to a row on a phone, four beside the rail between 1024 and 1280 — so it
 * stays on one line: tabular digits at 20px run out of room at about twelve
 * characters there (`৳1,000,640.00` is thirteen). Text is the only kind of
 * figure whose length can be read here; a `MoneyAmount` sizes itself.
 */
function narrowFigureSize(value: ReactNode, compact: boolean) {
    if (typeof value !== 'string' && typeof value !== 'number') {
        return undefined;
    }

    const length = String(value).length;

    if (length >= 14) {
        return 'max-sm:text-base lg:max-xl:text-base';
    }

    return length >= 12 && !compact
        ? 'max-sm:text-lg lg:max-xl:text-lg'
        : undefined;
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
 * `size="compact"` is for a secondary row that qualifies a primary one — the
 * claims on a balance beneath the balance itself — so the two rows read as a
 * hierarchy rather than nine equal numbers.
 *
 * On a phone the card is a two-to-a-row tile (mobile redesign, 2026-12-15): a
 * 16px edge, the label in small type, a smaller icon tile and a figure one size
 * down — a size or two for a long one — so a seven-figure amount still fits
 * half a 360px screen. Between 1024 and 1280, where four cards share a row
 * beside the rail, the edge and the icon are the phone's too, so a label has
 * room for its longest word. In a {@see StatCardGrid} the figures of a row
 * line up (see there). Elsewhere the card fills its grid cell and a bare
 * figure, with no change or hint under it, sits at the foot of the card, so a
 * row of counting tiles lines its figures up however their labels wrap — at
 * every width since the polish of 2026-12-15, when a row of tiles wrapped in
 * links still ended at ragged heights on a computer.
 */
export default function StatCard({
    label,
    value,
    hint,
    change,
    icon: Icon,
    tone = 'neutral',
    size = 'default',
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
    size?: 'default' | 'compact';
    /** One thing to do about the figure, under it: "Pay now" on what is owed. */
    action?: ReactNode;
    className?: string;
}) {
    const isCompact = size === 'compact';
    const ChangeIcon = change ? changeIcons[change.direction] : null;
    const bareFigure = !change && !hint && !action;

    const figure = (
        <div
            className={cn(
                'tabular leading-none font-semibold tracking-tight wrap-break-word',
                // Between 1024 and 1280 four cards share a row beside
                // the rail; the figure steps down there too.
                isCompact ? 'text-lg' : 'text-xl sm:text-2xl lg:max-xl:text-xl',
                narrowFigureSize(value, isCompact),
            )}
        >
            {value}
        </div>
    );

    return (
        <Card
            className={cn(
                'h-full min-w-0 gap-0 px-4 sm:px-5 lg:max-xl:px-4',
                isCompact ? 'py-3 sm:py-4' : 'py-4 sm:py-5',
                className,
            )}
        >
            <dt
                className={cn(
                    'flex items-start justify-between gap-2 sm:gap-3 lg:max-xl:gap-2',
                    isCompact ? 'mb-2' : 'mb-2 sm:mb-3',
                )}
            >
                <span className="text-muted-foreground min-w-0 text-xs leading-5 font-medium sm:text-sm">
                    {label}
                </span>

                {Icon && (
                    <span
                        aria-hidden="true"
                        className={cn(
                            'flex shrink-0 items-center justify-center rounded-lg',
                            isCompact
                                ? 'size-7'
                                : 'size-7 sm:size-9 lg:max-xl:size-7',
                            toneIconClasses[tone],
                        )}
                    >
                        <Icon
                            className={
                                isCompact
                                    ? 'size-3.5'
                                    : 'size-3.5 sm:size-4 lg:max-xl:size-3.5'
                            }
                        />
                    </span>
                )}
            </dt>

            <dd className={cn('space-y-2', bareFigure && 'mt-auto')}>
                {/* With an action, the figure and its button share one line, so
                    the card stays as short as its neighbours (2026-12-18). */}
                {action ? (
                    <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
                        {figure}
                        {action}
                    </div>
                ) : (
                    figure
                )}

                {change && ChangeIcon && (
                    <p
                        className={cn(
                            'inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium',
                            changeClasses[change.direction],
                        )}
                    >
                        <ChangeIcon aria-hidden="true" className="size-3" />
                        {change.label}
                    </p>
                )}

                {hint && (
                    <p className="text-muted-foreground text-xs text-pretty">
                        {hint}
                    </p>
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
 * leaving a hole at the end.
 *
 * The cards in a row share their rows (CSS subgrid): every label gets the
 * height of the longest beside it, so the figures start on one line and the
 * cards end on one, whether or not a card has a hint or a change under its
 * figure — two to a row on a phone, where labels wrap the most, and on a
 * computer alike (since the polish of 2026-12-15; before it a computer's row
 * of linked tiles ended at ragged heights). A card wrapped in a link or a
 * button takes part too — the wrapper hands the rows on — so each child of
 * the grid should be a card or one element holding a card.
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
                '[&>*]:row-span-2 [&>*]:grid [&>*]:grid-cols-1 [&>*]:grid-rows-subgrid [&>*]:gap-0',
                '[&>*>[data-slot=card]]:row-span-2 [&>*>[data-slot=card]]:grid [&>*>[data-slot=card]]:grid-cols-1 [&>*>[data-slot=card]]:grid-rows-subgrid',
                '[&_[data-slot=card]>dd]:mt-0',
                className,
            )}
        >
            {children}
        </dl>
    );
}
