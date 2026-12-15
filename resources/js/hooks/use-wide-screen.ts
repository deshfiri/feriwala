import { useSyncExternalStore } from 'react';

const WIDE_QUERY = '(min-width: 80rem)';

/**
 * True on a wide desktop screen (Tailwind `xl`, 1280px and up).
 *
 * For the few headers that keep their original desktop arrangement there (a
 * way back among the actions) while phones and tablets use PageHeader's `back`
 * link above the title. Prefer plain CSS breakpoints wherever the markup is the
 * same; this is only for a swap of what is rendered.
 */
export function useWideScreen(): boolean {
    return useSyncExternalStore(
        (notify) => {
            const query = window.matchMedia(WIDE_QUERY);
            query.addEventListener('change', notify);

            return () => query.removeEventListener('change', notify);
        },
        () => window.matchMedia(WIDE_QUERY).matches,
        () => false,
    );
}
