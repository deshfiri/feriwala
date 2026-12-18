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
        router: { visit: vi.fn() },
        usePage: () => ({ props: { translations: {} }, url: '/' }),
    };
});

const { default: WebsiteWorkspace } = await import('./website-workspace');

const website = {
    id: '01WEBSITE',
    name: 'Nasrin Fashion',
    host: 'nasrin.feriwala.shop',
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
                current="overview"
            >
                <p>page</p>
            </WebsiteWorkspace>,
        );

        const links = menuLinks();

        expect(links).toEqual(
            expect.arrayContaining([
                '/admin/websites/01WEBSITE',
                '/admin/websites/01WEBSITE/domain-and-hosting',
                '/admin/websites/01WEBSITE/store-connection',
                '/admin/websites/01WEBSITE/integration',
                '/admin/websites/01WEBSITE/status-and-history',
                '/admin/websites/01WEBSITE/products',
                '/admin/websites/01WEBSITE/coupons',
                '/admin/websites/01WEBSITE/messages',
                '/admin/websites/01WEBSITE/marketing',
                '/admin/websites/01WEBSITE/settings/design',
            ]),
        );
        expect(links.every((href) => href?.startsWith('/admin/'))).toBe(true);
        expect(
            screen.getByText('website.menu.visit_admin'),
        ).toBeInTheDocument();
    });

    it('shows staff who may only look just what they can open', () => {
        render(
            <WebsiteWorkspace
                website={website}
                scope="admin"
                current="overview"
                canManage={false}
            >
                <p>page</p>
            </WebsiteWorkspace>,
        );

        expect(menuLinks()).toEqual([
            '/admin/websites/01WEBSITE',
            '/admin/websites/01WEBSITE/domain-and-hosting',
            '/admin/websites/01WEBSITE/status-and-history',
        ]);
    });

    it('keeps a partner on their own pages, exactly as before', () => {
        render(
            <WebsiteWorkspace website={website} current="overview">
                <p>page</p>
            </WebsiteWorkspace>,
        );

        expect(menuLinks()).toEqual([
            '/websites/01WEBSITE',
            '/websites/01WEBSITE/settings/design',
            '/websites/01WEBSITE/settings/home',
            '/websites/01WEBSITE/settings/details',
            '/websites/01WEBSITE/settings/social',
            '/websites/01WEBSITE/settings/notifications',
            '/websites/01WEBSITE/settings/checkout',
            '/websites/01WEBSITE/marketing',
            '/websites/01WEBSITE/domain-and-hosting',
            '/websites/01WEBSITE/storefront-update',
            '/websites/01WEBSITE/integration',
        ]);
    });
});
