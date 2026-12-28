const KEY = 'banij:reloaded-at';
const WITHIN_MS = 30_000;

/**
 * The code of a page from a build that has since been replaced (each deploy
 * builds afresh): the page is loaded again, once, and then shows. Never twice
 * in a row, so a page that cannot load is not reloaded forever.
 *
 * @returns whether it reloads
 */
export function reloadOnce(): boolean {
    try {
        const last = Number(window.sessionStorage.getItem(KEY) ?? 0);

        if (Date.now() - last < WITHIN_MS) {
            return false;
        }

        window.sessionStorage.setItem(KEY, String(Date.now()));
    } catch {
        // No storage: reload all the same; a page that loads clears nothing.
    }

    window.location.reload();

    return true;
}

/**
 * Pages whose code is being fetched before their answer is in. One may never be
 * opened -- a pointer only passed its link -- and after a deploy its answer says
 * itself that the page is to be loaded afresh. So a file that is missing then
 * reloads nothing: whatever is being typed on the page stays.
 */
const ahead = new Set<string>();

export const fetchedAhead = {
    begins: (component: string) => void ahead.add(component),
    ends: (component: string) => void ahead.delete(component),
};

/**
 * A page's code that is gone because Banij was deployed since this tab opened:
 * the page is loaded again, once, rather than left white (2026-12-26). The page
 * server runs the same start-up code and has no window: nothing to do there.
 */
export function startReloadingOnMissingCode(): void {
    if (typeof window === 'undefined') {
        return;
    }

    window.addEventListener('vite:preloadError', (event) => {
        if (ahead.size === 0 && reloadOnce()) {
            event.preventDefault();
        }
    });
}

/** Whether an error is a page's code that could not be fetched. */
export function isStaleCode(error: unknown): boolean {
    const message = error instanceof Error ? error.message : String(error);

    return /dynamically imported module|Importing a module script failed|error loading dynamically imported module|Unable to preload CSS|ChunkLoadError/i.test(
        message,
    );
}
