// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { Receipt } from 'lucide-react';
import { describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { NavGroup } from '@/types';

// `useIsMobile` (behind the shared `Sidebar` primitives `NavMain` renders
// into) reads `window.matchMedia` once at module load time, not per render —
// this has to be in place before `@/components/ui/sidebar` is ever imported.
window.matchMedia = vi.fn().mockReturnValue({
    matches: false,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
});

const { SidebarMenu, SidebarProvider } =
    await import('@/components/ui/sidebar');
const { NavMain } = await import('./nav-main');

/**
 * `NavMain` backs the Admin/Staff, Client/Partner and Supplier sidebars alike
 * (each layout only supplies its own `groups`) — one component, one test, not
 * three copies. The active row must be discoverable four ways at once: by
 * sight (the existing brand-tinted rail), by `data-active` (what
 * `SidebarMenuButton`'s own styling hooks into), by keyboard (a real,
 * focusable `<a>`), and by a screen reader (`aria-current="page"`, not just a
 * visual treatment nothing but the eye can read).
 */

let currentUrl = '/dashboard';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        usePage: () => ({ url: currentUrl }),
    };
});

function renderNav(groups: NavGroup[], { collapsed = false } = {}) {
    return render(
        <TooltipProvider>
            <SidebarProvider defaultOpen={!collapsed}>
                <SidebarMenu>
                    <NavMain groups={groups} />
                </SidebarMenu>
            </SidebarProvider>
        </TooltipProvider>,
    );
}

const groups: NavGroup[] = [
    {
        label: 'Overview',
        items: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Orders', href: '/orders' },
        ],
    },
];

describe('NavMain active-route accessibility', () => {
    it('marks the current route with aria-current="page" and the others with none', () => {
        currentUrl = '/dashboard';
        renderNav(groups);

        expect(screen.getByRole('link', { name: 'Dashboard' })).toHaveAttribute(
            'aria-current',
            'page',
        );
        expect(
            screen.getByRole('link', { name: 'Orders' }),
        ).not.toHaveAttribute('aria-current');
    });

    it('still exposes the visual data-active hook the active row styles from', () => {
        currentUrl = '/orders';
        renderNav(groups);

        expect(screen.getByRole('link', { name: 'Orders' })).toHaveAttribute(
            'data-active',
            'true',
        );
        expect(screen.getByRole('link', { name: 'Dashboard' })).toHaveAttribute(
            'data-active',
            'false',
        );
    });

    it('keeps every item a real, keyboard-focusable link regardless of active state', () => {
        currentUrl = '/dashboard';
        renderNav(groups);

        for (const name of ['Dashboard', 'Orders']) {
            const link = screen.getByRole('link', { name });
            link.focus();
            expect(link).toHaveFocus();
        }
    });

    it('gives the current route an accessible name a screen reader announces as current', () => {
        currentUrl = '/dashboard';
        renderNav(groups);

        // getByRole with a "current" filter is how testing-library surfaces
        // exactly what assistive tech would announce.
        expect(
            screen.getByRole('link', { name: 'Dashboard', current: 'page' }),
        ).toBeInTheDocument();
    });
});

describe('NavMain nested sections', () => {
    const nested: NavGroup[] = [
        {
            label: 'Administration',
            items: [
                {
                    title: 'Finance',
                    href: '/payments',
                    items: [
                        {
                            title: 'Partner Finance',
                            href: '/payments',
                            items: [
                                { title: 'Payments', href: '/payments' },
                                { title: 'Wallets', href: '/wallets' },
                            ],
                        },
                        {
                            title: 'Supplier Finance',
                            href: '/vendor-payables',
                            items: [
                                {
                                    title: 'Payables',
                                    href: '/vendor-payables',
                                },
                            ],
                        },
                    ],
                },
            ],
        },
    ];

    it('opens the sections holding the current page and marks it current', () => {
        currentUrl = '/wallets';
        renderNav(nested);

        expect(
            screen.getByRole('link', { name: 'Wallets', current: 'page' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Partner Finance' }),
        ).toHaveAttribute('aria-expanded', 'true');
        expect(
            screen.getByRole('button', { name: 'Supplier Finance' }),
        ).toHaveAttribute('aria-expanded', 'false');
        expect(
            screen.queryByRole('link', { name: 'Payables' }),
        ).not.toBeInTheDocument();
    });
});

describe('NavMain sub-item icons', () => {
    const withIcons: NavGroup[] = [
        {
            label: 'Administration',
            items: [
                {
                    title: 'Finance',
                    href: '/payables',
                    icon: Receipt,
                    items: [
                        { title: 'Payables', href: '/payables', icon: Receipt },
                    ],
                },
            ],
        },
    ];

    it('draws the menu’s icon and none beside its pages, which hang from it by lines', () => {
        currentUrl = '/payables';
        renderNav(withIcons);

        const icon = screen
            .getByRole('button', { name: 'Finance' })
            .querySelector('svg');
        expect(icon).toHaveAttribute('aria-hidden', 'true');
        expect(
            screen
                .getByRole('link', { name: 'Payables', current: 'page' })
                .querySelector('svg'),
        ).toBeNull();
    });

    it('draws none in the menu that opens beside the collapsed rail either', () => {
        currentUrl = '/payables';
        renderNav(withIcons, { collapsed: true });
        fireEvent.keyDown(screen.getByRole('button', { name: 'Finance' }), {
            key: 'Enter',
        });

        expect(
            screen
                .getByRole('menuitem', { name: 'Payables' })
                .querySelector('svg'),
        ).toBeNull();
    });
});

describe('NavMain collapsed to icons', () => {
    const finance: NavGroup[] = [
        {
            label: 'Administration',
            items: [
                {
                    title: 'Finance',
                    href: '/payments',
                    items: [
                        {
                            title: 'Partner Finance',
                            href: '/payments',
                            items: [
                                { title: 'Payments', href: '/payments' },
                                { title: 'Wallets', href: '/wallets' },
                            ],
                        },
                        { title: 'Payables', href: '/payables' },
                    ],
                },
            ],
        },
    ];

    it('opens a section’s pages beside the rail, nested sections included', () => {
        currentUrl = '/wallets';
        renderNav(finance, { collapsed: true });

        const trigger = screen.getByRole('button', { name: 'Finance' });
        // Lit while the page open now is inside it.
        expect(trigger).toHaveAttribute('data-active', 'true');

        fireEvent.keyDown(trigger, { key: 'Enter' });

        expect(screen.getByText('Partner Finance')).toBeInTheDocument();
        expect(
            screen.getByRole('menuitem', { name: 'Wallets' }),
        ).toHaveAttribute('aria-current', 'page');
        expect(
            screen.getByRole('menuitem', { name: 'Payables' }),
        ).toHaveAttribute('href', '/payables');
    });
});

describe('NavMain nested selection', () => {
    it('fills both the main menu and the page open now inside it', () => {
        // Not the section's first page: the main menu is filled all the same.
        currentUrl = '/wallets';
        renderNav([
            {
                label: 'Administration',
                items: [
                    {
                        title: 'Finance',
                        href: '/payments',
                        items: [
                            { title: 'Payments', href: '/payments' },
                            { title: 'Wallets', href: '/wallets' },
                        ],
                    },
                ],
            },
        ]);

        expect(screen.getByRole('button', { name: 'Finance' })).toHaveAttribute(
            'data-active',
            'true',
        );
        expect(
            screen.getByRole('link', { name: 'Wallets', current: 'page' }),
        ).toHaveAttribute('data-active', 'true');
        // Still one page announced as current to a screen reader.
        expect(document.querySelectorAll('[aria-current="page"]')).toHaveLength(
            1,
        );
    });
});
