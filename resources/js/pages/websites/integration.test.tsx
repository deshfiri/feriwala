// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { WebsiteDetail } from '@/types/website';
import type {
    ApiCallRow,
    CredentialRow,
    DeliveryRow,
    FailureRow,
    WebhookRow,
} from './integration';

const listeners: ((event: Event) => void)[] = [];

vi.mock('@/hooks/use-opening-path', () => ({ useOpeningPath: () => null }));
vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        setLayoutProps: vi.fn(),
        // The store setup (ConnectStore) asks Banij for its keys itself.
        useHttp: (initial: Record<string, unknown> = {}) => ({
            post: vi.fn(),
            processing: false,
            errors: {},
            data: initial,
            setData: vi.fn(),
        }),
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
        router: {
            on: (_name: string, callback: (event: Event) => void) => {
                listeners.push(callback);

                return () => undefined;
            },
        },
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: WebsiteIntegration } = await import('./integration');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const website = {
    id: '01WEBSITE',
    name: 'Nasrin Fashion',
    host: 'nasrin.feriwala.shop',
    status: 'active',
    status_label: 'Active',
    is_live: true,
    connection_health: 'healthy',
    last_synced_at: null,
    outstanding_charges: 0,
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
        setup: money('0.00'),
        domain: money('0.00'),
        hosting: money('0.00'),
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
        health: 'healthy',
        health_label: 'Healthy',
        api_connected_at: null,
        webhook_connected_at: null,
        last_synced_at: null,
    },
    charges: [],
    domains: [],
    hostings: [],
    history: [],
} satisfies WebsiteDetail;

const credential = (overrides: Partial<CredentialRow> = {}): CredentialRow => ({
    id: '01CREDENTIAL',
    name: 'Production storefront',
    key_id: 'wsk_01J8Z9K3M7QX2P4R6T8V0W1Y3B',
    secret_hint: 'd265',
    scopes: ['catalog:read', 'inventory:read'],
    last_used_at: null,
    rotated_at: null,
    previous_secret_expires_at: null,
    revoked_at: null,
    revoked_reason: null,
    created_at: '2026-09-16T10:00:00+06:00',
    ...overrides,
});

const calls: ApiCallRow[] = [
    {
        request_id: '01REQUEST',
        method: 'GET',
        path: '/api/storefront/v1/products',
        status: 401,
        error_code: 'invalid_signature',
        duration_ms: 12,
        created_at: '2026-09-16T10:00:00+06:00',
    },
];

describe('connecting a storefront', () => {
    it('shows a credential by its hint, never its secret', () => {
        render(
            <WebsiteIntegration
                website={website}
                credentials={[credential()]}
                recent_calls={calls}
                api_base="https://erp.test/api/storefront/v1"
            />,
        );

        expect(
            screen.getByText(/wsk_01J8Z9K3M7QX2P4R6T8V0W1Y3B/),
        ).toBeInTheDocument();
        expect(screen.getByText(/d265/)).toBeInTheDocument();

        // The store's calls are a tab of the one activity card (2026-12-21).
        fireEvent.click(screen.getByText('website.integration.tabs.calls'));
        expect(screen.getByText(/invalid_signature/)).toBeInTheDocument();
    });

    it('leaves issuing, rotating and revoking to Banij administration', () => {
        render(
            <WebsiteIntegration
                website={website}
                credentials={[
                    credential(),
                    credential({
                        id: '01REVOKED',
                        key_id: 'wsk_01J8Z9K3M7QX2P4R6T8V0W1Y3C',
                        revoked_at: '2026-09-16T11:00:00+06:00',
                        revoked_reason: 'Leaked in a screenshot.',
                    }),
                ]}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
            />,
        );

        expect(screen.getByText('Leaked in a screenshot.')).toBeInTheDocument();

        for (const action of ['issue', 'rotate', 'revoke']) {
            expect(
                screen.queryByRole('button', {
                    name: `website.integration.${action}`,
                }),
            ).not.toBeInTheDocument();
        }

        expect(
            document.querySelector('form[action*="/credentials"]'),
        ).toBeNull();
    });

    it('does not listen for a secret in the flash at all', () => {
        listeners.length = 0;

        render(
            <WebsiteIntegration
                website={website}
                credentials={[credential()]}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
                webhook={webhook}
            />,
        );

        expect(listeners).toHaveLength(0);
    });
});

const webhook: WebhookRow = {
    url: 'https://nasrin.example.com/feriwala/webhooks',
    secret_hint: '9f3c',
    is_active: true,
    rotated_at: null,
    previous_secret_expires_at: null,
};

const failure: FailureRow = {
    id: '01FAILURE',
    event_id: '01EVENTFAILED',
    event_type: 'product.updated',
    error: 'The storefront answered 500.',
    attempts: 9,
    retry_count: 0,
    failed_at: '2026-09-16T12:00:00+06:00',
};

const delivery: DeliveryRow = {
    event_id: '01EVENTRETRY',
    event_type: 'inventory.updated',
    state: 'retrying',
    attempt: 2,
    response_status: 503,
    last_error: 'The storefront answered 503.',
    next_retry_at: '2026-09-16T12:05:00+06:00',
    delivered_at: null,
    created_at: '2026-09-16T12:00:00+06:00',
};

describe('telling a storefront what changed', () => {
    it('shows the webhook by its address and hint, with its deliveries and failures, read-only', () => {
        render(
            <WebsiteIntegration
                website={website}
                credentials={[]}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
                webhook={webhook}
                deliveries={[delivery]}
                failures={{
                    data: [failure],
                    current_page: 1,
                    last_page: 1,
                    per_page: 10,
                    from: 1,
                    to: 1,
                    total: 1,
                }}
            />,
        );

        expect(
            screen.getByText('https://nasrin.example.com/feriwala/webhooks'),
        ).toBeInTheDocument();
        expect(screen.getByText(/9f3c/)).toBeInTheDocument();
        // A failure waiting opens the card on the failed tab.
        expect(
            screen.getByText('The storefront answered 500.'),
        ).toBeInTheDocument();

        // A failure is retried by its event identifier, so the storefront
        // recognises the same event.
        const retry = screen.getByRole('button', {
            name: 'website.integration.retry',
        });
        expect(retry.closest('form')?.getAttribute('action')).toContain(
            '/deliveries/01EVENTFAILED/retry',
        );

        expect(
            screen.getByRole('button', {
                name: 'website.integration.sync_now',
            }),
        ).toBeInTheDocument();

        fireEvent.click(screen.getByText('website.integration.tabs.sent'));
        expect(
            screen.getByText('website.integration.delivery_states.retrying'),
        ).toBeInTheDocument();

        for (const action of ['webhook_save', 'rotate', 'disable']) {
            expect(
                screen.queryByRole('button', {
                    name: `website.integration.${action}`,
                }),
            ).not.toBeInTheDocument();
        }

        expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    });

    it('says when no webhook has been set, and offers no synchronisation', () => {
        render(
            <WebsiteIntegration
                website={website}
                credentials={[]}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
            />,
        );

        expect(
            screen.getByText('website.integration.no_webhook'),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', {
                name: 'website.integration.sync_now',
            }),
        ).not.toBeInTheDocument();
        // Nothing failed, so the card opens on what was sent.
        expect(
            screen.getByText('website.integration.no_deliveries'),
        ).toBeInTheDocument();
        fireEvent.click(screen.getByText('website.integration.tabs.failed'));
        expect(
            screen.getByText('website.integration.no_failures'),
        ).toBeInTheDocument();
    });
});

describe('the page for staff (D83; partners do not open it since 2026-12-21)', () => {
    const connection = {
        state: 'degraded',
        status: 'degraded',
        label: 'Degraded',
        reason: 'Updates did not arrive.',
    };

    it('says how the connection stands, and retries and synchronises through the admin routes', () => {
        const { container } = render(
            <WebsiteIntegration
                scope="admin"
                connection={connection}
                can={{ manage_integration: false }}
                website={website}
                credentials={[]}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
                webhook={webhook}
                deliveries={[delivery]}
                failures={{
                    data: [failure],
                    current_page: 1,
                    last_page: 1,
                    per_page: 10,
                    from: 1,
                    to: 1,
                    total: 1,
                }}
            />,
        );

        expect(screen.getByText('Degraded')).toBeInTheDocument();
        expect(screen.getByText('Updates did not arrive.')).toBeInTheDocument();

        const actions = [...container.querySelectorAll('form')].map((form) =>
            form.getAttribute('action'),
        );

        expect(actions).toContain('/admin/websites/01WEBSITE/sync');
        expect(actions).toContain(
            '/admin/websites/01WEBSITE/deliveries/01EVENTFAILED/retry',
        );
        expect(
            actions.every((action) => action?.startsWith('/admin/websites/')),
        ).toBe(true);
        // Only those who may change the keys are led to them.
        expect(screen.queryByText('website.connection.setup')).toBeNull();
    });

    it('says the hosting cannot be reached in place of the general reason, and beside a named problem', () => {
        const page = (state: string) => (
            <WebsiteIntegration
                scope="admin"
                connection={{ ...connection, state }}
                hosting_trouble={{
                    since: '2026-12-18T10:00:00+06:00',
                    silent: true,
                    message: 'Hello host',
                }}
                can={{ manage_integration: false }}
                website={website}
                credentials={[]}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
            />
        );
        const { rerender } = render(page('failing'));

        expect(
            screen.getByText('website.connection.hosting.title'),
        ).toBeInTheDocument();
        expect(screen.queryByText('Updates did not arrive.')).toBeNull();

        rerender(page('secret_mismatch'));
        expect(
            screen.getByText('website.connection.hosting.title'),
        ).toBeInTheDocument();
        expect(screen.getByText('Updates did not arrive.')).toBeInTheDocument();
    });

    it("puts the store's keys and setup on this one page for those who may change them", () => {
        render(
            <WebsiteIntegration
                scope="admin"
                connection={connection}
                can={{ manage_integration: true }}
                website={website}
                credentials={[]}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
                store_keys={{
                    credentials: [],
                    webhook: null,
                    scopes: [],
                    presets: [],
                    connection: {
                        erp_origin: 'https://erp.test',
                        origin_accepted: true,
                        website_id: '01WEBSITE',
                        primary_host: 'shop.test',
                    },
                }}
            />,
        );

        // No separate setup page to go to any more (owner, 2026-12-19).
        expect(screen.queryByText('website.connection.setup')).toBeNull();
        expect(
            screen.getByText('website.connect.keys_title'),
        ).toBeInTheDocument();
    });

    it('changes the status and keeps its history on this page (owner, 2026-12-21)', () => {
        const page = (administer: boolean) => (
            <WebsiteIntegration
                scope="admin"
                connection={connection}
                can={{ manage_integration: false, administer }}
                website={{
                    ...website,
                    history: [
                        {
                            id: 1,
                            previous_status: null,
                            new_status: 'active',
                            new_status_label: 'Went live',
                            changed_at: '2026-12-05T10:00:00+06:00',
                            note: null,
                            source: 'staff',
                            reason: 'The store is ready.',
                            internal_note: null,
                            changed_by: 'Rafi',
                        },
                    ],
                }}
                credentials={null}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
                transitions={[{ value: 'suspended', label: 'Suspended' }]}
            />
        );
        const { rerender } = render(page(true));

        expect(
            document.querySelector('[data-test="status-menu"]'),
        ).not.toBeNull();
        expect(screen.queryByText('The store is ready.')).toBeNull();

        fireEvent.click(screen.getByText('website.integration.tabs.history'));
        expect(screen.getByText('The store is ready.')).toBeInTheDocument();

        rerender(page(false));
        expect(document.querySelector('[data-test="status-menu"]')).toBeNull();
    });

    it("does not show the store's keys to staff who may not manage them", () => {
        render(
            <WebsiteIntegration
                scope="admin"
                connection={connection}
                can={{ manage_integration: false }}
                website={website}
                credentials={null}
                recent_calls={[]}
                api_base="https://erp.test/api/storefront/v1"
            />,
        );

        expect(
            screen.queryByText('website.integration.credentials'),
        ).toBeNull();
    });
});
