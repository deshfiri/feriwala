// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Visit = {
    id: string;
    url: URL;
    method: string;
    prefetch: boolean;
    async: boolean;
    only: string[];
};

const inertia = vi.hoisted(() => ({
    page: {
        component: 'orders/index',
        url: '/orders',
        props: { translations: {} },
    },
    listeners: new Map<string, Set<(event: unknown) => void>>(),
    turned: new Set<() => void>(),
}));

vi.mock('@inertiajs/react', async () => {
    const { useSyncExternalStore } = await import('react');

    return {
        usePage: () =>
            useSyncExternalStore(
                (turn) => {
                    inertia.turned.add(turn);
                    return () => inertia.turned.delete(turn);
                },
                () => inertia.page,
            ),
        router: {
            on: (name: string, listener: (event: unknown) => void) => {
                const all = inertia.listeners.get(name) ?? new Set();
                all.add(listener);
                inertia.listeners.set(name, all);

                return () => all.delete(listener);
            },
        },
    };
});

const { default: NavigationSkeleton } = await import('./navigation-skeleton');
const { forgetAll, remember } = await import('@/lib/skeleton/memory');

const say = (name: string, detail: unknown, prevented = false) =>
    act(() => {
        const event = { detail, defaultPrevented: prevented };
        inertia.listeners.get(name)?.forEach((listener) => listener(event));
    });

const visit = (path: string, more: Partial<Visit> = {}): Visit => ({
    id: `visit-${path}`,
    url: new URL(path, window.location.origin),
    method: 'get',
    prefetch: false,
    async: false,
    only: [],
    ...more,
});

const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
const skeleton = () => document.querySelector('[data-skeleton]');

const App = () => (
    <NavigationSkeleton>
        <label>
            Note
            <input defaultValue="" />
        </label>
    </NavigationSkeleton>
);

describe('the skeleton of the screen being opened', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        forgetAll();
        inertia.page = {
            ...inertia.page,
            component: 'orders/index',
            url: '/orders',
        };
        window.history.replaceState(null, '', '/orders');
        remember('/customers', {
            heads: ['section class="customers"'],
            pieces: [[0, '2 3']],
        });
    });

    afterEach(() => vi.useRealTimers());

    it('stands in only once the wait is long enough to notice', async () => {
        render(<App />);
        say('before', { visit: visit('/customers') });

        await wait(90);
        expect(skeleton()).toBeNull();
        await wait(20);
        expect(skeleton()?.querySelector('.customers')).not.toBeNull();
        expect(screen.getByRole('status')).toHaveTextContent(
            'common.table.loading',
        );
    });

    it('gives way in the render that brings the new page', async () => {
        render(<App />);
        say('before', { visit: visit('/customers') });
        await wait(200);
        expect(skeleton()).not.toBeNull();

        inertia.page = {
            ...inertia.page,
            component: 'customers/index',
            url: '/customers',
        };
        act(() => inertia.turned.forEach((turn) => turn()));

        // The page is there at once, whole and in reach; its skeleton only
        // dissolves off it, and says nothing any more.
        expect(screen.getByLabelText('Note').closest('[inert]')).toBeNull();
        expect(document.querySelector('.skeleton-behind')).toBeNull();
        expect(screen.queryByRole('status')).toBeNull();
        expect(skeleton()?.closest('.skeleton-gone')).not.toBeNull();
        await wait(200);
        expect(skeleton()).toBeNull();
    });

    it('takes the skeleton away at once for somebody who asked for less motion', async () => {
        vi.stubGlobal('matchMedia', () => ({ matches: true }));
        render(<App />);
        say('before', { visit: visit('/customers') });
        await wait(200);

        inertia.page = {
            ...inertia.page,
            component: 'customers/index',
            url: '/customers',
        };
        act(() => inertia.turned.forEach((turn) => turn()));
        expect(skeleton()).toBeNull();
        vi.unstubAllGlobals();
    });

    it('keeps what was typed in the page being left, should the move be called off', async () => {
        render(<App />);
        const note = screen.getByLabelText('Note');
        fireEvent.change(note, { target: { value: 'Call before noon' } });

        const leaving = visit('/customers');
        say('before', { visit: leaving });
        await wait(200);
        expect(skeleton()).not.toBeNull();
        // Hidden and out of reach meanwhile, but still the same field.
        expect(note.closest('[inert]')).not.toBeNull();

        say('finish', { visit: leaving });
        expect(skeleton()).toBeNull();
        expect(screen.getByLabelText('Note')).toBe(note);
        expect(note).toHaveValue('Call before noon');
        expect(note.closest('[inert]')).toBeNull();
    });

    it('also stands in for a page already being fetched since the pointer came near', async () => {
        render(<App />);
        // Such a page is never reported started, and its fetch reports itself
        // finished before anything of it is shown.
        say('before', { visit: visit('/customers', { id: 'press' }) });
        await wait(200);
        say('finish', {
            visit: visit('/customers', { id: 'hover', prefetch: true }),
        });
        expect(skeleton()).not.toBeNull();

        say('success', { visitId: 'press' });
        expect(skeleton()).toBeNull();
    });

    it.each([
        [
            'a filter or another page of the same list',
            { url: '/orders?page=2' },
        ],
        ['a form', { url: '/customers', method: 'post' }],
        ['a fetch in the background', { url: '/customers', async: true }],
        ['a fetch on hover', { url: '/customers', prefetch: true }],
        ['part of a page', { url: '/customers', only: ['rows'] }],
        ['another website', { url: 'https://elsewhere.test/customers' }],
    ])('never stands in for %s', async (_, { url, ...more }) => {
        render(<App />);
        say('before', { visit: visit(url, more) });
        await wait(1000);
        expect(skeleton()).toBeNull();
    });

    it('draws nothing for a screen it knows nothing of', async () => {
        render(<App />);
        say('before', { visit: visit('/somewhere-new') });
        await wait(1000);
        expect(skeleton()).toBeNull();
        expect(screen.getByLabelText('Note').closest('[inert]')).toBeNull();
    });

    it('stays away when leaving was refused, and when the next press went elsewhere', async () => {
        render(<App />);
        say('before', { visit: visit('/customers') }, true);
        await wait(1000);
        expect(skeleton()).toBeNull();

        say('before', { visit: visit('/customers', { id: 'first' }) });
        say('before', { visit: visit('/somewhere-new', { id: 'second' }) });
        await wait(1000);
        expect(skeleton()).toBeNull();
    });

    it('leaves a menu both pages share as it is, and waits longer beside it', async () => {
        remember('/customers', {
            heads: ['nav data-stays="shop-menu"', 'section class="customers"'],
            pieces: [[0], [1, '2 3']],
        });
        render(
            <NavigationSkeleton>
                <nav data-stays="shop-menu">
                    <a href="/orders" aria-current="page" className="lit">
                        Orders
                    </a>
                    <a href="/customers">Customers</a>
                </nav>
            </NavigationSkeleton>,
        );
        say('before', { visit: visit('/customers') });

        await wait(150);
        expect(skeleton()).toBeNull();
        await wait(100);
        const menu = skeleton()?.querySelector('[data-stays="shop-menu"]');
        expect(menu?.textContent).toBe('OrdersCustomers');
        expect(menu?.querySelector('.lit')?.textContent).toBe('Customers');
        expect(skeleton()?.querySelector('.customers')).not.toBeNull();
    });

    it('does not draw late for a page that arrived while it still waited', async () => {
        remember('/customers', {
            heads: ['nav data-stays="shop-menu"'],
            pieces: [[0]],
        });
        render(
            <NavigationSkeleton>
                <nav data-stays="shop-menu">Menu</nav>
            </NavigationSkeleton>,
        );
        const going = visit('/customers');
        say('before', { visit: going });
        await wait(150);
        say('finish', { visit: going });
        await wait(1000);
        expect(skeleton()).toBeNull();
    });
});
