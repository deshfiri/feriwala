// @vitest-environment jsdom

import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ClipboardList } from '@/components/icons';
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

/**
 * Search, redesigned 2026-12-24 to the owner's reference: the pages open in a
 * panel beneath the bar's field, each with its line of words and the menu it
 * sits in.
 */
describe('search pages', () => {
    it('lists each page with its line and the menu it sits in', () => {
        render(<GlobalSearch groups={groups} />);

        fireEvent.focus(field());

        const row = screen.getByRole('option', { name: /All Orders/ });
        expect(row.textContent).toContain('Every order in one list');
        expect(row.textContent).toContain('Orders');
        expect(screen.getByText('Orders from websites')).toBeTruthy();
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

        const row = screen.getByRole('option', { name: /Storefront Orders/ });
        expect(row.textContent).toContain('Orders');
        expect(row.textContent).not.toContain('Workspace');
    });

    it("names a page inside a menu in the regular weight and a menu's own entry in the medium (owner, 2026-12-26)", () => {
        render(
            <GlobalSearch
                groups={[
                    {
                        label: 'Workspace',
                        items: [
                            // First, so the highlight sits here and the two
                            // rows below show their resting weight.
                            {
                                title: 'All Orders',
                                href: '/orders/all',
                                menu: { title: 'Orders', icon: ClipboardList },
                            },
                            { title: 'Content Library', href: '/content' },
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

        const name = (option: RegExp) =>
            screen
                .getByRole('option', { name: option })
                .querySelector('span span')!.className;

        expect(name(/Content Library/)).toContain('font-medium');
        expect(name(/Storefront Orders/)).toContain('font-normal');
    });

    it('hangs the results beneath the field by layout, never by a measured place', () => {
        render(
            <GlobalSearch
                groups={[
                    {
                        label: 'Administration',
                        items: [{ title: 'Content Library', href: '/content' }],
                    },
                ]}
            />,
        );

        fireEvent.focus(field());

        const panel = document.querySelector<HTMLElement>(
            '[data-slot="search-results"]',
        )!;

        // A measured place could go stale and left the panel at the screen's
        // left edge (2026-12-27).
        expect(panel.style.left).toBe('');
        expect(panel.className).toContain('inset-x-0');
        expect(panel.className).toContain('mx-auto');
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

    it('fades the panel away on Esc before it goes', () => {
        vi.useFakeTimers();
        render(<GlobalSearch groups={groups} />);

        fireEvent.focus(field());
        const panel = document.querySelector('[data-slot="search-results"]');
        expect(panel?.getAttribute('data-state')).toBe('open');

        fireEvent.keyDown(field(), { key: 'Escape' });
        expect(panel?.getAttribute('data-state')).toBe('closed');

        act(() => {
            vi.advanceTimersByTime(300);
        });
        expect(
            document
                .querySelector('[data-slot="search-results"]')
                ?.hasAttribute('hidden') ?? true,
        ).toBe(true);
        vi.useRealTimers();
    });

    it('opens afresh every time: no words of before, the list from its top', () => {
        vi.useFakeTimers();
        render(<GlobalSearch groups={groups} />);

        fireEvent.change(field(), { target: { value: 'websites' } });
        const list = document.querySelector<HTMLElement>('[role="listbox"]');
        if (list) {
            list.scrollTop = 120;
        }
        fireEvent.keyDown(field(), { key: 'Escape' });

        // Gone, and the field in the bar emptied out of sight.
        act(() => {
            vi.advanceTimersByTime(300);
        });
        expect(field()).toHaveProperty('value', '');

        fireEvent.focus(field());

        expect(field()).toHaveProperty('value', '');
        expect(screen.getAllByRole('option')).toHaveLength(3);
        expect(
            document.querySelector<HTMLElement>('[role="listbox"]')?.scrollTop,
        ).toBe(0);
        vi.useRealTimers();
    });

    it('opens afresh with Ctrl K and puts the cursor in the field', () => {
        render(<GlobalSearch groups={groups} />);

        fireEvent.change(field(), { target: { value: 'websites' } });
        fireEvent.keyDown(field(), { key: 'Escape' });
        fireEvent.keyDown(document, { key: 'k', ctrlKey: true });

        expect(field()).toHaveProperty('value', '');
        expect(document.activeElement).toBe(field());
        expect(screen.getAllByRole('option')).toHaveLength(3);
    });

    it('opens the page the arrow keys reach with Enter', () => {
        render(<GlobalSearch groups={groups} />);

        fireEvent.focus(field());
        fireEvent.keyDown(field(), { key: 'ArrowDown' });
        fireEvent.keyDown(field(), { key: 'Enter' });

        expect(visit).toHaveBeenCalledWith('/orders/all');
    });
});
