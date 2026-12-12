import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    LayoutGrid,
    LayoutList,
    Search,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import ColumnVisibilityMenu from '@/components/data-table/column-visibility-menu';
import TablePagination from '@/components/data-table/table-pagination';
import EmptyState from '@/components/states/empty-state';
import ErrorState from '@/components/states/error-state';
import PermissionDeniedState from '@/components/states/permission-denied-state';
import TableSkeleton from '@/components/states/table-skeleton';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useQueryReloading } from '@/hooks/use-navigation-pending';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Column, Paginator, TableState } from '@/types';

/**
 * The table behind roughly fifty ERP screens.
 *
 * Covers §33.6 in one place: search, filters, sorting, server-side pagination,
 * column visibility, bulk actions, export, and the loading, empty, error, and
 * permission-denied states. Building it once is what stops fifty screens from
 * each inventing their own half of it.
 *
 * Sorting, searching, and paging are all server round trips (§39). The component
 * holds one page of rows and never filters in the browser, because a browser
 * cannot filter rows it was never sent.
 *
 * The toolbar reads left to right in the order someone narrows a list: search
 * first, then filters, then — pushed to the far end — the actions that operate
 * on what is left. On a phone the search takes the full width and the rest wraps
 * beneath it, so no control is clipped off the edge.
 */
export default function DataTable<T>({
    columns,
    paginator,
    rowKey,
    state = 'ready',
    searchable = true,
    searchPlaceholder,
    onSearchEnter,
    filters,
    actions,
    selection,
    bulkActions,
    renderCard,
    renderTile,
    tileGridClassName = 'gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4',
    viewStorageKey,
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
    searchable?: boolean;
    searchPlaceholder?: string;
    /**
     * Enter in the search box, with what was typed: lets a list treat a
     * scanned barcode as "open this one" (a scanner types the code, then
     * Enter). The search itself still runs as typed.
     */
    onSearchEnter?: (term: string, clear: () => void) => void;
    /** Filter controls rendered in the toolbar. */
    filters?: ReactNode;
    /** Buttons on the right of the toolbar — export, create, and so on. */
    actions?: ReactNode;
    selection?: {
        selected: Set<string | number>;
        onChange: (selected: Set<string | number>) => void;
    };
    /** Rendered in place of the toolbar while rows are selected. */
    bulkActions?: (selected: Set<string | number>) => ReactNode;
    /**
     * Mobile presentation. When given, rows become cards below `md` instead of
     * scrolling sideways — the difference between a usable phone screen and a
     * table nobody can read (§33.6, §33.8).
     */
    renderCard?: (row: T) => ReactNode;
    /**
     * A tile for the grid view. When given, the toolbar offers a List / Tile
     * switch; the tile fills a responsive grid at every width.
     */
    renderTile?: (row: T) => ReactNode;
    /** The tile grid's columns, when a screen wants other than the default. */
    tileGridClassName?: string;
    /** Remembers the chosen view in this browser, per screen. */
    viewStorageKey?: string;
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

    const [hidden, setHidden] = useState<Set<string>>(
        () =>
            new Set(
                columns
                    .filter((column) => column.hiddenByDefault)
                    .map((column) => column.key),
            ),
    );

    const [view, setView] = useState<'list' | 'tile'>(() => {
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
    const reloading = useQueryReloading();

    const visibleColumns = columns.filter((column) => !hidden.has(column.key));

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
        if (state === 'loading' || (state === 'ready' && reloading)) {
            // The page being replaced is the best guide to the one coming: the
            // same number of rows, in the same view.
            const placeholderRows =
                rows.length > 0
                    ? rows.length
                    : paginator.per_page > 10
                      ? 8
                      : paginator.per_page;

            if (tiled) {
                return (
                    <div
                        role="status"
                        aria-busy="true"
                        className={cn('grid p-4', tileGridClassName)}
                    >
                        <span className="sr-only">
                            {t('common.table.loading')}
                        </span>
                        {Array.from({ length: placeholderRows }).map(
                            (_, index) => (
                                <div
                                    key={index}
                                    className="bg-card overflow-hidden rounded-xl border shadow-sm"
                                >
                                    <div
                                        className="bg-muted aspect-square animate-pulse"
                                        style={{
                                            animationDelay: `${index * 40}ms`,
                                        }}
                                    />
                                    <div className="space-y-2 p-3">
                                        <div className="bg-muted h-4 w-3/4 animate-pulse rounded-full" />
                                        <div className="bg-muted h-3 w-1/2 animate-pulse rounded-full" />
                                        <div className="bg-muted h-3 w-1/3 animate-pulse rounded-full" />
                                    </div>
                                </div>
                            ),
                        )}
                    </div>
                );
            }

            return (
                <TableSkeleton
                    columns={visibleColumns.length}
                    rows={placeholderRows}
                />
            );
        }
        if (rows.length === 0) {
            return (
                emptyState ?? (
                    <EmptyState
                        description={
                            search ? t('common.table.no_results') : undefined
                        }
                    />
                )
            );
        }

        if (tiled && renderTile) {
            return (
                <div className={cn('grid p-4', tileGridClassName)}>
                    {rows.map((row) => {
                        const key = rowKey(row);
                        const isSelected = selection?.selected.has(key);

                        return (
                            <div
                                key={key}
                                data-selected={isSelected || undefined}
                                className="bg-card border-border data-[selected]:border-brand relative flex flex-col rounded-xl border shadow-sm transition-colors"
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

        return (
            <>
                {/* Cards below md when the caller supplies a mobile shape. */}
                {renderCard && (
                    <div className="divide-border divide-y md:hidden">
                        {rows.map((row) => (
                            <div key={rowKey(row)} className="px-4 py-3">
                                {renderCard(row)}
                            </div>
                        ))}
                    </div>
                )}

                <div
                    className={cn(
                        'overflow-x-auto',
                        renderCard && 'hidden md:block',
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
                            className={cn(stickyHeader && 'sticky top-0 z-10')}
                        >
                            {/* The heading ground is opaque, so a floating
                                heading never lets rows read through it. */}
                            <tr className="border-border bg-surface-subtle border-b">
                                {selection && (
                                    <th scope="col" className="h-10 w-10 px-4">
                                        <Checkbox
                                            checked={allOnPageSelected}
                                            onCheckedChange={toggleAllOnPage}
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
                                                'text-muted-foreground text-2xs h-10 px-4 font-semibold tracking-wider whitespace-nowrap uppercase',
                                                column.align === 'end'
                                                    ? 'text-right'
                                                    : 'text-left',
                                                column.priority ===
                                                    'secondary' &&
                                                    'hidden lg:table-cell',
                                                column.priority ===
                                                    'tertiary' &&
                                                    'hidden xl:table-cell',
                                            )}
                                            aria-sort={
                                                isSorted
                                                    ? sort.direction === 'asc'
                                                        ? 'ascending'
                                                        : 'descending'
                                                    : undefined
                                            }
                                        >
                                            {column.sortable ? (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        toggleSort(column.key)
                                                    }
                                                    className={cn(
                                                        'hover:text-foreground -mx-1 inline-flex items-center gap-1 rounded px-1 uppercase transition-colors',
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

                        <tbody>
                            {rows.map((row) => {
                                const key = rowKey(row);
                                const isSelected = selection?.selected.has(key);

                                return (
                                    <tr
                                        key={key}
                                        data-selected={isSelected || undefined}
                                        className="border-border hover:bg-surface-hover data-[selected]:bg-brand-subtle border-b transition-colors last:border-b-0"
                                    >
                                        {selection && (
                                            <td className="h-(--table-row-height) px-4 py-2">
                                                <Checkbox
                                                    checked={isSelected}
                                                    onCheckedChange={() =>
                                                        toggleRow(row)
                                                    }
                                                    aria-label="Select row"
                                                />
                                            </td>
                                        )}

                                        {visibleColumns.map((column) => (
                                            <td
                                                key={column.key}
                                                className={cn(
                                                    'h-(--table-row-height) px-4 py-2 align-middle',
                                                    column.align === 'end' &&
                                                        'text-right tabular-nums',
                                                    column.priority ===
                                                        'secondary' &&
                                                        'hidden lg:table-cell',
                                                    column.priority ===
                                                        'tertiary' &&
                                                        'hidden xl:table-cell',
                                                )}
                                            >
                                                {column.cell(row)}
                                            </td>
                                        ))}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </>
        );
    };

    return (
        <div className="bg-card overflow-hidden rounded-xl border shadow-sm">
            <div className="flex min-h-14 flex-wrap items-center gap-2 border-b px-4 py-3">
                {selectedCount > 0 && bulkActions ? (
                    <>
                        <span className="text-sm font-medium tabular-nums">
                            {t('common.table.rows_selected', {
                                count: selectedCount,
                            })}
                        </span>
                        <div className="ml-auto flex flex-wrap items-center gap-2">
                            {bulkActions(selection!.selected)}
                        </div>
                    </>
                ) : (
                    <>
                        {searchable && (
                            <div className="relative w-full sm:w-auto sm:max-w-xs sm:flex-1">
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
                                        t('common.table.search_placeholder')
                                    }
                                    aria-label={
                                        searchPlaceholder ??
                                        t('common.table.search_placeholder')
                                    }
                                    onKeyDown={(event) => {
                                        if (
                                            event.key === 'Enter' &&
                                            onSearchEnter &&
                                            search.trim() !== ''
                                        ) {
                                            event.preventDefault();
                                            onSearchEnter(search.trim(), () =>
                                                setSearch(''),
                                            );
                                        }
                                    }}
                                    className="h-8 pl-8 text-sm"
                                    type="search"
                                />
                            </div>
                        )}

                        {filters}

                        <div className="ml-auto flex flex-wrap items-center gap-2">
                            {actions}
                            {renderTile && (
                                <div
                                    role="group"
                                    aria-label={t('common.table.view')}
                                    className="border-input flex overflow-hidden rounded-md border"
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
                            {!tiled && (
                                <ColumnVisibilityMenu
                                    columns={columns}
                                    hidden={hidden}
                                    onToggle={(key) =>
                                        setHidden((current) => {
                                            const next = new Set(current);

                                            if (next.has(key)) {
                                                next.delete(key);
                                            } else {
                                                next.add(key);
                                            }

                                            return next;
                                        })
                                    }
                                />
                            )}
                        </div>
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
