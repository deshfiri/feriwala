import type { ReactNode } from 'react';

/**
 * Laravel's length-aware paginator, as it arrives over Inertia.
 *
 * Pagination is always server-side (§39). The client never holds a full result
 * set — a partner with 40,000 orders would otherwise ship 40,000 rows to a phone.
 */
export type Paginator<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
    total: number;
};

export type SortDirection = 'asc' | 'desc';

export type TableSort = {
    column: string;
    direction: SortDirection;
};

/**
 * How important a column is when space runs out.
 *
 * `primary` columns survive on the narrowest screen; `secondary` ones are the
 * first to go, and `tertiary` ones show only on a wide screen. Marking every column primary defeats the purpose — choose the
 * two or three that let someone decide what to do with the row.
 */
export type ColumnPriority = 'primary' | 'secondary' | 'tertiary';

/**
 * Where a column goes on the card a table becomes on a phone.
 *
 * Below `md` a table without its own `renderCard` shows each row as a card
 * built from its columns:
 *
 * - `title` — the heading, the row's name or reference. Default: the first
 *   column.
 * - `aside` — beside the heading on the right, for something short that
 *   reads without a label: the key amount. Default: the first end-aligned
 *   primary column, unless it shows a bare number.
 * - `badge` — a pill on a line of its own under the heading. Default: a
 *   column keyed `status` or `state`. (A status whose labels are all short
 *   may go to the `aside` instead.)
 * - `field` — a label-and-value line. Default for the rest, except
 *   `tertiary` columns.
 * - `actions` — the foot of the card. Default: an `alwaysVisible` column
 *   with no header (the row's actions).
 * - `hidden` — left off the card.
 *
 * Marking any column `title` (or `aside`) replaces that default rather than
 * adding to it. A bare count or quantity belongs in a `field`, where its
 * label says what it counts.
 */
export type CardSlot =
    | 'title'
    | 'aside'
    | 'badge'
    | 'field'
    | 'actions'
    | 'hidden';

export type Column<T> = {
    /** Stable key, also used as the sort parameter sent to the server. */
    key: string;
    header: string;
    cell: (row: T) => ReactNode;
    align?: 'start' | 'end';
    sortable?: boolean;
    priority?: ColumnPriority;
    /** Hidden by default but offered in the column menu. */
    hiddenByDefault?: boolean;
    /** Excluded from the column menu — for a row's actions cell. */
    alwaysVisible?: boolean;
    /**
     * Kept in view at the table's end while the rest scrolls sideways. The
     * last column is, by default, when it holds the row's actions (no heading,
     * always visible); `false` for one that is empty on most rows, where the
     * pinned cell would only cover the column beside it.
     */
    pinned?: boolean;
    width?: string;
    /** Its place on the phone card; see {@link CardSlot}. */
    card?: CardSlot;
};

/**
 * What the table is currently showing.
 *
 * Every table can be in any of these; §33.10 requires all of them to exist
 * rather than only the happy path.
 */
export type TableState = 'ready' | 'loading' | 'error' | 'forbidden';
