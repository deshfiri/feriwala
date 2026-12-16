// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { WebsiteDetail } from '@/types/website';

/** The part of the page that is open, as the address names it. */
let section = '';

vi.mock('@/hooks/use-opening-path', () => ({ useOpeningPath: () => null }));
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
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                { action, method: 'post' },
                children({ errors: {}, processing: false }) as never,
            ),
        useForm: () => ({ post: vi.fn(), processing: false, errors: {} }),
        usePage: () => ({
            props: { translations: {} },
            url: `/websites/01WEBSITE?section=${section}`,
        }),
    };
});

const { default: WebsiteShow } = await import('./show');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

function website(overrides: Partial<WebsiteDetail> = {}): WebsiteDetail {
    return {
        id: '01WEBSITE',
        name: 'Nasrin Fashion',
        host: 'nasrin.feriwala.shop',
        status: 'setup_pending',
        status_label: 'Setup pending',
        is_live: false,
        connection_health: 'unknown',
        last_synced_at: null,
        outstanding_charges: 1,
        account: null,
        created_at: '2026-09-16T10:00:00+06:00',
        subdomain: 'nasrin',
        domain: null,
        requested_address: null,
        tagline: null,
        about: null,
        theme: 'classic',
        primary_color: '#111111',
        secondary_color: '#f97316',
        logo_url: null,
        banner_url: null,
        contact: { email: null, phone: null, address: null },
        charges_summary: {
            setup: money('5000.00'),
            domain: money('1500.00'),
            hosting: money('2000.00'),
            required_deposit: money('0.00'),
            minimum_balance: money('0.00'),
        },
        lifecycle: {
            activated_at: null,
            expires_at: null,
            grace_ends_at: null,
            suspended_at: null,
            suspension_reason: null,
            maintenance_message: null,
        },
        connection: {
            health: 'unknown',
            health_label: 'Not connected yet',
            api_connected_at: null,
            webhook_connected_at: null,
            last_synced_at: null,
        },
        charges: [
            {
                id: '01CHARGE',
                type: 'setup',
                type_label: 'Website setup',
                status: 'due',
                status_label: 'Due',
                amount: money('5000.00'),
                due_at: '2026-09-16T10:00:00+06:00',
                paid_at: null,
                period_start: null,
                period_end: null,
            },
        ],
        domains: [],
        hostings: [],
        history: [
            {
                id: 1,
                previous_status: null,
                new_status: 'setup_pending',
                new_status_label: 'Setup pending',
                changed_at: '2026-09-16T10:00:00+06:00',
                note: 'Your website has been requested.',
                source: null,
                reason: null,
                internal_note: null,
                changed_by: null,
            },
        ],
        ...overrides,
    };
}

const wallet = { available: money('10000.00'), currency: 'BDT' };

beforeEach(() => {
    section = '';
});

describe('a partner’s own website', () => {
    it('leads with what needs attention and what can be done', () => {
        render(
            <WebsiteShow
                website={website({ unread_messages: 2 })}
                wallet={wallet}
                can={{ pay: true, manage: true }}
                figures={{ products: 0, orders: 7, open_orders: 3, coupons: 1 }}
            />,
        );

        expect(screen.getByText('Setup pending')).toBeInTheDocument();
        expect(screen.getByText('nasrin.feriwala.shop')).toBeInTheDocument();
        expect(screen.getByText('website.home.bill_due')).toBeInTheDocument();
        expect(screen.getByText('website.home.unread')).toBeInTheDocument();
        expect(screen.getByText('7')).toBeInTheDocument();

        // Nothing is set up yet, so each step has its button.
        expect(
            screen.getAllByRole('link', { name: 'website.home.todo_go' }),
        ).toHaveLength(5);
        // No grid of shortcuts: the menu beside the page leads everywhere.
        expect(screen.queryByText('website.home.tasks')).toBeNull();
    });

    it('lists its bills, and its history, each on their own part', () => {
        section = 'billing';
        const { unmount } = render(
            <WebsiteShow
                website={website()}
                wallet={wallet}
                can={{ pay: true, manage: true }}
            />,
        );

        expect(screen.getByText('Website setup')).toBeInTheDocument();
        expect(screen.getByText('৳5000.00')).toBeInTheDocument();
        expect(screen.queryByText('website.home.tasks')).toBeNull();
        unmount();

        section = 'status';
        render(
            <WebsiteShow
                website={website()}
                wallet={wallet}
                can={{ pay: true, manage: true }}
            />,
        );

        // Once as the status, once in the history.
        expect(screen.getAllByText('Setup pending')).toHaveLength(2);
    });

    it('shows somebody who may not change the shop no way to change it', () => {
        render(
            <WebsiteShow
                website={website()}
                wallet={wallet}
                can={{ pay: false, manage: false }}
            />,
        );

        expect(screen.queryByText('website.home.tasks')).toBeNull();
        expect(screen.queryByText('website.home.ready')).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'website.menu.products' }),
        ).toBeNull();
    });

    it('offers to pay an outstanding charge, and nothing to somebody who may not', () => {
        section = 'billing';

        const { unmount } = render(
            <WebsiteShow
                website={website()}
                wallet={wallet}
                can={{ pay: true, manage: false }}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'website.show.pay' }),
        ).toBeInTheDocument();

        unmount();

        render(
            <WebsiteShow
                website={website()}
                wallet={wallet}
                can={{ pay: false, manage: false }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'website.show.pay' }),
        ).not.toBeInTheDocument();
    });

    it('shows a suspended shop the reason it is down', () => {
        render(
            <WebsiteShow
                website={website({
                    status: 'suspended',
                    status_label: 'Suspended',
                    lifecycle: {
                        activated_at: null,
                        expires_at: null,
                        grace_ends_at: null,
                        suspended_at: '2026-09-16T10:00:00+06:00',
                        suspension_reason: 'Contact support to restore it.',
                        maintenance_message: null,
                    },
                })}
                wallet={wallet}
                can={{ pay: true, manage: true }}
            />,
        );

        expect(
            screen.getByText('Contact support to restore it.'),
        ).toBeInTheDocument();
    });

    it('turns maintenance on for a live shop and off again for one under it', () => {
        section = 'status';

        const { unmount } = render(
            <WebsiteShow
                website={website({ status: 'active', status_label: 'Active' })}
                wallet={wallet}
                can={{ pay: true, manage: true }}
            />,
        );

        expect(
            screen.getByRole('button', { name: 'website.show.maintenance_on' }),
        ).toBeInTheDocument();

        unmount();

        render(
            <WebsiteShow
                website={website({
                    status: 'maintenance',
                    status_label: 'Maintenance',
                })}
                wallet={wallet}
                can={{ pay: true, manage: true }}
            />,
        );

        expect(
            screen.getByRole('button', {
                name: 'website.show.maintenance_off',
            }),
        ).toBeInTheDocument();
    });

    it('shows only how long the domain and hosting have left, and no way to renew them', () => {
        section = 'billing';

        render(
            <WebsiteShow
                website={website({ charges: [] })}
                wallet={wallet}
                can={{ pay: true, manage: true }}
                time_left={{
                    domain: {
                        expires_at: '2027-09-01T00:00:00+06:00',
                        days_remaining: 350,
                    },
                    hosting: null,
                }}
            />,
        );

        expect(
            screen.getByText('website.allocation.days_left'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('website.allocation.renew_by'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('website.allocation.no_date'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /renew/ })).toBeNull();
        // Nothing owed: no bills either.
        expect(screen.queryByText('website.show.charges')).toBeNull();
    });
});
