// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    isMissingFile,
    openAgain,
    watchPageLoads,
    type FailedLoad,
} from '@/lib/page-loads';

const { visit, reload } = vi.hoisted(() => ({
    visit: vi.fn(),
    reload: vi.fn(),
}));

/** Inertia's events are events of the document; only its requests are left out. */
vi.mock('@inertiajs/react', () => ({
    router: {
        visit,
        reload,
        on: (name: string, listener: (event: Event) => void) => {
            document.addEventListener(`inertia:${name}`, listener);

            return () =>
                document.removeEventListener(`inertia:${name}`, listener);
        },
    },
}));

const SUPPORT = 'http://localhost:3000/support';
const fire = (name: string, detail: object = {}) => {
    const event = new CustomEvent(`inertia:${name}`, {
        cancelable: true,
        detail,
    });

    document.dispatchEvent(event);

    return event;
};
const visitTo = (url: string, more: object = {}) => ({
    visit: {
        id: url,
        url: new URL(url),
        method: 'get',
        async: false,
        prefetch: false,
        ...more,
    },
});
const unreachable = (url: string) =>
    Object.assign(new Error(`Network error (${url})`), { url });
const missing = () =>
    new TypeError('Failed to fetch dynamically imported module: /support.js');
const reject = (reason: unknown) => {
    const event = Object.assign(
        new Event('unhandledrejection', { cancelable: true }),
        { reason },
    );

    window.dispatchEvent(event);

    return event;
};

describe('a page that was asked for and does not arrive', () => {
    let failures: FailedLoad[];
    let loads: ReturnType<typeof watchPageLoads>;

    beforeEach(() => {
        failures = [];
        loads = watchPageLoads((failure) => failures.push(failure));
    });

    afterEach(() => {
        loads.stop();
        vi.clearAllMocks();
    });

    it('is told, with the page it was', () => {
        fire('before', visitTo(SUPPORT));

        const event = fire('networkError', { error: unreachable(SUPPORT) });

        expect(event.defaultPrevented).toBe(true);
        expect(failures).toEqual([{ page: SUPPORT, fileMissing: false }]);
    });

    it('is told when only the file that draws it is missing', () => {
        fire('before', visitTo(SUPPORT));
        fire('networkError', { error: missing() });

        expect(failures).toEqual([{ page: SUPPORT, fileMissing: true }]);
    });

    it('is told when its link was passed over first, where Inertia says nothing', () => {
        fire('prefetching', visitTo(SUPPORT, { prefetch: true, async: true }));
        fire('finish', visitTo(SUPPORT, { prefetch: true, async: true }));
        fire('before', visitTo(SUPPORT));

        const heard = vi.fn();
        document.addEventListener('inertia:networkError', heard);
        const event = reject(missing());
        document.removeEventListener('inertia:networkError', heard);

        expect(event.defaultPrevented).toBe(true);
        expect(failures).toEqual([{ page: SUPPORT, fileMissing: true }]);
        // The skeleton ends on it too.
        expect(heard).toHaveBeenCalledOnce();
    });

    it('is told when it was still being fetched ahead as it was pressed', () => {
        fire('prefetching', visitTo(SUPPORT, { prefetch: true, async: true }));
        fire('before', visitTo(SUPPORT));
        fire('networkError', { error: unreachable(SUPPORT) });

        expect(failures).toEqual([{ page: SUPPORT, fileMissing: false }]);
    });

    it('lets go of a link only passed over, or it would never open again', () => {
        fire('prefetching', visitTo(SUPPORT, { prefetch: true, async: true }));

        const error = unreachable(SUPPORT);
        const event = fire('networkError', { error });

        // Inertia forgets a failed fetch only when the event is left alone.
        expect(event.defaultPrevented).toBe(false);
        expect(failures).toEqual([]);
        // And what it passes on is no news to anybody.
        expect(reject(error).defaultPrevented).toBe(true);
    });

    it('does not take a fetch ahead for the page being opened', () => {
        fire('before', visitTo('http://localhost:3000/orders'));
        fire('prefetching', visitTo(SUPPORT, { prefetch: true, async: true }));
        fire('networkError', { error: unreachable(SUPPORT) });

        expect(failures).toEqual([]);
        expect(loads.asked()).toBe('http://localhost:3000/orders');
    });

    it('names no page for a refresh in the background', () => {
        fire('before', visitTo(SUPPORT, { async: true }));
        fire('networkError', { error: unreachable(SUPPORT) });

        expect(failures).toEqual([{ page: null, fileMissing: false }]);
    });

    it('names no page for a form, which is never sent twice by itself', () => {
        fire('before', visitTo(SUPPORT, { method: 'post' }));

        expect(loads.asked()).toBeNull();
    });

    it('forgets a page once it is there, given up, or called off', async () => {
        fire('before', visitTo(SUPPORT));
        fire('navigate');
        expect(loads.asked()).toBeNull();

        fire('before', visitTo(SUPPORT));
        fire('finish', visitTo(SUPPORT));
        expect(loads.asked()).toBeNull();

        const stay = (event: Event) => event.preventDefault();
        document.addEventListener('inertia:before', stay);
        fire('before', visitTo(SUPPORT));
        document.removeEventListener('inertia:before', stay);
        await Promise.resolve();
        expect(loads.asked()).toBeNull();
    });

    it('leaves every other failure alone', () => {
        fire('before', visitTo(SUPPORT));

        expect(reject(new Error('A fault of ours')).defaultPrevented).toBe(
            false,
        );
        expect(reject(undefined).defaultPrevented).toBe(false);
        expect(failures).toEqual([]);
    });

    it('says that Banij runs, which ends the watch of the page itself', () => {
        expect(document.documentElement.dataset.ready).toBe('');
    });
});

describe('trying again', () => {
    afterEach(() => vi.clearAllMocks());

    it('opens the page that was asked for', () => {
        openAgain({ page: SUPPORT, fileMissing: false });

        expect(visit).toHaveBeenCalledWith(SUPPORT);
        expect(reload).not.toHaveBeenCalled();
    });

    it('refreshes this one when no other was asked for', () => {
        openAgain({ page: null, fileMissing: false });

        expect(reload).toHaveBeenCalledOnce();
    });
});

it.each([
    'Failed to fetch dynamically imported module: https://x/a.js',
    'error loading dynamically imported module: https://x/a.js',
    'Importing a module script failed.',
    'Unable to preload CSS for /build/a.css',
])('knows a missing file by the words of each browser: %s', (message) => {
    expect(isMissingFile(new TypeError(message))).toBe(true);
    expect(isMissingFile(message)).toBe(false);
});
