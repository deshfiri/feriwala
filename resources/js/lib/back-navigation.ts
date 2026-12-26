import { router } from '@inertiajs/react';

/**
 * Back returns to a list as it was left (Project Owner, 2026-12-18): the same
 * page of it, its filters, its search, its tab, scrolled to the same row — by
 * a screen's own Back link exactly as by the browser's.
 *
 * The browser's Back already did: Inertia keeps every step's page and scroll
 * in its history entry. So when the step before this one *is* the page a Back
 * link names, the link takes that step (`history.back()`), and the two end the
 * same. When it is not — the order was opened from a search, a message, a
 * fresh tab, or after another step — the link opens the page at the address
 * it was last seen at in this tab, and scrolls to where it was left.
 *
 * Where each page was left is kept per path in sessionStorage: this tab only,
 * and gone with it.
 */

type Spot = { top: number; left: number };

export type Place = {
    /** Path and query, as the page was last seen. */
    url: string;
    top: number;
    left: number;
    /** Each `[scroll-region]` box, in page order, as Inertia counts them. */
    regions: Spot[];
    /** When it was last seen, so the oldest are the ones let go. */
    seen: number;
};

const PLACES = 'back-navigation:places';
const MOST_PLACES = 50;

/** How long a page that is still filling in is waited for to reach its place. */
const RESTORE_FRAMES = 60;

/** The Navigation API, where the browser has it (lib.dom does not name it yet). */
type StepList = {
    currentEntry: { index: number } | null;
    entries: () => { url: string | null }[];
};

const inBrowser = () => typeof window !== 'undefined';

function readPlaces(): Record<string, Place> {
    try {
        const parsed: unknown = JSON.parse(
            window.sessionStorage.getItem(PLACES) ?? '{}',
        );

        return parsed !== null && typeof parsed === 'object'
            ? (parsed as Record<string, Place>)
            : {};
    } catch {
        return {};
    }
}

function scrollRegions(): Spot[] {
    return Array.from(document.querySelectorAll('[scroll-region]'), (box) => ({
        top: box.scrollTop,
        left: box.scrollLeft,
    }));
}

/** Notes where the page on screen is now: its address and its scroll. */
export function rememberPlace(): void {
    if (!inBrowser()) {
        return;
    }

    const places = readPlaces();

    places[window.location.pathname] = {
        url: window.location.pathname + window.location.search,
        top: window.scrollY,
        left: window.scrollX,
        regions: scrollRegions(),
        seen: Date.now(),
    };

    const newest = Object.entries(places)
        .sort(([, a], [, b]) => (b.seen ?? 0) - (a.seen ?? 0))
        .slice(0, MOST_PLACES);

    try {
        window.sessionStorage.setItem(
            PLACES,
            JSON.stringify(Object.fromEntries(newest)),
        );
    } catch {
        // Storage full or refused: Back is then a plain link, as it was.
    }
}

/** Where the page at `pathname` was left in this tab, if it was seen here. */
export function placeOf(pathname: string): Place | null {
    if (!inBrowser()) {
        return null;
    }

    const place = readPlaces()[pathname];

    if (!place || typeof place.url !== 'string') {
        return null;
    }

    return {
        url: place.url,
        top: Number(place.top) || 0,
        left: Number(place.left) || 0,
        regions: Array.isArray(place.regions) ? place.regions : [],
        seen: Number(place.seen) || 0,
    };
}

/*
 * How the step on screen was reached, for a browser without the Navigation
 * API: known only after a visit from another page, not after a Back or
 * Forward, which could have come from anywhere.
 */
let arrival: { pathname: string; from: string | null } | null = null;
let leaving: string | null = null;
let traversing = false;

/** The address of the history step before this one, when it is known. */
export function previousStep(): string | null {
    if (!inBrowser()) {
        return null;
    }

    const steps = (window as Window & { navigation?: StepList }).navigation;
    const current = steps?.currentEntry;

    if (steps && current && typeof steps.entries === 'function') {
        return current.index > 0
            ? (steps.entries()[current.index - 1]?.url ?? null)
            : null;
    }

    return arrival?.pathname === window.location.pathname ? arrival.from : null;
}

/**
 * Whether `url` is the page `target` names: the same path, holding every part
 * of the query the link itself gives (a link to a tab only matches that tab).
 */
function isPageOf(url: string, target: URL): boolean {
    let candidate: URL;

    try {
        candidate = new URL(url, window.location.href);
    } catch {
        return false;
    }

    return (
        candidate.origin === target.origin &&
        candidate.pathname === target.pathname &&
        Array.from(target.searchParams).every(([key, value]) =>
            candidate.searchParams.getAll(key).includes(value),
        )
    );
}

let returning: { pathname: string; place: Place } | null = null;
let restoring = 0;

/** Stops a scroll back that is still waiting for its page to fill in. */
function stopRestoring(): void {
    restoring++;
}

function scrollBackTo(place: Place): void {
    const attempt = ++restoring;
    let frames = 0;

    const step = () => {
        if (attempt !== restoring) {
            return;
        }

        window.scrollTo(place.left, place.top);

        document.querySelectorAll('[scroll-region]').forEach((box, index) => {
            const spot = place.regions[index];

            if (spot) {
                box.scrollTop = spot.top;
                box.scrollLeft = spot.left;
            }
        });

        // A page still filling in is not yet tall enough to scroll that far.
        if (
            Math.abs(window.scrollY - place.top) > 1 &&
            ++frames < RESTORE_FRAMES
        ) {
            window.requestAnimationFrame(step);
        }
    };

    window.requestAnimationFrame(step);
}

/**
 * Every list a Partner's order opens from: All Orders, its Storefront and
 * Wholesale tabs, Storefront Orders, a website's orders and a customer's page.
 */
export const PARTNER_ORDER_LISTS =
    /^\/(orders(\/(storefront|wholesale))?|store-orders|websites\/[^/]+\/orders|customers\/[^/]+)$/;

/**
 * The page this one was opened from, as a path and query, when the step before
 * it is one of `pages` on this site; null otherwise. A screen reached from more
 * than one list goes back to the one it came from, as it was left, rather than
 * to the single list its own link names.
 */
export function openedFrom(pages: RegExp): string | null {
    if (!inBrowser()) {
        return null;
    }

    const previous = previousStep();

    if (previous === null) {
        return null;
    }

    try {
        const url = new URL(previous, window.location.href);

        return url.origin === window.location.origin && pages.test(url.pathname)
            ? url.pathname + url.search
            : null;
    } catch {
        return null;
    }
}

/**
 * A press of a Back link to `href`: back a step when that step is the page
 * named, else that page where it was left. False when neither applies, and
 * the link then goes where it says, as a plain link.
 */
export function followBack(href: string): boolean {
    if (!inBrowser()) {
        return false;
    }

    let target: URL;

    try {
        target = new URL(href, window.location.href);
    } catch {
        return false;
    }

    if (
        target.origin !== window.location.origin ||
        target.pathname === window.location.pathname
    ) {
        return false;
    }

    const previous = previousStep();

    if (previous !== null && isPageOf(previous, target)) {
        window.history.back();

        return true;
    }

    const place = placeOf(target.pathname);

    if (place === null || !isPageOf(place.url, target)) {
        return false;
    }

    returning = { pathname: target.pathname, place };
    router.visit(place.url);

    return true;
}

/*
 * A page brought back from history shows what it held when it was left. After
 * something was changed since (an order confirmed, a payout approved, a ticket
 * answered), it is read again where it stands, so the list does not show the
 * old status; and no page fetched in advance before the change is shown.
 */
let tick = 0;
let changedAt = 0;
const shownAt = new Map<string, number>();
const changing = new Set<string>();

let scrollTimer: ReturnType<typeof setTimeout> | undefined;

function onScroll(): void {
    if (scrollTimer !== undefined) {
        return;
    }

    scrollTimer = setTimeout(() => {
        scrollTimer = undefined;
        rememberPlace();
    }, 150);
}

function onPopstate(): void {
    traversing = true;
    leaving = null;
}

function afterPaint(): void {
    // Inertia restores a page's scroll in the next frame; this reads it after.
    window.requestAnimationFrame(rememberPlace);
}

/**
 * A page shown to nobody signed in is reached on signing out: what the last
 * person filtered and searched for is not handed to the next one on this tab.
 */
function forgetOnSignOut(props: unknown): void {
    const shared = props as
        | { auth?: { user?: unknown }; supplierAccount?: unknown }
        | undefined;

    if (shared?.auth && !shared.auth.user && !shared.supplierAccount) {
        try {
            window.sessionStorage.removeItem(PLACES);
        } catch {
            // Nothing kept, then.
        }
    }
}

function arrived(event: { detail: { page?: { props?: unknown } } }): void {
    const pathname = window.location.pathname;
    const traversed = traversing;
    const back = returning;

    forgetOnSignOut(event.detail.page?.props);

    arrival = traversed ? null : { pathname, from: leaving };
    traversing = false;
    leaving = null;
    returning = null;
    stopRestoring();

    if (back && !traversed && back.pathname === pathname) {
        scrollBackTo(back.place);
    }

    if (traversed && changedAt > (shownAt.get(pathname) ?? 0)) {
        shownAt.set(pathname, ++tick);
        // After Inertia has put the scroll back, and only if still here.
        window.requestAnimationFrame(() => {
            if (window.location.pathname === pathname) {
                router.reload();
            }
        });
    } else if (!traversed) {
        shownAt.set(pathname, ++tick);
    }

    afterPaint();
}

let started = false;

/**
 * Starts keeping places. Called once, by the app; the returned function stops
 * it again (for tests).
 */
export function startBackNavigation(): () => void {
    if (!inBrowser() || started) {
        return () => {};
    }

    started = true;

    const offs = [
        router.on('before', (event) => {
            const { visit } = event.detail;

            rememberPlace();

            if (visit.prefetch) {
                return;
            }

            if (visit.method !== 'get') {
                changing.add(visit.id);
            }

            if (!visit.async) {
                traversing = false;
                leaving = window.location.href;
            }
        }),
        router.on('navigate', arrived),
        router.on('success', (event) => {
            const id = event.detail.visitId;

            if (id !== undefined && changing.delete(id)) {
                changedAt = ++tick;
                // A page fetched before the change (a sidebar link a pointer
                // rested on, kept for a while) would show it as it was: a
                // ticket list without the reply just sent (owner, 2026-12-26).
                // Every one is fetched afresh on its next visit.
                router.flushAll();
            }

            shownAt.set(window.location.pathname, ++tick);
            afterPaint();
        }),
        router.on('clientVisit', afterPaint),
    ];

    const stoppers = ['wheel', 'touchstart', 'keydown', 'pointerdown'];
    const quiet = { capture: true, passive: true } as const;

    window.addEventListener('popstate', onPopstate);
    window.addEventListener('scroll', onScroll, quiet);
    window.addEventListener('pagehide', rememberPlace);
    stoppers.forEach((name) =>
        window.addEventListener(name, stopRestoring, quiet),
    );

    return () => {
        offs.forEach((off) => off());
        window.removeEventListener('popstate', onPopstate);
        window.removeEventListener('scroll', onScroll, quiet);
        window.removeEventListener('pagehide', rememberPlace);
        stoppers.forEach((name) =>
            window.removeEventListener(name, stopRestoring, quiet),
        );
        clearTimeout(scrollTimer);
        scrollTimer = undefined;
        started = false;
        arrival = null;
        leaving = null;
        traversing = false;
        returning = null;
        changedAt = 0;
        shownAt.clear();
        changing.clear();
        stopRestoring();
    };
}
