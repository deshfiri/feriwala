// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { answered, asked, prefetch, resolveComponent } = vi.hoisted(() => ({
    answered: [] as ((answer: unknown) => unknown)[],
    asked: [] as ((request: unknown) => unknown)[],
    prefetch: vi.fn(),
    resolveComponent: vi.fn().mockResolvedValue({}),
}));

vi.mock('@inertiajs/react', () => ({
    http: {
        onRequest: (handler: (request: unknown) => unknown) => {
            asked.push(handler);

            return () => asked.splice(asked.indexOf(handler), 1);
        },
        onResponse: (handler: (answer: unknown) => unknown) => {
            answered.push(handler);

            return () => answered.splice(answered.indexOf(handler), 1);
        },
    },
    router: {
        prefetch,
        resolveComponent,
    },
}));

vi.mock('@/lib/skeleton/memory', () => ({
    pageAt: (path: string) => (path === '/wallet' ? 'wallet/index' : null),
}));

const { componentOf, startWarmingNextPages, warmPage } =
    await import('@/lib/warm-next-page');

let stop: () => void;

beforeEach(() => {
    document.body.innerHTML = `
        <div data-slot="sidebar"><a id="menu" href="/wallet">Wallet</a>
            <a id="away" href="https://example.com/x">Away</a>
            <a id="tab" href="/orders" target="_blank">Orders</a></div>
        <main><a id="body" href="/customers">Customers</a></main>`;
    stop = startWarmingNextPages();
});

afterEach(() => {
    stop();
    prefetch.mockReset();
    resolveComponent.mockClear();
});

const touch = (id: string, pointerType = 'touch') =>
    document.getElementById(id)?.dispatchEvent(
        new (window.PointerEvent ?? MouseEvent)('pointerdown', {
            bubbles: true,
            button: 0,
            ...({ pointerType } as object),
        }),
    );

describe('the next page, made ready before it is asked for', () => {
    it('fetches the page a form leads to, and says nothing if it cannot', async () => {
        warmPage('auth/verify');
        expect(resolveComponent).toHaveBeenCalledWith('auth/verify');

        resolveComponent.mockRejectedValueOnce(new Error('gone'));
        warmPage('auth/verify');
        await Promise.resolve();
    });

    it('fetches the code of a page as soon as its answer arrives', () => {
        const answer = {
            status: 200,
            // Laravel writes the slash escaped.
            data: '{"component":"wallet\\/index","props":{}}',
            headers: { 'x-inertia': 'true' },
        };

        expect(answered[0]?.(answer)).toBe(answer);
        expect(resolveComponent).toHaveBeenCalledWith('wallet/index');
    });

    it('fetches the code of a page together with its data', () => {
        const ask = (url: string, more: Record<string, unknown> = {}) => {
            const request = {
                method: 'get',
                url,
                ...more,
                headers: {
                    'X-Inertia': true,
                    ...(more.headers as object | undefined),
                },
            };

            expect(asked[0]?.(request)).toBe(request);
        };

        ask('/wallet?period=today');
        expect(resolveComponent).toHaveBeenCalledExactlyOnceWith(
            'wallet/index',
        );

        // A page it does not know, one that is sent, a part of a page, and
        // what is no page: as before, once the answer says which it is.
        ask('/somewhere');
        ask('/wallet', { method: 'post' });
        ask('/wallet', {
            headers: { 'X-Inertia-Partial-Component': 'wallet/index' },
        });
        ask('/wallet', { headers: { 'X-Inertia': undefined } });
        ask('https://example.com/wallet');
        expect(resolveComponent).toHaveBeenCalledTimes(1);
    });

    it('says nothing when that code could not be fetched', async () => {
        resolveComponent.mockRejectedValueOnce(new Error('gone'));
        asked[0]?.({
            method: 'get',
            url: '/wallet',
            headers: { 'X-Inertia': true },
        });

        // A rejection nobody handles would fail this run by itself.
        await new Promise((resolve) => setTimeout(resolve));
        expect(resolveComponent).toHaveBeenCalledTimes(1);
    });

    it('reads only answers that are pages of Banij', () => {
        expect(
            componentOf({ data: '{"component":"orders/show"}', headers: {} }),
        ).toBeNull();
        expect(
            componentOf({ data: '<html>', headers: { 'x-inertia': 'true' } }),
        ).toBeNull();
        expect(componentOf({})).toBeNull();
    });

    it('starts on a finger landing on a menu link', () => {
        touch('menu');

        expect(prefetch).toHaveBeenCalledWith('/wallet');
    });

    it('leaves the mouse to the links’ own hover', () => {
        touch('menu', 'mouse');

        expect(prefetch).not.toHaveBeenCalled();
    });

    it('leaves alone links away from Banij, to a new tab, or outside the menus', () => {
        touch('away');
        touch('tab');
        touch('body');

        expect(prefetch).not.toHaveBeenCalled();
    });

    it('does nothing where pages are drawn on the server', () => {
        vi.stubGlobal('window', undefined);

        try {
            expect(() => startWarmingNextPages()()).not.toThrow();
        } finally {
            vi.unstubAllGlobals();
        }
    });
});
