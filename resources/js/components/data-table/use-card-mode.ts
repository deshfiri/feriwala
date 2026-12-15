import { useSyncExternalStore } from 'react';

/**
 * Below Tailwind's `md` (48rem, 768px) a table is a list of cards. Written in
 * rem with the range syntax so it is the exact complement of `md:` — no width
 * at which the script and the stylesheet disagree.
 */
const CARD_QUERY = '(width < 48rem)';

let list: MediaQueryList | null | undefined;

function media(): MediaQueryList | null {
    if (list === undefined) {
        list =
            typeof window !== 'undefined' &&
            typeof window.matchMedia === 'function'
                ? window.matchMedia(CARD_QUERY)
                : null;
    }

    return list;
}

function subscribe(callback: () => void): () => void {
    const query = media();

    if (!query) {
        return () => {};
    }

    query.addEventListener('change', callback);

    return () => query.removeEventListener('change', callback);
}

/**
 * With no `matchMedia` at all (a test's DOM, never a real browser) the answer
 * is the computer's, as `useIsMobile` gives it.
 */
function snapshot(): boolean | null {
    return media()?.matches ?? false;
}

function serverSnapshot(): boolean | null {
    return null;
}

/**
 * Whether the table is showing cards: `true` below `md`, `false` from it, and
 * `null` while that cannot be known — a page rendered on the server, and the
 * render that hydrates it in the browser.
 *
 * `null` means "draw both and let the stylesheet choose", so a server-rendered
 * page is right on any screen from its first paint. Once the width is known
 * only the one in view is drawn: every cell of a page rendered twice is twice
 * the work, and a cell carrying an `id` would otherwise exist twice in the
 * document.
 */
export function useCardMode(): boolean | null {
    return useSyncExternalStore(subscribe, snapshot, serverSnapshot);
}
