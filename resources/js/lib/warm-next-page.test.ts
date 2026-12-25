// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { answered, prefetch, resolveComponent } = vi.hoisted(() => ({
    answered: [] as ((answer: unknown) => unknown)[],
    prefetch: vi.fn(),
    resolveComponent: vi.fn().mockResolvedValue({}),
}));

vi.mock('@inertiajs/react', () => ({
    http: {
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

const { componentOf, startWarmingNextPages } =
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
