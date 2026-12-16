import { router } from '@inertiajs/react';
import { useEffect, useState, type RefObject } from 'react';
import { traceOf, type Trace } from '@/lib/skeleton/trace';

/** A list that answers sooner than this simply changes its rows. */
const PATIENCE_MS = 250;

/** The ways a list draws its rows; `data-rows` on their container names one. */
export type RowsKind = 'table' | 'cards' | 'tiles';
export type WaitingRows = Partial<Record<RowsKind, Trace>>;

/**
 * While a list waits for other rows -- a search, a filter, a sort, another page
 * -- the rows it is showing, traced where they stand: the list keeps its height,
 * its columns and its place, and only what is about to change turns to bars.
 *
 * Null when it is not waiting, and when it had no rows to trace. A reload to the
 * same address (the realtime refresh) is not a wait: the rows are still right.
 */
export function useWaitingRows(
    list: RefObject<HTMLElement | null>,
): WaitingRows | null {
    const [waiting, setWaiting] = useState<WaitingRows | null>(null);

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;

        const stop = () => {
            clearTimeout(timer);
            setWaiting(null);
        };

        const offStart = router.on('start', (event) => {
            const { visit } = event.detail;

            if (
                visit.method !== 'get' ||
                visit.prefetch ||
                visit.url.pathname !== window.location.pathname ||
                visit.url.search === window.location.search
            ) {
                return;
            }

            clearTimeout(timer);
            timer = setTimeout(() => {
                const rows: WaitingRows = {};

                list.current
                    ?.querySelectorAll<HTMLElement>(
                        '[data-rows]:not([data-skeleton])',
                    )
                    .forEach((element) => {
                        rows[element.dataset.rows as RowsKind] =
                            traceOf(element);
                    });

                if (Object.keys(rows).length > 0) {
                    setWaiting(rows);
                }
            }, PATIENCE_MS);
        });

        const offFinish = router.on('finish', stop);

        return () => {
            offStart();
            offFinish();
            clearTimeout(timer);
        };
    }, [list]);

    return waiting;
}
