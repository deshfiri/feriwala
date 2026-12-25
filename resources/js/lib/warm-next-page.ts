import { http, router } from '@inertiajs/react';

/**
 * Where the links are that lead from page to page: the sidebar (the phone's
 * slide-out menu among it) and the top bar.
 */
const NAVIGATION = '[data-slot="sidebar"], header';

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
 * The next page is made ready before it is asked for (2026-12-25).
 *
 * A pointer resting on a link already has Inertia fetch the page's data
 * (`prefetch` on the sidebar's links); its code, a dozen small files, then
 * waited for the click: on a slow connection a second or more after the data
 * was in. It is now fetched the moment any page's answer arrives (Inertia's
 * own "prefetched" event only comes with the click), which for a page opened
 * by a click is what Inertia does next anyway.
 *
 * A finger has no hover, so on a phone nothing was fetched before the tap had
 * ended. A touch on a link now starts it, the moment the finger lands.
 */
export function startWarmingNextPages(): () => void {
    // The server draws pages from this same code, and has no links to touch.
    if (typeof window === 'undefined') {
        return () => {};
    }

    const stopListening = http.onResponse((answer) => {
        const component = componentOf(answer);

        if (component) {
            void Promise.resolve(router.resolveComponent(component)).catch(
                () => {
                    // The click fetches it again, and says so if it fails.
                },
            );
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
        stopListening();
        document.removeEventListener('pointerdown', onPointerDown, {
            capture: true,
        });
    };
}
