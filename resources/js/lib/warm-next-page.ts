import { router } from '@inertiajs/react';

/**
 * Where the links are that lead from page to page: the sidebar (the phone's
 * slide-out menu among it) and the top bar.
 */
const NAVIGATION = '[data-slot="sidebar"], header';

/** The page a prefetched answer is for, read without taking it apart. */
export function componentOf(answer: unknown): string | null {
    const data = (answer as { response?: { data?: unknown } } | null)?.response
        ?.data;

    if (typeof data === 'string') {
        return /"component":"([^"]+)"/.exec(data)?.[1] ?? null;
    }

    if (typeof data === 'object' && data !== null && 'component' in data) {
        const { component } = data;

        return typeof component === 'string' ? component : null;
    }

    return null;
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
 * was in. It is now fetched as soon as the data says which page it is.
 *
 * A finger has no hover, so on a phone nothing was fetched before the tap had
 * ended. A touch on a link now starts it, the moment the finger lands.
 */
export function startWarmingNextPages(): () => void {
    const stopListening = router.on('prefetched', (event) => {
        const component = componentOf(event.detail.response);

        if (component) {
            void Promise.resolve(router.resolveComponent(component)).catch(
                () => {
                    // The click fetches it again, and says so if it fails.
                },
            );
        }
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
