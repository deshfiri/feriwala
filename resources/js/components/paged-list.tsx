import { useState, type ReactNode } from 'react';
import TablePagination from '@/components/data-table/table-pagination';
import { cn } from '@/lib/utils';
import type { Paginator } from '@/types';

/** The page the address asks for, or the first. */
function pageFromAddress(pageKey: string): number {
    if (typeof window === 'undefined') {
        return 1;
    }

    const page = Number.parseInt(
        new URLSearchParams(window.location.search).get(pageKey) ?? '',
        10,
    );

    return Number.isFinite(page) && page > 0 ? page : 1;
}

/**
 * A list the server sends whole and bounded — a history, a log, a set of
 * notes — shown a page at a time, under the same footer the tables use.
 *
 * `children` draws the page's rows with the screen's own markup; this only
 * decides which rows those are. A list that fits on one page has no footer.
 *
 * The page is kept in the address under `pageKey` (`history_page`, say), so a
 * reload or the browser's Back lands on the page that was open. Changing page
 * replaces the address rather than adding to history, as a tab does
 * ({@see useUrlTab}): paging through a list is not leaving the screen. A page
 * past the end — the list grew shorter since — shows the last.
 *
 * A list that can grow without limit belongs on the server instead
 * (`paginate()` and {@see TablePagination}): this one still sends every row.
 *
 * `bleed` is for a list inside a padded {@see SectionCard}: the footer then
 * reaches the card's edges and bottom, as a table's does.
 */
export default function PagedList<T>({
    items,
    perPage = 10,
    pageKey,
    bleed = false,
    className,
    children,
}: {
    items: T[];
    perPage?: number;
    /** The address's name for this list's page: `history_page`, say. */
    pageKey: string;
    /** The list sits in a padded card: the footer runs to its edges. */
    bleed?: boolean;
    /** Classes for the footer. */
    className?: string;
    children: (pageItems: T[]) => ReactNode;
}) {
    const [requested, setRequested] = useState(() => pageFromAddress(pageKey));

    const lastPage = Math.max(1, Math.ceil(items.length / perPage));
    const current = Math.min(Math.max(requested, 1), lastPage);
    const start = (current - 1) * perPage;
    const pageItems = items.slice(start, start + perPage);

    const paginator: Paginator<T> = {
        data: pageItems,
        current_page: current,
        last_page: lastPage,
        per_page: perPage,
        from: pageItems.length > 0 ? start + 1 : null,
        to: pageItems.length > 0 ? start + pageItems.length : null,
        total: items.length,
    };

    const changePage = (page: number) => {
        const next = Math.min(Math.max(page, 1), lastPage);

        setRequested(next);

        const url = new URL(window.location.href);

        if (next === 1) {
            url.searchParams.delete(pageKey);
        } else {
            url.searchParams.set(pageKey, String(next));
        }

        window.history.replaceState(window.history.state, '', url);
    };

    return (
        <>
            {children(pageItems)}

            {items.length > perPage && (
                <TablePagination
                    paginator={paginator}
                    onPageChange={changePage}
                    className={cn(
                        bleed &&
                            '-mx-(--section-card-edge) mt-(--section-card-edge) -mb-(--section-card-edge)',
                        className,
                    )}
                />
            )}
        </>
    );
}
