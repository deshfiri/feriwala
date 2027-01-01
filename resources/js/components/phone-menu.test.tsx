// @vitest-environment jsdom

import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ClipboardList, Settings, Users } from '@/components/icons';
import { SidebarProvider, useSidebar } from '@/components/ui/sidebar';
import type { NavGroup, NavItem } from '@/types';
import PhoneMenu from './phone-menu';

const page = vi.hoisted(() => ({ url: '/dashboard' }));

// The appearance switch asks the browser whether it is dark.
window.matchMedia = vi.fn().mockReturnValue({
    matches: false,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
});

vi.mock('@/hooks/use-mobile', () => ({ useIsMobile: () => true }));
vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string) => key,
        locale: 'en',
        available: [
            { value: 'en', label: 'English' },
            { value: 'bn', label: 'বাংলা' },
        ],
    }),
}));
vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { on: () => () => {} },
        Link: ({
            href,
            children,
            onClick,
            'aria-current': current,
        }: {
            href: string;
            children?: unknown;
            onClick?: () => void;
            'aria-current'?: string;
        }) =>
            createElement(
                'a',
                {
                    href,
                    'aria-current': current,
                    onClick: (event: Event) => {
                        event.preventDefault();
                        onClick?.();
                    },
                },
                children as never,
            ),
        usePage: () => ({ url: page.url }),
    };
});

const orders: NavItem = {
    title: 'Orders',
    href: '/orders',
    icon: ClipboardList,
    items: [
        { title: 'Returns', href: '/returns' },
        { title: 'Unfinished', href: '/unfinished', locked: true },
    ],
};
const business: NavItem = {
    title: 'Business',
    href: '/staff',
    items: [
        { title: 'Staff', href: '/staff' },
        {
            title: 'Money',
            href: '/payments',
            items: [{ title: 'Payments', href: '/payments' }],
        },
    ],
};
const workspace: NavGroup = {
    label: 'Workspace',
    items: [
        orders,
        { title: 'Customers', href: '/customers', icon: Users },
        business,
    ],
};
const footer: NavItem[] = [
    { title: 'Settings', href: '/settings', icon: Settings },
];

function More() {
    const { setOpenMobile } = useSidebar();

    return <button onClick={() => setOpenMobile(true)}>More</button>;
}

function openMenu(groups: NavGroup[] = [workspace], url = '/dashboard') {
    page.url = url;
    render(
        <SidebarProvider>
            <More />
            <PhoneMenu groups={groups} footer={footer} />
        </SidebarProvider>,
    );
    fireEvent.click(screen.getByText('More'));

    return screen.getByRole('dialog');
}

const section = (name: string) => screen.getByRole('button', { name });

describe("a phone's menu", () => {
    afterEach(cleanup);

    it('has no heading over a single group, and the pinned entries apart', () => {
        const menu = openMenu();

        expect(within(menu).getAllByRole('list')).toHaveLength(2);
        expect(within(menu).queryByText('Workspace')).toBeNull();
        expect(
            within(menu)
                .getAllByRole('listitem')
                .map((row) => row.textContent),
        ).toEqual(['Orders', 'Customers', 'Business', 'Settings']);
    });

    it('names its groups when there are several', () => {
        const menu = openMenu([
            workspace,
            { label: 'System', items: [{ title: 'Audit', href: '/audit' }] },
        ]);

        expect(
            within(menu)
                .getAllByRole('heading', { level: 2 })
                .map((heading) => heading.textContent),
        ).toEqual(expect.arrayContaining(['Workspace', 'System']));
        expect(within(menu).getAllByRole('list')).toHaveLength(3);
    });

    it('opens a section in place and shuts the one before it', () => {
        openMenu();
        fireEvent.click(section('Orders'));
        expect(section('Orders')).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByRole('link', { name: 'Returns' })).toBeVisible();
        expect(screen.getByRole('img', { name: 'nav.locked' })).toBeVisible();

        fireEvent.click(section('Business'));
        expect(section('Orders')).toHaveAttribute('aria-expanded', 'false');
        expect(section('Business')).toHaveAttribute('aria-expanded', 'true');
    });

    it('opens at the page you are on, however deep', () => {
        openMenu([workspace], '/payments');
        expect(section('Business')).toHaveAttribute('aria-expanded', 'true');
        expect(section('Money')).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByRole('link', { name: 'Payments' })).toHaveAttribute(
            'aria-current',
            'page',
        );
    });

    it('closes on a page chosen, and on its handle', () => {
        openMenu();
        fireEvent.click(screen.getByRole('link', { name: 'Customers' }));
        expect(screen.queryByRole('dialog')).toBeNull();

        fireEvent.click(screen.getByText('More'));
        fireEvent.click(section('nav.tab_bar.close'));
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    describe('pulled with a finger', () => {
        const pull = (from: Element, to: number) => {
            const at = (clientY: number) => ({
                touches: [{ clientX: 50, clientY }],
                changedTouches: [{ clientX: 50, clientY }],
            });

            fireEvent.touchStart(from, at(100));
            fireEvent.touchMove(from, at(100 + to));
        };

        it('follows it, springs back from a short pull, and goes on a long one', () => {
            const menu = openMenu();
            const handle = section('nav.tab_bar.close');
            // Slow enough not to be a flick.
            vi.spyOn(Event.prototype, 'timeStamp', 'get')
                .mockReturnValueOnce(0)
                .mockReturnValue(5000);

            pull(handle, 60);
            expect(menu.style.translate).toBe('0 60px');
            fireEvent.touchEnd(handle);
            expect(menu.style.translate).toBe('');
            expect(menu).toBeInTheDocument();

            pull(handle, 150);
            fireEvent.touchEnd(handle);
            expect(screen.queryByRole('dialog')).toBeNull();
            vi.restoreAllMocks();
        });

        it('leaves a list that is scrolled down to its own scrolling', () => {
            const menu = openMenu();
            const row = section('Orders');

            menu.querySelector('[data-scrolls]')!.scrollTop = 40;
            pull(row, 150);
            fireEvent.touchEnd(row);
            expect(menu.style.translate).toBe('');
            expect(menu).toBeInTheDocument();
        });
    });
});
