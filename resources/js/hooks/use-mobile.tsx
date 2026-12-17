import { useSyncExternalStore } from 'react';

/**
 * Below this width the navigation is a slide-out menu over the page; from it
 * up, the fixed rail beside the page (mobile redesign, 2026-12-15). It is
 * Tailwind's `lg` (64rem, 1024px), so a tablet in portrait gets the whole
 * width for its page and every shell class that sizes something to the rail
 * says `lg:`.
 *
 * Written in rem and with the range syntax, so it is the exact complement of
 * Tailwind's own `lg:` query (`width >= 64rem`): no fractional width at which
 * neither the menu nor the rail applies, and the same switch for someone who
 * has raised the browser's default text size.
 */
const MOBILE_QUERY = '(width < 64rem)';

// No window (the server) or no media queries (a test's document): a computer.
const mql =
    typeof window === 'undefined' || typeof window.matchMedia !== 'function'
        ? undefined
        : window.matchMedia(MOBILE_QUERY);

function mediaQueryListener(callback: (event: MediaQueryListEvent) => void) {
    if (!mql) {
        return () => {};
    }

    mql.addEventListener('change', callback);

    return () => {
        mql.removeEventListener('change', callback);
    };
}

function isSmallerThanBreakpoint(): boolean {
    return mql?.matches ?? false;
}

function getServerSnapshot(): boolean {
    return false;
}

export function useIsMobile(): boolean {
    return useSyncExternalStore(
        mediaQueryListener,
        isSmallerThanBreakpoint,
        getServerSnapshot,
    );
}
