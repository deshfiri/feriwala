// @vitest-environment jsdom

import { configure, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type {
    WebsiteAllocationCard,
    WebsiteOwnerSummary,
} from '@/types/website';

configure({ testIdAttribute: 'data-test' });

const websitesPage = vi.hoisted(() => ({
    props: { translations: {} } as Record<string, unknown>,
}));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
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
        usePage: () => websitesPage,
    };
});

const { default: Websites } = await import('./index');

function summary(
    overrides: Partial<WebsiteOwnerSummary> = {},
): WebsiteOwnerSummary {
    return {
        time_left: { domain: null, hosting: null },
        domain_record: null,
        hosting_record: null,
        id: '01WEBSITE',
        name: 'Nasrin Fashion',
        host: 'nasrinfashion.com',
        status: 'active',
        status_label: 'Active',
        is_live: true,
        connection_health: 'healthy',
        last_synced_at: '2026-09-16T10:00:00+06:00',
        outstanding_charges: 0,
        account: null,
        created_at: '2026-09-16T10:00:00+06:00',
        ...overrides,
    };
}

function allocationCard(
    overrides: Partial<WebsiteAllocationCard> = {},
): WebsiteAllocationCard {
    const term = {
        included: true,
        starts_at: '2026-10-10T09:30:00+06:00',
        expires_at: '2027-10-10T09:30:00+06:00',
        days_remaining: 365,
        package_based: true,
        provider: null,
    };

    const left = {
        expires_at: '2027-10-10T09:30:00+06:00',
        days_remaining: 365,
    };

    return {
        id: '01ALLOCATION',
        slot: 1,
        name: 'Karim Traders',
        website: null,
        domain_name: null,
        partner_name: 'Karim Traders',
        time_left: { domain: left, hosting: left },
        package_name: 'Growth',
        status: 'pending_setup',
        status_label: 'Pending setup',
        status_tone: 'info',
        domain: term,
        hosting: term,
        ...overrides,
    };
}

describe('the websites a package allocates', () => {
    it('says only that setup is pending, with Contact opening a support ticket', () => {
        websitesPage.props = {
            translations: {},
            account: { managesSupport: true },
        };

        try {
            render(
                <Websites
                    allocations={[allocationCard()]}
                    websites={[]}
                    entitlement={{
                        allowed: true,
                        expired: false,
                        limit: 1,
                        used: 0,
                        remaining: 1,
                    }}
                />,
            );

            expect(
                screen.getByText('website.index.setup_pending_title'),
            ).toBeInTheDocument();
            expect(
                screen.getByText('website.index.setup_pending_body'),
            ).toBeInTheDocument();
            // The one thing to press: a support ticket.
            expect(screen.getAllByRole('link')).toHaveLength(1);
            expect(
                screen.getByRole('link', { name: 'website.index.contact' }),
            ).toHaveAttribute('href', '/support/create');
            // No dates, no cards, nothing to set up (D125).
            expect(
                screen.queryByText('website.allocation.days_left'),
            ).not.toBeInTheDocument();
            expect(screen.queryByRole('article')).not.toBeInTheDocument();
        } finally {
            websitesPage.props = { translations: {} };
        }
    });

    it('shows a set-up website once, on its card, with its address and domain', () => {
        render(
            <Websites
                allocations={[
                    allocationCard({
                        name: 'Nasrin Fashion',
                        website: {
                            id: '01WEBSITE',
                            host: 'nasrin.example.com',
                            url: 'https://nasrin.example.com',
                        },
                        domain_name: 'nasrin.example.com',
                        status: 'active',
                        status_label: 'Active',
                        status_tone: 'success',
                        domain: {
                            included: true,
                            starts_at: '2026-10-10T09:30:00+06:00',
                            expires_at: '2027-10-10T09:30:00+06:00',
                            days_remaining: 365,
                            package_based: false,
                            provider: {
                                started_at: '2027-01-05T12:00:00+06:00',
                                expires_at: '2028-01-05T12:00:00+06:00',
                            },
                        },
                    }),
                ]}
                websites={[summary()]}
                entitlement={{
                    allowed: true,
                    expired: false,
                    limit: 1,
                    used: 1,
                    remaining: 0,
                }}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'nasrin.example.com' }),
        ).toHaveAttribute('href', 'https://nasrin.example.com');
        expect(
            screen.getByRole('link', { name: 'website.allocation.open' }),
        ).toBeInTheDocument();
        // The website is on its card, not repeated in the plain list below.
        expect(
            screen.queryByText('website.index.other_websites'),
        ).not.toBeInTheDocument();
        // Days left only: nothing to manage or renew.
        expect(
            screen.queryByText('website.allocation.package_based'),
        ).not.toBeInTheDocument();
    });

    it('says when a term has ended', () => {
        render(
            <Websites
                allocations={[
                    allocationCard({
                        status: 'expired',
                        status_label: 'Expired',
                        status_tone: 'danger',
                        time_left: {
                            domain: null,
                            hosting: {
                                expires_at: '2026-10-01T09:30:00+06:00',
                                days_remaining: -9,
                            },
                        },
                    }),
                ]}
                websites={[]}
                entitlement={{
                    allowed: true,
                    expired: false,
                    limit: 1,
                    used: 0,
                    remaining: 1,
                }}
            />,
        );

        expect(screen.getByText('Expired')).toBeInTheDocument();
        expect(
            screen.getByText('website.allocation.expired_days_ago'),
        ).toBeInTheDocument();
        // A lapsed term is renewed, not set up.
        expect(
            screen.queryByText('website.index.setup_pending_title'),
        ).not.toBeInTheDocument();
    });

    it('writes the days left in the reader’s own digits', () => {
        websitesPage.props = {
            locale: { current: 'bn', direction: 'ltr', available: [] },
            translations: {
                website: { allocation: { days_left: ':days দিন বাকি' } },
            },
        };

        try {
            render(
                <Websites
                    allocations={[
                        allocationCard({
                            website: {
                                id: '01WEBSITE',
                                host: 'nasrin.example.com',
                                url: 'https://nasrin.example.com',
                            },
                            status: 'active',
                            status_label: 'Active',
                            status_tone: 'success',
                        }),
                    ]}
                    websites={[summary()]}
                    entitlement={{
                        allowed: true,
                        expired: false,
                        limit: 1,
                        used: 1,
                        remaining: 0,
                    }}
                />,
            );

            expect(screen.getAllByText('৩৬৫ দিন বাকি')).toHaveLength(2);
        } finally {
            websitesPage.props = { translations: {} };
        }
    });
});

describe('the account’s websites', () => {
    it('locks the page when the package has no website', () => {
        render(
            <Websites
                allocations={[]}
                websites={[]}
                entitlement={{
                    allowed: false,
                    expired: false,
                    limit: 0,
                    used: 0,
                    remaining: 0,
                }}
            />,
        );

        // Locked (D125): said in a title and a line, nothing to press.
        expect(
            screen.getByText('website.index.locked_title'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('website.index.locked_body'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText('website.index.setup_pending_title'),
        ).not.toBeInTheDocument();
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('says setup is pending until Banij sets one up, and never offers a request', () => {
        const { unmount } = render(
            <Websites
                allocations={[]}
                websites={[]}
                entitlement={{
                    allowed: true,
                    expired: false,
                    limit: 1,
                    used: 0,
                    remaining: 1,
                }}
            />,
        );

        expect(
            screen.getByText('website.index.setup_pending_title'),
        ).toBeInTheDocument();
        // Contact only for those who may raise a ticket.
        expect(screen.queryByRole('link')).not.toBeInTheDocument();

        unmount();

        render(
            <Websites
                allocations={[]}
                websites={[summary()]}
                entitlement={{
                    allowed: true,
                    expired: false,
                    limit: 1,
                    used: 1,
                    remaining: 0,
                }}
            />,
        );

        expect(
            screen.getByText('website.index.limit_reached'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText('website.index.setup_pending_title'),
        ).not.toBeInTheDocument();
    });

    it('says why on an expired website entitlement, and shows no setup pending', () => {
        render(
            <Websites
                allocations={[
                    allocationCard({
                        status: 'expired',
                        status_label: 'Expired',
                        status_tone: 'danger',
                    }),
                ]}
                websites={[]}
                entitlement={{
                    allowed: true,
                    expired: true,
                    limit: 1,
                    used: 0,
                    remaining: 0,
                }}
            />,
        );

        expect(
            screen.getByText('website.index.entitlement_expired'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText('website.index.limit_reached'),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByText('website.index.setup_pending_title'),
        ).not.toBeInTheDocument();
    });

    it('writes the allowance in the reader’s own digits', () => {
        const entitlement = {
            allowed: true,
            expired: false,
            limit: 1,
            used: 1,
            remaining: 0,
        };
        const translations = {
            website: {
                index: { limit_reached: ':limit টি ওয়েবসাইট অনুমোদিত' },
            },
        };

        websitesPage.props = {
            locale: { current: 'bn', direction: 'ltr', available: [] },
            translations,
        };

        try {
            const { unmount } = render(
                <Websites
                    allocations={[]}
                    websites={[summary()]}
                    entitlement={entitlement}
                />,
            );

            expect(
                screen.getByText('১ টি ওয়েবসাইট অনুমোদিত'),
            ).toBeInTheDocument();

            unmount();

            websitesPage.props = {
                locale: { current: 'en', direction: 'ltr', available: [] },
                translations,
            };

            render(
                <Websites
                    allocations={[]}
                    websites={[summary()]}
                    entitlement={entitlement}
                />,
            );

            expect(
                screen.getByText('1 টি ওয়েবসাইট অনুমোদিত'),
            ).toBeInTheDocument();
        } finally {
            websitesPage.props = { translations: {} };
        }
    });

    it('says which websites have something to pay', () => {
        render(
            <Websites
                allocations={[]}
                websites={[
                    summary({
                        status: 'deposit_pending',
                        status_label: 'Deposit pending',
                        outstanding_charges: 2,
                    }),
                ]}
                entitlement={{
                    allowed: true,
                    expired: false,
                    limit: null,
                    used: 1,
                    remaining: null,
                }}
            />,
        );

        expect(screen.getByText('Deposit pending')).toBeInTheDocument();
        expect(
            screen.getByText('website.index.outstanding'),
        ).toBeInTheDocument();
    });
});

describe('a website without a package', () => {
    it('shows the days its domain and hosting have left', () => {
        render(
            <Websites
                allocations={[]}
                websites={[
                    summary({
                        time_left: {
                            domain: {
                                expires_at: '2027-10-12T10:00:00+06:00',
                                days_remaining: 365,
                            },
                            hosting: null,
                        },
                    }),
                ]}
                entitlement={{
                    allowed: true,
                    expired: false,
                    limit: 1,
                    used: 1,
                    remaining: 0,
                }}
            />,
        );

        expect(
            screen.getByText('website.allocation.days_left'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('website.allocation.no_date'),
        ).toBeInTheDocument();
    });
});
