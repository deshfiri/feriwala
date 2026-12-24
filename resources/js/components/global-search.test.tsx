// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { ClipboardList } from 'lucide-react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { NavGroup } from '@/types';

const { page, visit } = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown> },
    visit: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
    router: { visit },
}));

const { default: GlobalSearch } = await import('./global-search');

const groups: NavGroup[] = [
    {
        label: 'Workspace',
        items: [
            {
                title: 'Orders',
                href: '/orders',
                icon: ClipboardList,
                items: [
                    { title: 'All Orders', href: '/orders/all' },
                    { title: 'Storefront Orders', href: '/orders/store' },
                ],
            },
        ],
    },
];

beforeEach(() => {
    page.props = {
        locale: { current: 'en', direction: 'ltr', available: [] },
        translations: {
            nav: {
                all_orders: 'All Orders',
                store_orders: 'Storefront Orders',
                search: {
                    open: 'Search pages',
                    title: 'Go to page',
                    description: 'Search the pages you have access to.',
                    placeholder: 'Search pages…',
                    no_results: 'No page matches ":query".',
                },
            },
            page_descriptions: {
                nav: {
                    all_orders: 'Every order in one list',
                    store_orders: 'Orders from websites',
                },
            },
        },
    };

    // jsdom draws nothing, so it has nothing to scroll into view.
    Element.prototype.scrollIntoView = vi.fn();

    // A screen wide enough for the bar's field.
    window.matchMedia = vi.fn().mockReturnValue({
        matches: true,
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
    }) as unknown as typeof window.matchMedia;
});

afterEach(() => {
    cleanup();
    visit.mockReset();
});

const field = () => screen.getByRole('combobox', { name: 'Go to page' });

/** The heading each group of results is shown under. */
const headings = () =>
    screen
        .getAllByRole('group')
        .map(
            (group) =>
                document.getElementById(
                    group.getAttribute('aria-labelledby') as string,
                )?.textContent,
        );

/**
 * Search, redesigned 2026-12-24 to the owner's reference: the pages open in a
 * panel beneath the bar's field, each with its line of words and the menu it
 * sits in.
 */
describe('search pages', () => {
    it('lists each page with its line, under the menu it sits in', () => {
        render(<GlobalSearch groups={groups} />);

        fireEvent.focus(field());

        const row = screen.getByRole('option', { name: /All Orders/ });
        expect(row.textContent).toContain('Every order in one list');
        expect(screen.getByText('Orders from websites')).toBeTruthy();
        expect(headings()).toEqual(['Workspace', 'Orders']);
    });

    it('names the menu a page sat under once the menus are flattened', () => {
        render(
            <GlobalSearch
                groups={[
                    {
                        label: 'Workspace',
                        items: [
                            {
                                title: 'Storefront Orders',
                                href: '/orders/store',
                                menu: { title: 'Orders', icon: ClipboardList },
                            },
                        ],
                    },
                ]}
            />,
        );

        fireEvent.focus(field());

        expect(
            screen.getByRole('option', { name: /Storefront Orders/ }),
        ).toBeTruthy();
        expect(headings()).toEqual(['Orders']);
    });

    it('leaves the dashboard out', () => {
        render(
            <GlobalSearch
                groups={[
                    {
                        label: 'Overview',
                        items: [
                            { title: 'Dashboard', href: '/admin/dashboard' },
                            { title: 'All Orders', href: '/orders/all' },
                        ],
                    },
                ]}
            />,
        );

        fireEvent.focus(field());

        expect(screen.queryByRole('option', { name: 'Dashboard' })).toBeNull();
        expect(screen.getByRole('option', { name: 'All Orders' })).toBeTruthy();
    });

    it('finds a page by the words in its line', () => {
        render(<GlobalSearch groups={groups} />);

        fireEvent.change(field(), { target: { value: 'websites' } });

        expect(
            screen.getByRole('option', { name: /Storefront Orders/ }),
        ).toBeTruthy();
        expect(screen.queryByRole('option', { name: /All Orders/ })).toBeNull();
    });

    it('matches a line by the start of its words only', () => {
        render(<GlobalSearch groups={groups} />);

        // "rom" sits inside "from", but starts no word of any line or name.
        fireEvent.change(field(), { target: { value: 'rom' } });

        expect(screen.queryAllByRole('option')).toHaveLength(0);
    });

    it('opens the page the arrow keys reach with Enter', () => {
        render(<GlobalSearch groups={groups} />);

        fireEvent.focus(field());
        fireEvent.keyDown(field(), { key: 'ArrowDown' });
        fireEvent.keyDown(field(), { key: 'Enter' });

        expect(visit).toHaveBeenCalledWith('/orders/all');
    });
});
