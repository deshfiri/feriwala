// @vitest-environment jsdom

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { listeners, prefetch, resolveComponent } = vi.hoisted(() => ({
    listeners: new Map<string, (event: unknown) => void>(),
    prefetch: vi.fn(),
    resolveComponent: vi.fn().mockResolvedValue({}),
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (name: string, listener: (event: unknown) => void) => {
            listeners.set(name, listener);

            return () => listeners.delete(name);
        },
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
    it('fetches the code of a page whose data was prefetched', () => {
        listeners.get('prefetched')?.({
            detail: {
                response: {
                    response: {
                        data: '{"component":"wallet/index","props":{}}',
                    },
                },
            },
        });

        expect(resolveComponent).toHaveBeenCalledWith('wallet/index');
    });

    it('reads which page it is from an answer already read, too', () => {
        expect(
            componentOf({ response: { data: { component: 'orders/show' } } }),
        ).toBe('orders/show');
        expect(componentOf({ response: { data: '<html>' } })).toBeNull();
        expect(componentOf(null)).toBeNull();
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
});
