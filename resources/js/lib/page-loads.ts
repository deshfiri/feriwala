import { router } from '@inertiajs/react';

/**
 * A page's own file (its script or style) that did not arrive, in the words of
 * Chrome, Firefox, Safari and Vite.
 */
const MISSING_FILE =
    /dynamically imported module|importing a module script failed|unable to preload css/i;

export const isMissingFile = (error: unknown): boolean =>
    error instanceof Error && MISSING_FILE.test(error.message);

export type FailedLoad = {
    /** The page that was asked for; null when it was only a refresh of this one. */
    page: string | null;
    /** The server answered, but the file that draws the page did not arrive. */
    fileMissing: boolean;
};

const withoutHash = (url: URL) => url.href.replace(/#.*$/, '');

/**
 * Follows every page somebody asks for, so that one which does not arrive is
 * never just ignored: `onFailure` hears of it, and of which page it was.
 *
 * Inertia fetches a page as soon as the pointer is over its link, and that is
 * where pages went missing without a word:
 *
 *  - a fetch that failed stayed on Inertia's list, and the link waited for it
 *    until the whole page was refreshed. It is struck off only when nobody stops
 *    the `networkError` event, so this stops it for every other request, not for
 *    these;
 *  - the page is then shown outside any request, so nothing was said when its
 *    file could not be loaded. It is reported here as every other failure is.
 */
export function watchPageLoads(onFailure: (failure: FailedLoad) => void): {
    /** The page being opened now, if one is. */
    asked: () => string | null;
    stop: () => void;
} {
    let asked: { id: string; url: URL } | null = null;
    /** Pages being fetched ahead, by visit. */
    const ahead = new Map<string, string>();
    /** Failures already dealt with, which Inertia passes on to the console. */
    const dealtWith = new WeakSet<object>();

    const offs = [
        router.on('before', (event) => {
            const { visit } = event.detail;

            if (visit.prefetch || visit.async) {
                return;
            }

            const opening =
                visit.method === 'get'
                    ? { id: visit.id, url: visit.url }
                    : null;
            asked = opening;

            // Somebody chose to stay on a page with unsaved changes.
            queueMicrotask(() => {
                if (event.defaultPrevented && asked === opening) {
                    asked = null;
                }
            });
        }),
        router.on('prefetching', ({ detail: { visit } }) => {
            ahead.set(visit.id, withoutHash(visit.url));
        }),
        router.on('finish', ({ detail: { visit } }) => {
            ahead.delete(visit.id);

            if (asked?.id === visit.id) {
                asked = null;
            }
        }),
        router.on('navigate', () => {
            asked = null;
        }),
        router.on('networkError', (event) => {
            const error = event.detail.error as Error & { url?: string };
            const wasAhead =
                error.url !== undefined &&
                [...ahead.values()].includes(error.url);

            if (wasAhead) {
                dealtWith.add(error);

                // Only passed over, so there is nothing to tell anybody.
                if (asked === null || withoutHash(asked.url) !== error.url) {
                    return;
                }
            } else {
                event.preventDefault();
            }

            const page = asked?.url.href ?? null;
            asked = null;
            onFailure({ page, fileMissing: isMissingFile(error) });
        }),
    ];

    const onRejection = (event: PromiseRejectionEvent) => {
        const error: unknown = event.reason;

        if (typeof error === 'object' && error && dealtWith.has(error)) {
            event.preventDefault();
        } else if (asked !== null && isMissingFile(error)) {
            event.preventDefault();
            document.dispatchEvent(
                new CustomEvent('inertia:networkError', {
                    cancelable: true,
                    detail: { error },
                }),
            );
        }
    };

    window.addEventListener('unhandledrejection', onRejection);
    tellThePageIsRunning();

    return {
        asked: () => asked?.url.href ?? null,
        stop: () => {
            offs.forEach((off) => off());
            window.removeEventListener('unhandledrejection', onRejection);
        },
    };
}

/**
 * From here on a page that fails is explained by Banij; until now it was the
 * page's own small script that would have (partials/page-not-loaded.blade.php).
 *
 * When that script has just asked for the page again, this one is on its way out
 * and may still get here first. It then leaves the note that it was asked for:
 * without it the next page would ask again too, and so on without end.
 */
function tellThePageIsRunning(): void {
    const { dataset } = document.documentElement;

    dataset.ready = '';

    if ('askedAgain' in dataset) {
        return;
    }

    try {
        sessionStorage.removeItem('page-asked-for-again');
    } catch {
        // No storage, so nothing was remembered either.
    }
}

/**
 * Ask for a page that did not arrive once more. One whose file was missing is
 * loaded afresh: the file may be gone since an update, and some browsers do not
 * look for it a second time.
 */
export function openAgain({ page, fileMissing }: FailedLoad): void {
    if (page === null) {
        router.reload();
    } else if (fileMissing) {
        window.location.assign(page);
    } else {
        router.visit(page);
    }
}
