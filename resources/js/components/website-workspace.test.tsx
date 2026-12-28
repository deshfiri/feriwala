// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/hooks/use-opening-path', () => ({ useOpeningPath: () => null }));
vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Link: ({
            href,
            children,
            prefetch,
            ...rest
        }: {
            href: string | { url: string };
            prefetch?: boolean;
            children?: unknown;
        }) =>
            createElement(
                'a',
                {
                    href: typeof href === 'string' ? href : href.url,
                    'data-ahead': prefetch,
                    ...rest,
                },
                children as never,
            ),
        router: { visit: vi.fn() },
        usePage: () => ({ props: { translations: {} }, url: '/' }),
    };
});

const { default: WebsiteWorkspace } = await import('./website-workspace');

const website = {
    id: '01WEBSITE',
    name: 'Nasrin Fashion',
    host: 'nasrinfashion.com',
    status: 'active',
    status_label: 'Active',
};

const menuLinks = () =>
    [
        ...(screen.getAllByRole('navigation')[0]?.querySelectorAll('a') ?? []),
    ].map((link) => link.getAttribute('href'));

describe('the menu around a website’s pages', () => {
    it('gives staff every part of the website, each on the admin side', () => {
        render(
            <WebsiteWorkspace
                website={website}
                scope="admin"
                current="integration"
            >
                <p>page</p>
            </WebsiteWorkspace>,
        );

        const links = menuLinks();

        expect(links).toEqual(
            expect.arrayContaining([
                '/admin/websites/01WEBSITE/integration',
                '/admin/websites/01WEBSITE/products',
                '/admin/websites/01WEBSITE/coupons',
                '/admin/websites/01WEBSITE/messages',
                '/admin/websites/01WEBSITE/marketing',
                '/admin/websites/01WEBSITE/settings/design',
            ]),
        );
        // The status is on the Banij Link (owner, 2026-12-21).
        expect(links).not.toContain(
            '/admin/websites/01WEBSITE/status-and-history',
        );
        expect(links.every((href) => href?.startsWith('/admin/'))).toBe(true);
        // Each is sent for as the pointer rests on it, as the sidebar's are.
        expect(
            screen
                .getAllByRole('navigation')[0]
                .querySelectorAll('a:not([data-ahead="true"])'),
        ).toHaveLength(0);
        expect(
            screen.getByText('website.menu.visit_admin'),
        ).toBeInTheDocument();
    });

    it('shows staff who may only look just what they can open', () => {
        render(
            <WebsiteWorkspace
                website={website}
                scope="admin"
                current="history"
                canManage={false}
            >
                <p>page</p>
            </WebsiteWorkspace>,
        );

        expect(menuLinks()).toEqual([
            '/admin/websites/01WEBSITE/status-and-history',
        ]);
    });

    it("keeps a partner on their own pages; the Banij Link is staff's (2026-12-21)", () => {
        render(
            <WebsiteWorkspace website={website} current="status">
                <p>page</p>
            </WebsiteWorkspace>,
        );

        expect(menuLinks()).toEqual([
            '/websites/01WEBSITE/settings/design',
            '/websites/01WEBSITE/settings/home',
            '/websites/01WEBSITE/settings/details',
            '/websites/01WEBSITE/settings/social',
            '/websites/01WEBSITE/settings/notifications',
            '/websites/01WEBSITE/settings/checkout',
            '/websites/01WEBSITE/marketing',
            '/websites/01WEBSITE/storefront-update',
        ]);
    });
});
