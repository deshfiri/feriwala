import { useCallback, useState } from 'react';
import { rememberPlace } from '@/lib/back-navigation';

/**
 * A page's tab, kept in the address as `?tab=` so a link can open a page on
 * the tab it is about and a reload stays where it was, and Back returns to
 * it. Changing tab replaces the address rather than adding history: tabs are
 * not pages.
 */
export function useUrlTab<T extends string>(
    tabs: readonly T[],
    fallback: T,
): [T, (tab: string) => void] {
    const read = (): T => {
        if (typeof window === 'undefined') {
            return fallback;
        }

        const value = new URLSearchParams(window.location.search).get('tab');

        return tabs.includes(value as T) ? (value as T) : fallback;
    };

    const [tab, setTab] = useState<T>(read);

    const change = useCallback(
        (next: string) => {
            if (!tabs.includes(next as T)) {
                return;
            }

            setTab(next as T);

            const url = new URL(window.location.href);

            if (next === fallback) {
                url.searchParams.delete('tab');
            } else {
                url.searchParams.set('tab', next);
            }

            window.history.replaceState(window.history.state, '', url);
            // A way back to this page opens it on this tab.
            rememberPlace();
        },
        [tabs, fallback],
    );

    return [tab, change];
}
