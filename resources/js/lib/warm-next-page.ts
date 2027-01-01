import { http, router } from '@inertiajs/react';
import { fetchedAhead } from '@/lib/reload-once';
import { pageAt } from '@/lib/skeleton/memory';

/**
 * Where the links are that lead from page to page: the sidebar (the
 * tablet's slide-out menu among it), the phone's menu and the top bar.
 */
const NAVIGATION = '[data-slot="sidebar"], [data-sheet="menu"], header';

/** The page an answer of Banij's is for, read without taking it apart. */
export function componentOf(answer: {
    data?: unknown;
    headers?: Record<string, string>;
}): string | null {
    const { data, headers = {} } = answer;
    const isPage =
        headers['x-inertia'] === 'true' || headers['X-Inertia'] === 'true';

    if (!isPage || typeof data !== 'string') {
        return null;
    }

    // As JSON writes it: `orders\/index` is `orders/index`.
    const written = /"component":("(?:[^"\\]|\\.)+")/.exec(data)?.[1];

    try {
        return written ? (JSON.parse(written) as string) : null;
    } catch {
        return null;
    }
}

/** The page a request is about to open, where its address says so. */
export function pageAskedFor({
    method,
    url,
    headers = {},
}: {
    method: string;
    url: string;
    headers?: Record<string, unknown>;
}): string | null {
    const { origin, pathname } = new URL(url, window.location.origin);

    // Part of the page that is open, or something that is no page at all.
    if (
        method.toLowerCase() !== 'get' ||
        !headers['X-Inertia'] ||
        headers['X-Inertia-Partial-Component'] ||
        origin !== window.location.origin ||
        pathname === window.location.pathname
    ) {
        return null;
    }

    return pageAt(pathname);
}

/** A link of Banij's own, to another of its pages, opened in place. */
function pageLinkOf(target: EventTarget | null): string | null {
    const link =
        target instanceof Element
            ? target.closest<HTMLAnchorElement>('a[href]')
            : null;

    if (
        !link?.closest(NAVIGATION) ||
        link.target !== '' ||
        link.hasAttribute('download') ||
        link.origin !== window.location.origin ||
        link.pathname === window.location.pathname
    ) {
        return null;
    }

    return link.pathname + link.search;
}

/**
 * Fetches the code of the page a form leads to while it is being filled in, so
 * sending it opens the page at once: its address is only known afterwards.
 */
export function warmPage(component: string): void {
    fetchedAhead.begins(component);
    void Promise.resolve(router.resolveComponent(component))
        .catch(() => undefined)
        .then(() => fetchedAhead.ends(component));
}

/**
 * The next page is made ready before it is asked for (2026-12-25).
 *
 * A pointer resting on a link already has Inertia fetch the page's data
 * (`prefetch` on the sidebar's links); its code, a dozen small files, then
 * waited for the click: on a slow connection a second or more after the data
 * was in. It is now fetched the moment any page's answer arrives (Inertia's
 * own "prefetched" event only comes with the click), which for a page opened
 * by a click is what Inertia does next anyway.
 *
 * Where the address says which page it opens ({@see pageAt}), the code is asked
 * for together with the data, a whole trip to the server sooner (2026-12-28).
 *
 * A finger has no hover, so on a phone nothing was fetched before the tap had
 * ended. A touch on a link now starts it, the moment the finger lands.
 */
export function startWarmingNextPages(): () => void {
    // The server draws pages from this same code, and has no links to touch.
    if (typeof window === 'undefined') {
        return () => {};
    }

    // The click fetches it again, and says so if it fails.
    const fetchCode = async (component: string) => {
        try {
            await router.resolveComponent(component);
        } catch {
            // Nothing to show for it yet.
        }
    };

    const stopAsking = http.onRequest((request) => {
        const component = pageAskedFor(request);

        if (component) {
            fetchedAhead.begins(component);
            void fetchCode(component).then(() => fetchedAhead.ends(component));
        }

        return request;
    });

    const stopListening = http.onResponse((answer) => {
        const component = componentOf(answer);

        if (component) {
            // It is there: from now on its code is needed.
            fetchedAhead.ends(component);
            void fetchCode(component);
        }

        return answer;
    });

    const onPointerDown = (event: PointerEvent) => {
        if (event.pointerType === 'mouse' || event.button !== 0) {
            return;
        }

        const address = pageLinkOf(event.target);

        if (address) {
            router.prefetch(address);
        }
    };

    document.addEventListener('pointerdown', onPointerDown, {
        capture: true,
        passive: true,
    });

    return () => {
        stopAsking();
        stopListening();
        document.removeEventListener('pointerdown', onPointerDown, {
            capture: true,
        });
    };
}
