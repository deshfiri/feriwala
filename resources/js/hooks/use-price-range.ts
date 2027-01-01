import { useCallback, useEffect, useRef, useState } from 'react';
import type { useTableQuery } from '@/hooks/use-table-query';

const PAUSE = 600;

/**
 * The lowest and highest price a list is narrowed to.
 *
 * Applied after a pause in typing, as the search is, and at once by `apply`
 * (Enter, or leaving the box). On a phone the boxes are in the filter sheet,
 * and closing it does not reliably count as leaving one. Both bounds go in one
 * request, so a quick second one never drops the first. The server decides
 * whether a bound is a sensible amount.
 */
export function usePriceRange(
    applied: { price_min?: string | null; price_max?: string | null },
    setFilters: ReturnType<typeof useTableQuery>['setFilters'],
) {
    const [min, setMin] = useState(applied.price_min ?? '');
    const [max, setMax] = useState(applied.price_max ?? '');
    const sent = useRef(`${min}|${max}`);

    const apply = useCallback(() => {
        const next = `${min.trim()}|${max.trim()}`;

        if (next === sent.current) {
            return;
        }

        sent.current = next;
        setFilters({
            price_min: min.trim() || undefined,
            price_max: max.trim() || undefined,
        });
    }, [min, max, setFilters]);

    useEffect(() => {
        const timer = setTimeout(apply, PAUSE);

        return () => clearTimeout(timer);
    }, [apply]);

    return { min, setMin, max, setMax, apply };
}
