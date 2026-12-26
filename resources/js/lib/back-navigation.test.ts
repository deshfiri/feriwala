// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Handler = (event: { detail: Record<string, unknown> }) => void;

const { handlers, visit, reload, flushAll } = vi.hoisted(() => ({
    handlers: new Map<string, Set<Handler>>(),
    visit: vi.fn(),
    reload: vi.fn(),
    flushAll: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (name: string, handler: Handler) => {
            const set = handlers.get(name) ?? new Set<Handler>();
            set.add(handler);
            handlers.set(name, set);

            return () => set.delete(handler);
        },
        visit,
        reload,
        flushAll,
    },
}));

const {
    followBack,
    openedFrom,
    PARTNER_ORDER_LISTS,
    placeOf,
    previousStep,
    rememberPlace,
    startBackNavigation,
} = await import('./back-navigation');

/** What Inertia announces, as `router.on` hears it. */
function emit(name: string, detail: Record<string, unknown> = {}): void {
    handlers.get(name)?.forEach((handler) => handler({ detail }));
}

let frames: FrameRequestCallback[] = [];

/** Runs the frames asked for, and the ones they ask for in turn. */
function paint(): void {
    for (let guard = 0; frames.length > 0 && guard < 200; guard++) {
        const due = frames;
        frames = [];
        due.forEach((frame) => frame(0));
    }
}

function scrolledTo(top: number): void {
    Object.defineProperty(window, 'scrollY', {
        value: top,
        configurable: true,
        writable: true,
    });
}

/** A visit from the page on screen to `url`, as Inertia makes it. */
function open(url: string, method = 'get', id = url): void {
    emit('before', {
        visit: {
            id,
            method,
            prefetch: false,
            async: false,
            url: new URL(url, location.href),
        },
    });
    window.history.pushState({}, '', url);
    emit('navigate', { page: { url } });
}

/** The browser's Back (or Forward) landing on `url`. */
function traverseTo(url: string): void {
    window.history.replaceState({}, '', url);
    window.dispatchEvent(new PopStateEvent('popstate', { state: {} }));
    emit('navigate', { page: { url } });
}

describe('back navigation', () => {
    let stop: () => void;
    let back: ReturnType<typeof vi.spyOn>;
    let scrollTo: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        sessionStorage.clear();
        handlers.clear();
        visit.mockClear();
        reload.mockClear();
        flushAll.mockClear();
        frames = [];
        window.requestAnimationFrame = (frame) => frames.push(frame);
        scrollTo = vi.fn((_left: number, top: number) => scrolledTo(top));
        window.scrollTo = scrollTo as unknown as typeof window.scrollTo;
        back = vi.spyOn(window.history, 'back').mockImplementation(() => {});
        delete (window as { navigation?: unknown }).navigation;
        scrolledTo(0);
        window.history.replaceState({}, '', '/dashboard');
        stop = startBackNavigation();
    });

    afterEach(() => {
        stop();
        back.mockRestore();
    });

    it('steps back when the step before is the list the link names', () => {
        window.history.replaceState({}, '', '/admin/orders?status=paid&page=3');
        open('/admin/orders/01J0ORDER');

        expect(previousStep()).toBe(
            `${location.origin}/admin/orders?status=paid&page=3`,
        );
        expect(followBack('/admin/orders')).toBe(true);
        expect(back).toHaveBeenCalledTimes(1);
        expect(visit).not.toHaveBeenCalled();
    });

    it('names the list an order was opened from, so its Back returns there', () => {
        window.history.replaceState({}, '', '/orders?search=rumi&page=2');
        open('/orders/storefront/01J0ORDER');

        const from = openedFrom(PARTNER_ORDER_LISTS);

        expect(from).toBe('/orders?search=rumi&page=2');
        // The Back link then names that page, so it is a step back.
        expect(followBack(from!)).toBe(true);
        expect(back).toHaveBeenCalledTimes(1);

        // From anywhere else, the order's own list is the way back.
        window.history.replaceState({}, '', '/dashboard');
        open('/orders/storefront/01J0OTHER');

        expect(openedFrom(PARTNER_ORDER_LISTS)).toBeNull();
    });

    it('reads the step before from the browser where it keeps a list of them', () => {
        (window as { navigation?: unknown }).navigation = {
            currentEntry: { index: 1 },
            entries: () => [
                { url: `${location.origin}/admin/orders?page=2` },
                { url: `${location.origin}/admin/orders/01J0ORDER` },
            ],
        };
        window.history.replaceState({}, '', '/admin/orders/01J0ORDER');

        expect(followBack('/admin/orders')).toBe(true);
        expect(back).toHaveBeenCalledTimes(1);
    });

    it('opens the list where it was left when the step before is another page', () => {
        window.history.replaceState({}, '', '/admin/orders?status=paid&page=3');
        scrolledTo(840);
        rememberPlace();

        // Elsewhere since: the order is opened from the dashboard.
        open('/dashboard');
        open('/admin/orders/01J0ORDER');
        scrolledTo(120);

        expect(followBack('/admin/orders')).toBe(true);
        expect(back).not.toHaveBeenCalled();
        expect(visit).toHaveBeenCalledWith('/admin/orders?status=paid&page=3');

        // The list arrives, at the top as every visit does, then is scrolled.
        scrolledTo(0);
        open('/admin/orders?status=paid&page=3');
        paint();

        expect(scrollTo).toHaveBeenLastCalledWith(0, 840);
        expect(window.scrollY).toBe(840);
    });

    it('waits for a page still filling in, and stops when the reader scrolls', () => {
        window.history.replaceState({}, '', '/admin/orders?page=4');
        scrolledTo(900);
        rememberPlace();
        open('/dashboard');
        open('/admin/orders/01J0ORDER');
        expect(followBack('/admin/orders')).toBe(true);
        paint();

        // Too short to scroll that far yet.
        window.scrollTo = vi.fn() as unknown as typeof window.scrollTo;
        scrolledTo(0);
        open('/admin/orders?page=4');
        frames.splice(0).forEach((frame) => frame(0));
        frames.splice(0).forEach((frame) => frame(0));
        expect(window.scrollTo).toHaveBeenCalledTimes(2);

        window.dispatchEvent(new Event('wheel'));
        paint();
        expect(window.scrollTo).toHaveBeenCalledTimes(2);
    });

    it('is a plain link when the list was never seen in this tab', () => {
        window.history.replaceState({}, '', '/admin/orders/01J0ORDER');

        expect(followBack('/admin/orders')).toBe(false);
        expect(back).not.toHaveBeenCalled();
        expect(visit).not.toHaveBeenCalled();
    });

    it('only takes a page that holds the query the link itself gives', () => {
        window.history.replaceState({}, '', '/wholesale?tab=catalog&page=2');
        rememberPlace();
        open('/wholesale/orders/01J0ORDER');

        expect(followBack('/wholesale?tab=orders')).toBe(false);
        expect(back).not.toHaveBeenCalled();
        expect(visit).not.toHaveBeenCalled();

        expect(followBack('/wholesale?tab=catalog')).toBe(true);
        expect(back).toHaveBeenCalledTimes(1);
    });

    it('knows nothing of the step before after a Back or Forward', () => {
        window.history.replaceState({}, '', '/admin/orders');
        open('/admin/orders/01J0ORDER');
        traverseTo('/admin/orders/01J0OTHER');

        expect(previousStep()).toBeNull();
    });

    it('leaves a link to the page on screen alone', () => {
        window.history.replaceState({}, '', '/admin/orders?page=2');
        rememberPlace();

        expect(followBack('/admin/orders')).toBe(false);
    });

    it('notes the address and scroll of the page being left', () => {
        window.history.replaceState({}, '', '/admin/payments?status=failed');
        scrolledTo(410);
        open('/admin/payments/01J0PAY');

        expect(placeOf('/admin/payments')).toMatchObject({
            url: '/admin/payments?status=failed',
            top: 410,
        });
    });

    it('reads a list again on the way back after something was changed', () => {
        window.history.replaceState({}, '', '/admin/orders?page=2');
        emit('navigate', { page: {} });
        open('/admin/orders/01J0ORDER');

        // The order is confirmed: a form posted, and the order page came back.
        emit('before', {
            visit: {
                id: 'confirm',
                method: 'post',
                prefetch: false,
                async: false,
            },
        });
        emit('success', { visitId: 'confirm' });

        traverseTo('/admin/orders?page=2');
        paint();

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('lets go of every page fetched in advance once something was changed (owner, 2026-12-26)', () => {
        // A ticket answered: the list a sidebar link fetched before must not be shown.
        open('/admin/support/01J0TICKET');
        emit('before', {
            visit: {
                id: 'reply',
                method: 'post',
                prefetch: false,
                async: false,
            },
        });
        emit('success', { visitId: 'reply' });

        expect(flushAll).toHaveBeenCalledTimes(1);
    });

    it('does not read a list again when nothing was changed', () => {
        window.history.replaceState({}, '', '/admin/orders?page=2');
        emit('navigate', { page: {} });
        open('/admin/orders/01J0ORDER');
        emit('success', { visitId: '/admin/orders/01J0ORDER' });
        traverseTo('/admin/orders?page=2');
        paint();

        expect(reload).not.toHaveBeenCalled();
        // Only looking at a page keeps what was fetched in advance.
        expect(flushAll).not.toHaveBeenCalled();
    });

    it('forgets every place on signing out, for the next person on this tab', () => {
        window.history.replaceState({}, '', '/admin/orders?search=rahim');
        rememberPlace();

        // Another signed-in page keeps them.
        window.history.pushState({}, '', '/admin/payments');
        emit('navigate', {
            page: { props: { auth: { user: { name: 'A' } } } },
        });
        expect(placeOf('/admin/orders')).not.toBeNull();

        window.history.pushState({}, '', '/login');
        emit('navigate', { page: { props: { auth: { user: null } } } });
        expect(placeOf('/admin/orders')).toBeNull();
    });
});
