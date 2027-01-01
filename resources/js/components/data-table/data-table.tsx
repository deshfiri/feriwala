import { useRef, useState, type ReactNode } from 'react';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    LayoutGrid,
    LayoutList,
    Search,
} from '@/components/icons';
import ColumnVisibilityMenu from '@/components/data-table/column-visibility-menu';
import DataTableCard, {
    cardLayout,
    CardSelectAll,
    RowCheckbox,
} from '@/components/data-table/data-table-card';
import DataTableFilters from '@/components/data-table/data-table-filters';
import ListEmptyState from '@/components/data-table/list-empty-state';
import TablePagination from '@/components/data-table/table-pagination';
import { UnderFiltersPlace } from '@/components/data-table/under-filters';
import { useCardMode } from '@/components/data-table/use-card-mode';
import { useHiddenColumns } from '@/components/data-table/use-hidden-columns';
import Traced from '@/components/skeleton/traced';
import ErrorState from '@/components/states/error-state';
import PermissionDeniedState from '@/components/states/permission-denied-state';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { useWaitingRows } from '@/hooks/use-waiting-rows';
import { cn } from '@/lib/utils';
import type { Column, Paginator, TableState } from '@/types';

/**
 * On a phone, a toolbar row that runs to the card's edges and scrolls
 * sideways when its buttons do not fit, rather than breaking into a ragged
 * second and third line. Its padding gives a focus ring room to show.
 */
const PHONE_ROW =
    'max-sm:-mx-4 max-sm:-my-1 max-sm:w-[calc(100%+2rem)] max-sm:flex-nowrap max-sm:overflow-x-auto max-sm:px-4 max-sm:py-1 max-sm:scrollbar-none max-sm:*:shrink-0';

/**
 * A cell's sides: 16px at the table's outer edges, in line with the toolbar
 * and the card's edge, and 12px between columns, so a wide table (nine
 * columns of orders beside the rail) fits its card before it has to scroll
 * (polish, 2026-12-15).
 */
const CELL_X = 'px-3 first:pl-4 last:pr-4';

/**
 * The row's own actions — the last column, the one with no heading — stay in
 * view at the table's end however far the rest scrolls sideways: View and
 * Open are what a wide list is for, and on a computer they were the first
 * thing the card's edge cut off (polish, 2026-12-15). The cell keeps the
 * row's own ground, hovered or selected, and a short fade over its left edge
 * shows there is more passing beneath it; where the table fits, the fade
 * falls on empty padding and nothing changes.
 */
const PINNED =
    'sticky right-0 z-[1] transition-colors before:pointer-events-none before:absolute before:inset-y-0 before:right-full before:w-3 before:bg-inherit before:[mask-image:linear-gradient(to_right,transparent,black)]';

/**
 * A screen's own card that already carries a selection box (the product list
 * draws one) hides the one the table would put beside it.
 */
const OWN_CHECKBOX_HIDES_OURS =
    'group-has-[[data-card-body]_:is(input[type=checkbox],[role=checkbox])]/row:hidden';

/**
 * The table behind roughly seventy ERP screens.
 *
 * Covers §33.6 in one place: search, filters, sorting, server-side pagination,
 * column visibility, bulk actions, export, and the empty, error, and
 * permission-denied states. While other rows are on their way, the ones on screen
 * turn to bars where they stand ({@see useWaitingRows}). Building it once is what
 * stops seventy screens from each inventing their own half of it.
 *
 * Sorting, searching, and paging are all server round trips (§39). The component
 * holds one page of rows and never filters in the browser, because a browser
 * cannot filter rows it was never sent.
 *
 * The toolbar reads left to right in the order someone narrows a list: search
 * first, then filters, then — pushed to the far end — the actions that operate
 * on what is left. On a phone the filters move into a sheet behind one button,
 * which stands beside the search on the same line (owner, 2027-01-02: "no 2
 * line"), the actions with it.
 *
 * Below `md` every row is a card: the screen's own `renderCard`, or one built
 * from the columns (see `Column.card`). From `md` up it is the table.
 */
export default function DataTable<T>({
    columns,
    paginator,
    rowKey,
    state = 'ready',
    board,
    searchable = true,
    searchPlaceholder,
    searchHelp,
    onSearchEnter,
    filters,
    activeFilters = 0,
    actions,
    selection,
    bulkActions,
    renderCard,
    renderTile,
    tileGridClassName = 'grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-3 xl:grid-cols-4',
    viewStorageKey,
    tilesOnly = false,
    emptyState,
    onRetry,
    onlyReload,
    caption,
    stickyHeader = false,
}: {
    columns: Column<T>[];
    paginator: Paginator<T>;
    rowKey: (row: T) => string | number;
    state?: TableState;
    /**
     * Which part of the list is shown (a `ListBoard`): the top of the list's
     * own card, over the search and the filters, never a card apart from it
     * (owner, 2026-12-29).
     */
    board?: ReactNode;
    searchable?: boolean;
    /**
     * What the box searches, from the shared set: `common.search.orders`,
     * "Search orders" (owner, 2026-12-30). Always short, so it is never cut
     * off; what can be typed goes in `searchHelp`.
     */
    searchPlaceholder?: string;
    /**
     * What can be typed ("Search by name, BPC or barcode"): shown on hover, and
     * what a screen reader calls the box.
     */
    searchHelp?: string;
    /**
     * Enter in the search box, with what was typed: lets a list treat a
     * scanned barcode as "open this one" (a scanner types the code, then
     * Enter). The search itself still runs as typed.
     */
    onSearchEnter?: (term: string, clear: () => void) => void;
    /**
     * Filter controls: from `md` up beside the search when all of them fit
     * there, else together on the next line; stacked full width in a bottom
     * sheet behind a "Filter" button on a phone.
     */
    filters?: ReactNode;
    /**
     * How many of `filters` are in force. A phone shows it on the Filter
     * button, the only sign there that the list is narrowed while the
     * controls themselves are tucked away in the sheet.
     */
    activeFilters?: number;
    /** Buttons on the right of the toolbar — export, create, and so on. */
    actions?: ReactNode;
    selection?: {
        selected: Set<string | number>;
        onChange: (selected: Set<string | number>) => void;
    };
    /** Rendered in place of the toolbar while rows are selected. */
    bulkActions?: (selected: Set<string | number>) => ReactNode;
    /**
     * A hand-made card for a row below `md`, where the table is a list of
     * cards rather than a grid that scrolls sideways (§33.6, §33.8). Without
     * it the card is built from the columns and their `card` hints.
     */
    renderCard?: (row: T) => ReactNode;
    /**
     * A tile for the grid view. When given, the toolbar offers a List / Tile
     * switch; the tile fills a responsive grid at every width.
     */
    renderTile?: (row: T) => ReactNode;
    /**
     * The tile grid's columns, when a screen wants other than the default:
     * two to a row on a phone, as a shop shows products, four on a desktop.
     */
    tileGridClassName?: string;
    /** Remembers the chosen view in this browser, per screen. */
    viewStorageKey?: string;
    /**
     * Only the tiles, at every width, with no List / Tile switch: for a list
     * whose rows are full cards of their own, with buttons and figures that a
     * table row cannot hold (My Products). The toolbar, the empty state and
     * the pages stay the list's own.
     */
    tilesOnly?: boolean;
    /**
     * What an empty list says. A `ListEmptyState`, so a search that found
     * nothing says that and not "nothing yet"; an `EmptyState` only where the
     * page itself says something else once the list is narrowed.
     */
    emptyState?: ReactNode;
    onRetry?: () => void;
    /** Inertia partial-reload keys, so a filter change re-fetches only the table. */
    onlyReload?: string[];
    caption?: string;
    /**
     * Keeps the column headings in view on a long table.
     *
     * Off by default because it only works by giving the table its own scroll
     * area, and a table short enough to read in one screen is worse for having
     * one — the page scrolls, then the table scrolls, and neither goes where the
     * reader expected.
     */
    stickyHeader?: boolean;
}) {
    const { t } = useTranslation();
    const { search, setSearch, sort, toggleSort, goToPage } = useTableQuery({
        only: onlyReload,
    });

    const [hidden, toggleColumn] = useHiddenColumns(columns, caption);

    const [view, setView] = useState<'list' | 'tile'>(() => {
        if (tilesOnly && renderTile) return 'tile';
        if (!renderTile || !viewStorageKey) return 'list';

        try {
            return localStorage.getItem(`data-table-view:${viewStorageKey}`) ===
                'tile'
                ? 'tile'
                : 'list';
        } catch {
            return 'list';
        }
    });

    const chooseView = (next: 'list' | 'tile') => {
        setView(next);

        if (!viewStorageKey) return;

        try {
            localStorage.setItem(`data-table-view:${viewStorageKey}`, next);
        } catch {
            // The choice still applies for this visit.
        }
    };

    const tiled = Boolean(renderTile) && view === 'tile';
    // On a phone the tiles of a list stand on the page itself, as a shop's do:
    // a frame around them takes the width two to a row need.
    const unframed = tiled && !tilesOnly;
    const tileGrid = cn(
        'grid p-4',
        unframed && 'max-sm:px-0',
        tileGridClassName,
    );
    const list = useRef<HTMLDivElement>(null);
    const waiting = useWaitingRows(list);

    // `null` until the width is known: both are drawn and the stylesheet
    // picks; after that, only the one on screen.
    const cardMode = useCardMode();
    const [underFilters, setUnderFilters] = useState<HTMLElement | null>(null);
    const showCards = cardMode !== false;
    const showTable = cardMode !== true;

    const visibleColumns = columns.filter((column) => !hidden.has(column.key));

    // The actions column, pinned to the table's end ({@see PINNED}).
    const lastColumn = visibleColumns[visibleColumns.length - 1];
    const pinnedKey =
        lastColumn &&
        (lastColumn.pinned ??
            (Boolean(lastColumn.alwaysVisible) && lastColumn.header === ''))
            ? lastColumn.key
            : null;

    const rows = paginator.data;
    const selectedCount = selection?.selected.size ?? 0;
    const allOnPageSelected =
        rows.length > 0 &&
        rows.every((row) => selection?.selected.has(rowKey(row)));

    const toggleAllOnPage = () => {
        if (!selection) return;

        const next = new Set(selection.selected);

        if (allOnPageSelected) {
            rows.forEach((row) => next.delete(rowKey(row)));
        } else {
            rows.forEach((row) => next.add(rowKey(row)));
        }

        selection.onChange(next);
    };

    const toggleRow = (row: T) => {
        if (!selection) return;

        const key = rowKey(row);
        const next = new Set(selection.selected);

        if (next.has(key)) {
            next.delete(key);
        } else {
            next.add(key);
        }

        selection.onChange(next);
    };

    const body = () => {
        if (state === 'forbidden') return <PermissionDeniedState />;
        if (state === 'error') return <ErrorState onRetry={onRetry} />;
        if (rows.length === 0) {
            return emptyState ?? <ListEmptyState />;
        }

        if (tiled && renderTile) {
            if (waiting?.tiles) {
                return <Traced trace={waiting.tiles} className={tileGrid} />;
            }

            return (
                <div data-rows="tiles" className={tileGrid}>
                    {rows.map((row) => {
                        const key = rowKey(row);
                        const isSelected = selection?.selected.has(key);

                        return (
                            <div
                                key={key}
                                data-selected={isSelected || undefined}
                                className="bg-card border-border data-[selected]:border-brand relative flex min-w-0 flex-col rounded-xl border shadow-sm transition-colors"
                            >
                                {selection && (
                                    <div className="bg-card/90 absolute top-2 left-2 z-10 rounded-md p-1">
                                        <Checkbox
                                            checked={isSelected}
                                            onCheckedChange={() =>
                                                toggleRow(row)
                                            }
                                            aria-label="Select row"
                                        />
                                    </div>
                                )}
                                {renderTile(row)}
                            </div>
                        );
                    })}
                </div>
            );
        }

        // One layout for every card on the page, read from all its rows.
        const layout =
            showCards && !renderCard ? cardLayout(visibleColumns, rows) : null;

        return (
            <>
                {/* Cards below md: the screen's own, or built from its columns. */}
                {showCards && waiting?.cards && (
                    <Traced
                        trace={waiting.cards}
                        className="divide-border divide-y md:hidden"
                    />
                )}
                {showCards && !waiting?.cards && (
                    <div
                        data-rows="cards"
                        className="divide-border divide-y md:hidden"
                    >
                        {selection && (
                            <CardSelectAll
                                checked={allOnPageSelected}
                                onToggle={toggleAllOnPage}
                                label={t('access.roles.select_all')}
                            />
                        )}

                        {rows.map((row) => {
                            const key = rowKey(row);
                            const isSelected =
                                selection?.selected.has(key) ?? false;

                            if (!renderCard) {
                                return (
                                    layout && (
                                        <DataTableCard
                                            key={key}
                                            row={row}
                                            layout={layout}
                                            selected={isSelected}
                                            onToggle={
                                                selection
                                                    ? () => toggleRow(row)
                                                    : undefined
                                            }
                                        />
                                    )
                                );
                            }

                            if (!selection) {
                                return (
                                    <div key={key} className="px-4 py-3">
                                        {renderCard(row)}
                                    </div>
                                );
                            }

                            return (
                                <div
                                    key={key}
                                    data-selected={isSelected || undefined}
                                    className="group/row data-[selected]:bg-brand-subtle flex gap-3 px-4 py-3 transition-colors"
                                >
                                    <RowCheckbox
                                        checked={isSelected}
                                        onToggle={() => toggleRow(row)}
                                        className={OWN_CHECKBOX_HIDES_OURS}
                                    />
                                    <div
                                        data-card-body
                                        className="min-w-0 flex-1"
                                    >
                                        {renderCard(row)}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}

                {showTable && (
                    <div
                        data-slot="data-table-scroll"
                        // Inertia keeps where this box was scrolled, for Back.
                        scroll-region=""
                        className={cn(
                            'hidden overflow-x-auto md:block',
                            // Sticky needs a scroll container with a height to stick
                            // inside; without one the heading has nothing to hold on
                            // to and simply scrolls away with the page.
                            stickyHeader && 'max-h-[70vh] overflow-y-auto',
                        )}
                    >
                        <table className="w-full border-collapse text-sm">
                            {caption && (
                                <caption className="sr-only">{caption}</caption>
                            )}

                            <thead
                                className={cn(
                                    stickyHeader && 'sticky top-0 z-10',
                                )}
                            >
                                {/* The heading ground is opaque, so a floating
                                heading never lets rows read through it. */}
                                <tr className="border-border bg-surface-subtle border-b">
                                    {selection && (
                                        <th
                                            scope="col"
                                            className={cn('h-10 w-10', CELL_X)}
                                        >
                                            <Checkbox
                                                checked={allOnPageSelected}
                                                onCheckedChange={
                                                    toggleAllOnPage
                                                }
                                                aria-label="Select all rows on this page"
                                            />
                                        </th>
                                    )}

                                    {visibleColumns.map((column) => {
                                        const isSorted =
                                            sort?.column === column.key;

                                        return (
                                            <th
                                                key={column.key}
                                                scope="col"
                                                style={{ width: column.width }}
                                                className={cn(
                                                    'text-muted-foreground text-2xs h-10 font-semibold tracking-wider whitespace-nowrap uppercase',
                                                    CELL_X,
                                                    column.align === 'end'
                                                        ? 'text-right'
                                                        : 'text-left',
                                                    column.priority ===
                                                        'secondary' &&
                                                        'hidden lg:table-cell',
                                                    column.priority ===
                                                        'tertiary' &&
                                                        'hidden xl:table-cell',
                                                    column.key === pinnedKey &&
                                                        cn(
                                                            PINNED,
                                                            'bg-surface-subtle',
                                                        ),
                                                )}
                                                aria-sort={
                                                    isSorted
                                                        ? sort.direction ===
                                                          'asc'
                                                            ? 'ascending'
                                                            : 'descending'
                                                        : undefined
                                                }
                                            >
                                                {column.sortable ? (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            toggleSort(
                                                                column.key,
                                                            )
                                                        }
                                                        className={cn(
                                                            'hover:text-foreground focus-visible:ring-ring/50 -mx-1 inline-flex items-center gap-1 rounded-md px-1 uppercase transition-colors focus-visible:ring-2 focus-visible:outline-hidden',
                                                            isSorted &&
                                                                'text-foreground',
                                                            column.align ===
                                                                'end' &&
                                                                'flex-row-reverse',
                                                        )}
                                                    >
                                                        {column.header}
                                                        {!isSorted ? (
                                                            <ArrowUpDown
                                                                className="size-3 opacity-50"
                                                                aria-hidden="true"
                                                            />
                                                        ) : sort.direction ===
                                                          'asc' ? (
                                                            <ArrowUp
                                                                className="text-brand size-3"
                                                                aria-hidden="true"
                                                            />
                                                        ) : (
                                                            <ArrowDown
                                                                className="text-brand size-3"
                                                                aria-hidden="true"
                                                            />
                                                        )}
                                                    </button>
                                                ) : (
                                                    column.header
                                                )}
                                            </th>
                                        );
                                    })}
                                </tr>
                            </thead>

                            {waiting?.table ? (
                                <Traced as="tbody" trace={waiting.table} />
                            ) : (
                                <tbody data-rows="table">
                                    {rows.map((row) => {
                                        const key = rowKey(row);
                                        const isSelected =
                                            selection?.selected.has(key);

                                        return (
                                            <tr
                                                key={key}
                                                data-selected={
                                                    isSelected || undefined
                                                }
                                                className="group/tr border-border hover:bg-surface-hover data-[selected]:bg-brand-subtle border-b transition-colors last:border-b-0"
                                            >
                                                {selection && (
                                                    <td
                                                        className={cn(
                                                            'h-(--table-row-height) py-2',
                                                            CELL_X,
                                                        )}
                                                    >
                                                        <Checkbox
                                                            checked={isSelected}
                                                            onCheckedChange={() =>
                                                                toggleRow(row)
                                                            }
                                                            aria-label="Select row"
                                                        />
                                                    </td>
                                                )}

                                                {visibleColumns.map(
                                                    (column) => (
                                                        <td
                                                            key={column.key}
                                                            className={cn(
                                                                'h-(--table-row-height) py-2 align-middle',
                                                                CELL_X,
                                                                column.align ===
                                                                    'end' &&
                                                                    'text-right tabular-nums',
                                                                column.priority ===
                                                                    'secondary' &&
                                                                    'hidden lg:table-cell',
                                                                column.priority ===
                                                                    'tertiary' &&
                                                                    'hidden xl:table-cell',
                                                                column.key ===
                                                                    pinnedKey &&
                                                                    cn(
                                                                        PINNED,
                                                                        'bg-card group-hover/tr:bg-surface-hover group-data-[selected]/tr:bg-brand-subtle',
                                                                    ),
                                                            )}
                                                        >
                                                            {column.cell(row)}
                                                        </td>
                                                    ),
                                                )}
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            )}
                        </table>
                    </div>
                )}
            </>
        );
    };

    /*
     * A list with no search, filters, actions or view switch has only the
     * column menu to put in its toolbar, and a card list (below `md`) has no
     * columns to choose: there the band would stand empty above the first
     * card, so it is not drawn at all. Nor anywhere, when no column can be
     * hidden either.
     */
    const toolbarHasControls =
        (selectedCount > 0 && Boolean(bulkActions)) ||
        searchable ||
        Boolean(filters) ||
        Boolean(actions) ||
        (Boolean(renderTile) && !tilesOnly);
    const columnsToggleable = columns.some((column) => !column.alwaysVisible);

    return (
        <div
            ref={list}
            aria-busy={waiting !== null || undefined}
            className={cn(
                'bg-card overflow-hidden rounded-xl border shadow-sm',
                unframed &&
                    'max-sm:overflow-visible max-sm:rounded-none max-sm:border-0 max-sm:bg-transparent max-sm:shadow-none',
            )}
        >
            {waiting && (
                <p role="status" className="sr-only">
                    {t('common.table.loading')}
                </p>
            )}
            {board}
            <div
                data-slot="data-table-toolbar"
                className={cn(
                    'flex min-h-14 flex-wrap items-center gap-2 border-b px-4 py-3',
                    selectedCount === 0 && 'max-md:flex-nowrap',
                    unframed && 'max-sm:min-h-0 max-sm:border-b-0 max-sm:p-0',
                    !toolbarHasControls &&
                        (columnsToggleable ? 'max-md:hidden' : 'hidden'),
                )}
            >
                {selectedCount > 0 && bulkActions ? (
                    <>
                        <span className="text-sm font-medium tabular-nums">
                            {t('common.table.rows_selected', {
                                count: selectedCount,
                            })}
                        </span>
                        <div
                            className={cn(
                                'ml-auto flex flex-wrap items-center gap-2',
                                PHONE_ROW,
                            )}
                        >
                            {bulkActions(selection!.selected)}
                        </div>
                    </>
                ) : (
                    <>
                        {(searchable || filters) && (
                            // The search and the filters fill the line up to the
                            // buttons at its end, which stay there when some of the
                            // filters go to the next one.
                            <div
                                data-slot="data-table-controls"
                                className="contents md:flex md:min-w-80 md:flex-1 md:flex-wrap md:items-center md:gap-2"
                            >
                                {searchable && (
                                    // From `sm` it keeps a readable width at every size:
                                    // filters with no room beside it go to the next line.
                                    <div
                                        data-slot="data-table-search"
                                        className="relative min-w-0 flex-1 md:max-w-xs md:min-w-56"
                                    >
                                        <Search
                                            className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2"
                                            aria-hidden="true"
                                        />
                                        <Input
                                            value={search}
                                            onChange={(event) =>
                                                setSearch(event.target.value)
                                            }
                                            placeholder={
                                                searchPlaceholder ??
                                                t(
                                                    'common.table.search_placeholder',
                                                )
                                            }
                                            title={searchHelp}
                                            aria-label={
                                                searchHelp ??
                                                searchPlaceholder ??
                                                t(
                                                    'common.table.search_placeholder',
                                                )
                                            }
                                            onKeyDown={(event) => {
                                                if (
                                                    event.key === 'Enter' &&
                                                    onSearchEnter &&
                                                    search.trim() !== ''
                                                ) {
                                                    event.preventDefault();
                                                    onSearchEnter(
                                                        search.trim(),
                                                        () => setSearch(''),
                                                    );
                                                }
                                            }}
                                            // A thumb's height on a phone, and the buttons
                                            // beside it with it; the toolbar's from `md`.
                                            className="h-10 pr-1.5 pl-8 md:h-8"
                                            type="search"
                                        />
                                    </div>
                                )}

                                {filters && cardMode !== true && (
                                    <div
                                        data-slot="data-table-filters"
                                        className="contents max-md:hidden"
                                    >
                                        <UnderFiltersPlace value={underFilters}>
                                            {filters}
                                        </UnderFiltersPlace>
                                    </div>
                                )}
                            </div>
                        )}

                        <div
                            className={cn(
                                'flex shrink-0 items-center gap-2 empty:hidden md:ml-auto md:shrink md:flex-wrap md:self-start max-md:[&_[data-slot=button]]:h-10! max-md:[&_select]:h-10!',
                            )}
                        >
                            {filters && cardMode !== false && (
                                <DataTableFilters
                                    filters={filters}
                                    activeCount={activeFilters}
                                    // Its word leaves the search too little room
                                    // beside the list and tile buttons.
                                    iconOnly={Boolean(renderTile) && !tilesOnly}
                                    summary={
                                        paginator.total > 0
                                            ? t('common.table.showing', {
                                                  from: paginator.from ?? 0,
                                                  to: paginator.to ?? 0,
                                                  total: paginator.total,
                                              })
                                            : t('common.table.no_results')
                                    }
                                />
                            )}
                            {actions}
                            {renderTile && !tilesOnly && (
                                <div
                                    role="group"
                                    aria-label={t('common.table.view')}
                                    className="border-input flex overflow-hidden rounded-lg border"
                                >
                                    {(
                                        [
                                            ['list', LayoutList],
                                            ['tile', LayoutGrid],
                                        ] as const
                                    ).map(([mode, Icon]) => (
                                        <Button
                                            key={mode}
                                            type="button"
                                            variant={
                                                view === mode
                                                    ? 'secondary'
                                                    : 'ghost'
                                            }
                                            size="sm"
                                            aria-pressed={view === mode}
                                            onClick={() => chooseView(mode)}
                                            className="h-8 rounded-none px-2.5"
                                        >
                                            <Icon
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            <span className="sr-only">
                                                {t(`common.table.view_${mode}`)}
                                            </span>
                                        </Button>
                                    ))}
                                </div>
                            )}
                            {/* A card shows what it shows; the menu is for the table. */}
                            {!tiled && cardMode !== true && (
                                <ColumnVisibilityMenu
                                    className="max-md:hidden"
                                    columns={columns}
                                    hidden={hidden}
                                    onToggle={toggleColumn}
                                />
                            )}
                        </div>
                        {filters && cardMode !== true && (
                            <div
                                ref={setUnderFilters}
                                data-slot="data-table-under-filters"
                                className="w-full empty:hidden max-md:hidden"
                            />
                        )}
                    </>
                )}
            </div>

            {body()}

            {state === 'ready' && rows.length > 0 && (
                <TablePagination
                    paginator={paginator}
                    onPageChange={goToPage}
                />
            )}
        </div>
    );
}
