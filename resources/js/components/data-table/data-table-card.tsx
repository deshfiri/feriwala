import { Fragment, type MouseEvent, type ReactNode } from 'react';
import { ChevronRight } from '@/components/icons';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import type { Column } from '@/types';

/** Columns keyed like this carry the row's status pill. */
const STATUS_KEYS = new Set(['status', 'state']);

/**
 * The link a tap on the card follows: one in the heading, or else the only
 * thing in the actions row (the usual "Open"). The `has-[…]` classes below
 * spell the same two selectors out for the stylesheet; keep them in step.
 */
const PRIMARY_LINK =
    '[data-card-part="title"] a[href], [data-card-part="actions"] > a[href]:only-child';

/** A tap on one of these does what the control does, never "open the row". */
const INTERACTIVE =
    'a[href], button, input, select, textarea, label, summary, [contenteditable="true"], [role="button"], [role="checkbox"], [role="link"], [role="menuitem"], [role="option"], [role="switch"], [role="tab"]';

export type CardLayout<T> = {
    title: Column<T>[];
    aside: Column<T>[];
    badges: Column<T>[];
    fields: Column<T>[];
    actions: Column<T>[];
};

/** The cell holding a row's buttons: always shown, and with no heading. */
function isRowActions<T>(column: Column<T>): boolean {
    return column.alwaysVisible === true && column.header.trim() === '';
}

/** Latin or Bangla digits, as a count is written in either locale. */
const BARE_COUNT = /^[\d০-৯][\d০-৯,.\s]*$/;

/**
 * A plain number with no currency or unit — a quantity, a count. Beside the
 * heading, with no label, "3" says nothing; on a labelled line it does.
 */
function isBareCount(node: ReactNode): boolean {
    return (
        typeof node === 'number' ||
        (typeof node === 'string' && BARE_COUNT.test(node.trim()))
    );
}

/**
 * Sorts a table's visible columns into the parts of its phone card.
 *
 * A column's own `card` hint decides first. Without one the first column is
 * the heading and the first end-aligned primary column (the key figure) sits
 * beside it — unless, on any of `rows`, it is a bare count, which needs its
 * label. The status pill goes on a line under the heading: beside it, a long
 * status ("Awaiting confirmation", longer still in Bangla) leaves a name or a
 * reference too little room to be read whole. The row's actions go to the
 * foot, and everything else becomes a labelled line, apart from `tertiary`
 * columns, which even the table only shows on a wide screen.
 */
export function cardLayout<T>(
    columns: Column<T>[],
    rows: T[] = [],
): CardLayout<T> {
    const unmarked = (column: Column<T>) => column.card === undefined;
    const marked = (slot: Column<T>['card']) =>
        columns.filter((column) => column.card === slot);

    const actions = columns.filter(
        (column) =>
            column.card === 'actions' ||
            (unmarked(column) && isRowActions(column)),
    );
    const candidates = columns.filter(
        (column) => unmarked(column) && !isRowActions(column),
    );

    let title = marked('title');

    if (title.length === 0 && candidates.length > 0) {
        title = [candidates[0]];
    }

    const open = candidates.filter((column) => !title.includes(column));
    let aside = marked('aside');

    if (aside.length === 0) {
        const figure = open.find(
            (column) =>
                column.align === 'end' &&
                (column.priority ?? 'primary') === 'primary' &&
                !rows.some((row) => isBareCount(column.cell(row))),
        );

        aside = figure ? [figure] : [];
    }

    const status = open.find(
        (column) => !aside.includes(column) && STATUS_KEYS.has(column.key),
    );
    const badges = columns.filter(
        (column) => column.card === 'badge' || column === status,
    );

    const placed = new Set([...title, ...aside, ...badges, ...actions]);
    const fields = columns.filter(
        (column) =>
            !placed.has(column) &&
            (column.card === 'field' ||
                (unmarked(column) && column.priority !== 'tertiary')),
    );

    return { title, aside, badges, fields, actions };
}

/**
 * Follows the card's primary link when the tap landed on the card itself.
 *
 * A pointer convenience only: the link stays the thing a keyboard or a screen
 * reader reaches, so the card needs no role of its own. A tap on any control
 * inside, a modified click, a text selection, or a click that only bubbled up
 * through React from a menu or dialog portalled elsewhere is left alone.
 */
function openPrimaryLink(event: MouseEvent<HTMLDivElement>) {
    if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    ) {
        return;
    }

    const card = event.currentTarget;
    const target = event.target;

    if (!(target instanceof Element) || !card.contains(target)) {
        return;
    }

    const control = target.closest(INTERACTIVE);

    if (control !== null && card.contains(control)) {
        return;
    }

    if ((window.getSelection()?.toString() ?? '') !== '') {
        return;
    }

    card.querySelector<HTMLAnchorElement>(PRIMARY_LINK)?.click();
}

/**
 * A row's selection box with a thumb-sized hit area around it. The padding is
 * taken back by a negative margin, so the box itself sits where a 16px box
 * would.
 */
export function RowCheckbox({
    checked,
    onToggle,
    className,
}: {
    checked: boolean;
    onToggle: () => void;
    className?: string;
}) {
    return (
        <label
            className={cn(
                '-m-3 flex shrink-0 cursor-pointer self-start p-3',
                className,
            )}
        >
            <Checkbox
                checked={checked}
                onCheckedChange={onToggle}
                aria-label="Select row"
                className="mt-0.5"
            />
        </label>
    );
}

/** "Select all" above the cards, where a table has it in its heading row. */
export function CardSelectAll({
    checked,
    onToggle,
    label,
}: {
    checked: boolean;
    onToggle: () => void;
    label: string;
}) {
    return (
        <label className="text-muted-foreground flex cursor-pointer items-center gap-3 px-4 py-2.5 text-xs font-medium">
            <Checkbox checked={checked} onCheckedChange={onToggle} />
            {label}
        </label>
    );
}

/**
 * One row of a table, drawn as a card for a phone (§33.6, §33.8).
 *
 * The heading with the key figure beside it and the status pill under it,
 * then the remaining columns as label and value lines, then the row's
 * actions — the shape a hand-written `renderCard` takes, built from the
 * table's own columns so the 30-odd lists without one stop scrolling
 * sideways. When the row has a link in its heading or a lone link for an
 * action, the whole card opens it, and a heading link shows a chevron so the
 * card reads as something to tap.
 */
export default function DataTableCard<T>({
    row,
    layout,
    selected = false,
    onToggle,
}: {
    row: T;
    layout: CardLayout<T>;
    selected?: boolean;
    /** Given when the table selects rows. */
    onToggle?: () => void;
}) {
    const { title, aside, badges, fields, actions } = layout;
    const labelled = fields.filter((column) => column.header.trim() !== '');
    const unlabelled = fields.filter((column) => column.header.trim() === '');
    const hasHead = title.length + aside.length + badges.length > 0;

    const cells = (columns: Column<T>[]): ReactNode =>
        columns.map((column) => (
            <Fragment key={column.key}>{column.cell(row)}</Fragment>
        ));

    return (
        <div
            data-slot="data-table-card"
            data-selected={selected || undefined}
            onClick={openPrimaryLink}
            className={cn(
                'group/card flex gap-3 px-4 py-3 transition-colors',
                'data-[selected]:bg-brand-subtle',
                'has-[[data-card-part=title]_a[href]]:active:bg-surface-hover has-[[data-card-part=title]_a[href]]:hover:bg-surface-hover has-[[data-card-part=title]_a[href]]:cursor-pointer',
                'has-[[data-card-part=actions]>a[href]:only-child]:active:bg-surface-hover has-[[data-card-part=actions]>a[href]:only-child]:hover:bg-surface-hover has-[[data-card-part=actions]>a[href]:only-child]:cursor-pointer',
            )}
        >
            {onToggle && <RowCheckbox checked={selected} onToggle={onToggle} />}

            <div className="min-w-0 flex-1 space-y-2.5">
                {hasHead && (
                    <div className="flex items-start gap-3">
                        <div className="min-w-0 flex-1 space-y-1.5">
                            {title.length > 0 && (
                                <div
                                    data-card-part="title"
                                    className="text-sm font-medium break-words [&_.text-muted-foreground]:font-normal"
                                >
                                    {title.map((column) => (
                                        <div key={column.key}>
                                            {column.cell(row)}
                                        </div>
                                    ))}
                                </div>
                            )}

                            {badges.length > 0 && (
                                <div
                                    data-card-part="badges"
                                    className="flex flex-wrap items-center gap-1.5"
                                >
                                    {cells(badges)}
                                </div>
                            )}
                        </div>

                        {aside.length > 0 && (
                            <div
                                data-card-part="aside"
                                className="flex shrink-0 flex-col items-end gap-1 text-right text-sm font-semibold tabular-nums"
                            >
                                {aside.map((column) => (
                                    <div
                                        key={column.key}
                                        className="max-w-full"
                                    >
                                        {column.cell(row)}
                                    </div>
                                ))}
                            </div>
                        )}

                        <ChevronRight
                            aria-hidden="true"
                            className="text-muted-foreground mt-0.5 -mr-1 hidden size-4 shrink-0 group-has-[[data-card-part=title]_a[href]]/card:block"
                        />
                    </div>
                )}

                {labelled.length > 0 && (
                    // Two to a row on a large phone, so a label and its value
                    // do not drift to opposite edges of a wide card.
                    <dl className="grid grid-cols-1 gap-y-1.5 sm:grid-cols-2 sm:gap-x-8">
                        {labelled.map((column) => (
                            <div
                                key={column.key}
                                className="flex items-baseline justify-between gap-4"
                            >
                                <dt className="text-muted-foreground max-w-[45%] shrink-0 text-xs font-medium">
                                    {column.header}
                                </dt>
                                <dd className="min-w-0 text-right text-sm break-words">
                                    {column.cell(row)}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}

                {unlabelled.map((column) => (
                    <div key={column.key} className="min-w-0 text-sm">
                        {column.cell(row)}
                    </div>
                ))}

                {actions.length > 0 && (
                    <div
                        data-card-part="actions"
                        className="flex flex-wrap items-center justify-end gap-2"
                    >
                        {cells(actions)}
                    </div>
                )}
            </div>
        </div>
    );
}
