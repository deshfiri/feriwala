import { Undo2 } from 'lucide-react';
import { describe, expect, it } from 'vitest';
import { tabsFrom } from '@/components/tab-bar';
import type { NavGroup } from '@/types';

const groups: NavGroup[] = [
    { label: 'Overview', items: [{ title: 'Dashboard', href: '/dashboard' }] },
    {
        label: 'Workspace',
        items: [
            {
                title: 'Orders',
                href: '/orders',
                items: [
                    { title: 'All Orders', href: '/orders' },
                    { title: 'Returns', href: '/cases' },
                ],
            },
            {
                title: 'Finance',
                href: '/wallet',
                items: [{ title: 'Wallet', href: '/wallet' }],
            },
            { title: 'Websites', href: '/websites', locked: true },
            { title: 'Support', href: '/support' },
        ],
    },
];
const on = (path: string) => (href: unknown) => href === path;

describe("the places in a phone's bottom bar", () => {
    it('puts the wanted pages first, by the shorter of the two names', () => {
        const tabs = tabsFrom(
            groups,
            ['/dashboard', '/wallet', '/orders'],
            on('/none'),
        );

        expect(tabs.slice(0, 3).map((tab) => tab.title)).toEqual([
            'Dashboard',
            'Wallet',
            'Orders',
        ]);
    });

    it('never offers a page the menu does not have, and fills its place', () => {
        const tabs = tabsFrom(groups, ['/dashboard', '/products'], on('/none'));

        expect(tabs.map((tab) => tab.href)).toEqual([
            '/dashboard',
            '/orders',
            '/wallet',
            '/support',
        ]);
        // A locked entry never fills a place.
        expect(tabs.map((tab) => tab.href)).not.toContain('/websites');
    });

    it('names a page inside a wider menu by itself, and lights it alone', () => {
        const wanted = [
            '/dashboard',
            { page: '/cases', title: 'Back', icon: Undo2 },
        ];

        expect(tabsFrom(groups, wanted, on('/cases'))[1]).toMatchObject({
            title: 'Back',
            isActive: true,
        });
        expect(tabsFrom(groups, wanted, on('/orders'))[1].isActive).toBe(false);
    });

    it('lights the place whose menu holds the page being read', () => {
        const tabs = tabsFrom(groups, ['/dashboard', '/orders'], on('/cases'));

        expect(
            tabs.filter((tab) => tab.isActive).map((tab) => tab.title),
        ).toEqual(['Orders']);
    });
});
