// @vitest-environment jsdom

import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { NavGroup, NavItem } from '@/types';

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
            // Its own pages are its too, so it says for itself when it is open.
            { title: 'Wallet', href: '/wallet', isActive: false },
            {
                title: 'Products',
                href: '/catalog',
                items: [{ title: 'Browse', href: '/catalog/browse' }],
            },
        ],
    },
];
const footer = [{ title: 'Settings', href: '/settings/profile' }];

/** As the menus draw an entry: by its own word, or else by the address. */
function Entry({ href, isActive }: NavItem) {
    const { isCurrentUrl } = useMenuUrl();

    return (
        <a href={href as string}>
            {(isActive ?? isCurrentUrl(href)) ? 'lit' : 'plain'}
        </a>
    );
}

function Menu({ of = groups }: { of?: NavGroup[] }) {
    const menu = usePressedEntry(of, footer);

    return (
        <PressedEntry value={menu.pressed}>
            {[...menu.groups.flatMap((group) => group.items), ...menu.footer]
                .flatMap((item) => item.items ?? [item])
                .map((item) => (
                    <Entry key={item.title} {...item} />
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

    it('puts out an entry that says for itself that it is open, and lights one that says it is not', () => {
        const onWallet = groups.map((group) => ({
            ...group,
            items: group.items.map((item) => ({
                ...item,
                isActive: item.href === '/wallet',
            })),
        }));

        render(<Menu of={onWallet} />);
        expect(lit()).toEqual(['/wallet']);

        // One entry at a time, whichever way they say it (2026-12-28).
        say('before', { visit: visit('/orders') });
        expect(lit()).toEqual(['/orders']);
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
