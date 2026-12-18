import { router } from '@inertiajs/react';
import { useEffect } from 'react';

/** Where the catalogue's card grid shows five to a row (Tailwind's `xl`). */
const WIDE = '(min-width: 1280px)';

/**
 * Full rows at every width (owner, 2026-12-19): 25 cards a page where five
 * share a row, 24 where two, three or four do, so no page ends on a half-empty
 * row. The choice is kept in a cookie the server reads, so the next page loads
 * at the right size; only a size the server did not yet know reloads the list.
 */
export function useFullRows(current: number, wide = 25, narrow = 24): void {
    useEffect(() => {
        if (typeof window.matchMedia !== 'function') {
            return;
        }

        const media = window.matchMedia(WIDE);

        const fit = () => {
            const wanted = media.matches ? wide : narrow;

            document.cookie = `catalog_per_page=${wanted}; path=/; max-age=31536000; samesite=lax`;

            if (wanted !== current) {
                router.reload({
                    data: { per_page: wanted },
                    only: ['products'],
                    replace: true,
                });
            }
        };

        fit();
        media.addEventListener('change', fit);

        return () => media.removeEventListener('change', fit);
    }, [current, wide, narrow]);
}
