// @vitest-environment jsdom

import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { House } from '@/components/icons';
import { tabsFrom } from '@/components/tab-bar';
import type { NavGroup } from '@/types';
import SectionPages from './section-pages';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));
vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Link: ({
            prefetch: _prefetch,
            children,
            ...rest
        }: {
            prefetch?: boolean;
            children?: unknown;
        }) => createElement('a', rest, children as never),
        usePage: () => ({ url: '/' }),
    };
});

const groups: NavGroup[] = [
    {
        label: 'Workspace',
        items: [
            {
                title: 'Orders',
                href: '/orders',
                items: [
                    { title: 'All orders', href: '/orders' },
                    { title: 'Returns', href: 'https://banij.test/cases' },
                ],
            },
            {
                title: 'Finance',
                href: '/wallet',
                items: [
                    { title: 'Wallet', href: '/wallet' },
                    { title: 'Withdrawals', href: '/withdrawals' },
                ],
            },
        ],
    },
];
const tabs = tabsFrom(
    groups,
    [
        { title: 'Orders', icon: House, pages: ['/orders'] },
        { title: 'Wallet', icon: House, pages: ['/wallet'], pageOnly: true },
    ],
    () => false,
);
const titles = () =>
    screen.queryAllByRole('link').map((link) => link.textContent);

describe("the pages of a section in a phone's bottom bar", () => {
    afterEach(cleanup);

    it('are tabs on each of them, the open one marked', () => {
        render(<SectionPages tabs={tabs} path="/cases" />);

        expect(screen.getByRole('navigation', { name: 'Orders' })).toHaveClass(
            'sm:hidden',
        );
        // Written as the menu writes them.
        expect(titles()).toEqual(['All Orders', 'Returns']);
        expect(screen.getByRole('link', { name: 'Returns' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        expect(
            screen.getByRole('link', { name: 'All Orders' }),
        ).not.toHaveAttribute('aria-current');
    });

    it('are not on a page inside one of them, or anywhere else', () => {
        render(<SectionPages tabs={tabs} path="/orders/42" />);
        expect(titles()).toEqual([]);

        render(<SectionPages tabs={tabs} path="/support" />);
        expect(titles()).toEqual([]);
    });

    it('name once the lists the page has its own tabs between', () => {
        const own = tabsFrom(
            [
                {
                    label: 'Workspace',
                    items: [
                        {
                            title: 'Orders',
                            href: '/orders',
                            items: [
                                { title: 'All orders', href: '/orders' },
                                { title: 'Wholesale', href: '/orders/bulk' },
                                { title: 'Returns', href: '/cases' },
                            ],
                        },
                    ],
                },
            ],
            [
                {
                    title: 'Orders',
                    icon: House,
                    pages: ['/orders'],
                    ownTabs: ['/orders/bulk'],
                },
            ],
            () => false,
        );
        const { rerender } = render(
            <SectionPages tabs={own} path="/orders/bulk" />,
        );
        const orders = () => screen.getByRole('link', { name: 'Orders' });

        expect(titles()).toEqual(['Orders', 'Returns']);
        expect(orders()).toHaveAttribute('href', '/orders');
        expect(orders()).toHaveAttribute('aria-current', 'page');

        rerender(<SectionPages tabs={own} path="/cases" />);
        expect(orders()).not.toHaveAttribute('aria-current');
    });

    it('are not on a place that is one page, its section under More', () => {
        render(<SectionPages tabs={tabs} path="/wallet" />);
        expect(titles()).toEqual([]);
    });
});
