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

beforeEach(() => {
    section = '';
});

describe('a partner’s own website', () => {
    it("is the store's status only: no overview and no plan (owner, 2026-12-19)", () => {
        render(
            <WebsiteShow
                website={website()}
                can={{ pay: true, manage: true }}
            />,
        );

        // The status card and the header's pill; no history, no bills, no
        // days left (2026-12-21: the status is one of four figure cards).
        expect(screen.getAllByText('Setup pending')).toHaveLength(2);
        expect(screen.queryByText('website.show.history')).toBeNull();
        expect(screen.queryByText('Website setup')).toBeNull();
        expect(screen.queryByText('website.home.todo_go')).toBeNull();
    });

    it('says since when an older store is live from its history, when the date was never kept', () => {
        const older = website();
        render(
            <WebsiteShow
                website={{
                    ...older,
                    lifecycle: { ...older.lifecycle, activated_at: null },
                    history: [
                        ...older.history,
                        {
                            ...older.history[0],
                            id: 2,
                            new_status: 'active',
                            new_status_label: 'Active',
                            changed_at: '2026-10-02T10:00:00+06:00',
                        },
                    ],
                }}
                can={{ pay: true, manage: true }}
            />,
        );

        expect(
            screen.getByText(
                new Date('2026-10-02T10:00:00+06:00').toLocaleDateString('en', {
                    dateStyle: 'medium',
                }),
            ),
        ).toBeInTheDocument();
    });

    it('shows somebody who may not change the shop no way to change it', () => {
        render(
            <WebsiteShow
                website={website()}
                can={{ pay: false, manage: false }}
            />,
        );

        expect(screen.queryByText('website.home.tasks')).toBeNull();
        expect(screen.queryByText('website.home.ready')).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'website.menu.products' }),
        ).toBeNull();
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
                can={{ pay: true, manage: true }}
            />,
        );

        expect(
            screen.getByText('Contact support to restore it.'),
        ).toBeInTheDocument();
    });

    it('keeps updates on the page for a linked store, and offers one that is waiting', () => {
        const store = {
            connected: true,
            version: '1.5.0',
            seen_at: null,
            newest: { version: '1.5.0', notes: null, released_at: null },
            update_available: false,
            auto_update: true,
            update: null,
            can_update: false,
        };
        const page = (over: Partial<typeof store>) => (
            <WebsiteShow
                website={website({ status: 'active', status_label: 'Active' })}
                store_version={{ ...store, ...over }}
                can={{ pay: true, manage: true }}
            />
        );
        const { rerender } = render(page({}));

        expect(
            screen.getByText('store_updates.partner.title'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('switch', {
                name: 'store_updates.partner.auto_title',
            }),
        ).toBeInTheDocument();
        expect(
            document.querySelector('[data-test="store-update-now"]'),
        ).toBeNull();

        rerender(
            page({
                version: '1.4.8',
                update_available: true,
                can_update: true,
            }),
        );
        expect(
            document.querySelector('[data-test="store-update-now"]'),
        ).not.toBeNull();

        rerender(page({ connected: false }));
        expect(screen.queryByText('store_updates.partner.title')).toBeNull();
    });

    it('says when the shop is under maintenance, and never offers to switch it (D94)', () => {
        section = 'status';

        const { unmount } = render(
            <WebsiteShow
                website={website({ status: 'active', status_label: 'Active' })}
                can={{ pay: true, manage: true }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: /maintenance/ }),
        ).toBeNull();
        expect(
            screen.queryByText('website.partner_status.closed_now'),
        ).toBeNull();

        unmount();

        render(
            <WebsiteShow
                website={website({
                    status: 'maintenance',
                    status_label: 'Maintenance',
                })}
                can={{ pay: true, manage: true }}
            />,
        );

        expect(
            screen.getByText('website.partner_status.closed_now'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /maintenance/ }),
        ).toBeNull();
    });
});
