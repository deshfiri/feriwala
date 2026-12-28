// @vitest-environment jsdom

import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { NavGroup } from '@/types';

type Listener = (event: { detail: object; defaultPrevented: boolean }) => void;

const inertia = vi.hoisted(() => ({
    listeners: new Map<string, Set<unknown>>(),
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (name: string, listener: unknown) => {
            const all = inertia.listeners.get(name) ?? new Set();
            all.add(listener);
            inertia.listeners.set(name, all);

            return () => all.delete(listener);
        },
    },
    usePage: () => ({ url: '/orders?page=2' }),
}));

const { PressedEntry, useMenuUrl, usePressedEntry } =
    await import('./use-pressed-entry');

const say = (name: string, detail: object) =>
    act(() =>
        inertia.listeners
            .get(name)
            ?.forEach((listener) =>
                (listener as Listener)({ detail, defaultPrevented: false }),
            ),
    );
const visit = (path: string, more: object = {}) => ({
    id: path,
    url: new URL(path, 'http://localhost'),
    method: 'get',
    prefetch: false,
    async: false,
    ...more,
});

const groups: NavGroup[] = [
    {
        label: 'Work',
        items: [
            { title: 'Orders', href: '/orders' },
            {
                title: 'Products',
                href: '/catalog',
                items: [{ title: 'Browse', href: '/catalog/browse' }],
            },
        ],
    },
];
const footer = [{ title: 'Settings', href: '/settings/profile' }];

function Entry({ href }: { href: string }) {
    const { isCurrentUrl } = useMenuUrl();

    return <a href={href}>{isCurrentUrl(href) ? 'lit' : 'plain'}</a>;
}

function Menu() {
    return (
        <PressedEntry value={usePressedEntry(groups, footer)}>
            {['/orders', '/catalog/browse', '/settings/profile'].map((href) => (
                <Entry key={href} href={href} />
            ))}
        </PressedEntry>
    );
}

const lit = () =>
    screen
        .getAllByRole('link')
        .flatMap((link) =>
            link.textContent === 'lit' ? [link.getAttribute('href')] : [],
        );

describe("the panel's menu", () => {
    afterEach(cleanup);

    it('lights the entry that was pressed at once, and only that one', () => {
        render(<Menu />);
        expect(lit()).toEqual(['/orders']);

        say('before', { visit: visit('/catalog/browse') });
        expect(lit()).toEqual(['/catalog/browse']);

        say('before', { visit: visit('/settings/profile') });
        expect(lit()).toEqual(['/settings/profile']);
    });

    it('goes back when the page did not open', () => {
        render(<Menu />);
        const pressed = visit('/catalog/browse');

        say('before', { visit: pressed });
        say('finish', { visit: pressed });

        expect(lit()).toEqual(['/orders']);
    });

    it('stays as it is for a page no menu names, and for one only fetched ahead', () => {
        render(<Menu />);

        say('before', { visit: visit('/orders/42') });
        expect(lit()).toEqual(['/orders']);

        say('before', { visit: visit('/catalog/browse', { prefetch: true }) });
        expect(lit()).toEqual(['/orders']);
    });
});
