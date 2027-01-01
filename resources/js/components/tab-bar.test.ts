import { describe, expect, it } from 'vitest';
import { House } from '@/components/icons';
import { tabsFrom, withoutTabs, type PhoneTab } from '@/components/tab-bar';
import type { NavGroup } from '@/types';

const groups: NavGroup[] = [
    { label: 'Overview', items: [{ title: 'Dashboard', href: '/dashboard' }] },
    {
        label: 'Workspace',
        items: [
            {
                title: 'Finance',
                href: '/wallet',
                items: [
                    { title: 'Wallet', href: '/wallet' },
                    { title: 'Withdrawals', href: '/withdrawals' },
                ],
            },
            {
                title: 'Orders',
                href: '/orders',
                items: [
                    { title: 'All Orders', href: '/orders' },
                    { title: 'Returns', href: '/cases' },
                    { title: 'Unfinished', href: '/unfinished' },
                ],
            },
            { title: 'Support', href: '/support' },
        ],
    },
];
const tab = (title: string, ...pages: string[]): PhoneTab => ({
    title,
    icon: House,
    pages,
});
const wanted = [
    tab('Home', '/dashboard'),
    tab('Orders', '/orders'),
    tab('Products', '/products'),
    { ...tab('Wallet', '/wallet'), pageOnly: true },
];
const on = (path: string) => (href: unknown) => href === path;

describe("the places in a phone's bottom bar", () => {
    it("keeps the panel's order and leaves out what the menu does not hold", () => {
        const tabs = tabsFrom(groups, wanted, on('/none'));

        expect(tabs.map((place) => place.title)).toEqual([
            'Home',
            'Orders',
            'Wallet',
        ]);
    });

    it('opens the first of its pages the account has', () => {
        const tabs = tabsFrom(
            groups,
            [tab('Orders', '/wholesale', '/orders')],
            on('/none'),
        );

        expect(tabs[0].href).toBe('/orders');
    });

    it('lights the place whose section holds the page being read', () => {
        const tabs = tabsFrom(groups, wanted, on('/cases'));

        expect(
            tabs.filter((place) => place.isActive).map((place) => place.title),
        ).toEqual(['Orders']);
    });

    it('leaves under More what the bar does not have: no section it opens', () => {
        const more = withoutTabs(groups, tabsFrom(groups, wanted, on('/none')));

        expect(more).toHaveLength(1);
        // Of Finance only the Wallet is in the bar, so the rest of it stays.
        expect(more[0].items.map((item) => [item.title, item.href])).toEqual([
            ['Withdrawals', '/withdrawals'],
            ['Support', '/support'],
        ]);
    });

    it('keeps a section whose place the account does not have in its bar', () => {
        const more = withoutTabs(
            groups,
            tabsFrom(groups, [tab('Home', '/dashboard')], on('/none')),
        );

        expect(more[0].items.map((item) => item.title)).toEqual([
            'Finance',
            'Orders',
            'Support',
        ]);
    });
});
