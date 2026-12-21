// @vitest-environment jsdom

import {
    act,
    configure,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { openCards } from '@/test/open-cards';
import type { WebsiteDetail, WebsiteSummary } from '@/types/website';

configure({ testIdAttribute: 'data-test' });

const setLayoutProps = vi.fn();
const routerPost = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    const { fakeUseForm } = await import('@/test/fake-use-form');

    return {
        useForm: fakeUseForm,
        Head: () => null,
        setLayoutProps: (props: unknown) => setLayoutProps(props),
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
            reload: vi.fn(),
            get: vi.fn(),
            post: (...args: unknown[]) => routerPost(...args),
            visit: vi.fn(),
            on: vi.fn(() => () => {}),
        },
        usePage: () => ({
            props: { translations: {} },
            url: '/admin/websites/01WEBSITE/products',
        }),
    };
});

const { default: WebsiteSettings } = await import('./settings');
const { default: WebsiteProducts } = await import('./products');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const summary: WebsiteSummary = {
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
};

const detail: WebsiteDetail = {
    ...summary,
    subdomain: 'nasrin',
    domain: null,
    requested_address: null,
    tagline: 'Everyday cotton',
    about: null,
    theme: 'classic',
    primary_color: '#111111',
    secondary_color: '#f97316',
    logo_url: null,
    banner_url: null,
    contact: { email: 'hello@nasrin.example', phone: null, address: null },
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
};

const paginator = {
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 20,
    from: null,
    to: null,
    total: 0,
};

const productProps = {
    website: summary,
    selections: paginator,
    filters: { search: null, status: null, category: null },
    statuses: [],
    publishing: { limit: 5, used: 0, remaining: 5 },
};

const candidate = {
    id: '01PRODUCT',
    name: 'Cotton panjabi',
    sku: 'FW-1043',
    image: null,
    selected: false,
};

const formActions = (container: HTMLElement) =>
    [...container.querySelectorAll('form')].map((form) =>
        form.getAttribute('action'),
    );

beforeEach(() => {
    setLayoutProps.mockClear();
    routerPost.mockReset();
});

describe('a platform administrator editing a partner’s storefront', () => {
    it('saves settings through the admin routes and never a partner’s', () => {
        const { container } = render(
            <WebsiteSettings
                scope="admin"
                website={detail}
                themes={[{ value: 'classic', label: 'Classic' }]}
                image_limits={{ max_bytes: 1024, accepted: ['image/png'] }}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        openCards();

        const actions = formActions(container);

        expect(actions.length).toBeGreaterThan(0);
        expect(
            actions.every((action) =>
                action?.startsWith('/admin/websites/01WEBSITE/settings'),
            ),
        ).toBe(true);
        expect(
            screen
                .getAllByRole('link')
                .some(
                    (link) =>
                        link.getAttribute('href') ===
                        '/admin/websites/01WEBSITE/integration',
                ),
        ).toBe(true);
        expect(setLayoutProps).toHaveBeenCalledWith({
            breadcrumbs: [
                { title: 'nav.partner_websites', href: expect.anything() },
            ],
        });
    });

    it('keeps the partner’s own settings on the partner’s routes', () => {
        const { container } = render(
            <WebsiteSettings
                website={detail}
                themes={[{ value: 'classic', label: 'Classic' }]}
                image_limits={{ max_bytes: 1024, accepted: ['image/png'] }}
                sms_verification={{
                    enabled: true,
                    locked: false,
                    effective: true,
                }}
            />,
        );

        expect(
            formActions(container).every((action) =>
                action?.startsWith('/websites/01WEBSITE/settings'),
            ),
        ).toBe(true);
        expect(setLayoutProps).not.toHaveBeenCalled();
    });
});

describe('adding products to a partner’s storefront', () => {
    const listed = vi.fn();

    const openPanel = async (pages: unknown[]) => {
        listed.mockReset();
        pages.forEach((body) =>
            listed.mockResolvedValueOnce({ ok: true, json: async () => body }),
        );
        vi.stubGlobal('fetch', listed);
        render(<WebsiteProducts {...productProps} scope="admin" />);
        fireEvent.click(screen.getAllByTestId('add-product')[0]);
        await waitFor(() => expect(listed).toHaveBeenCalled());
    };

    afterEach(() => vi.unstubAllGlobals());

    it('opens a panel already listing products, and adds one with the panel left open', async () => {
        await openPanel([{ data: [candidate], has_more: false }]);

        expect(await screen.findByText('Cotton panjabi')).toBeInTheDocument();
        expect(listed.mock.calls[0][0]).toBe(
            '/admin/websites/01WEBSITE/products/available?q=&page=1',
        );
        // The partner's own catalogue pages are theirs; staff use the panel.
        expect(screen.queryByText('website.products.choose')).toBeNull();

        fireEvent.click(screen.getByTestId('picker-add'));

        const [url, data, options] = routerPost.mock.calls[0] as [
            string,
            unknown,
            { onSuccess: () => void },
        ];

        expect(url).toBe('/admin/websites/01WEBSITE/products');
        expect(data).toEqual({ product: '01PRODUCT' });

        act(() => options.onSuccess());

        expect(screen.getByText('website.products.picker_added')).toBeVisible();
        expect(screen.queryByTestId('picker-add')).toBeNull();
    });

    it('tells the next page what was added, so it follows on from this one', async () => {
        await openPanel([
            { data: [candidate], has_more: true },
            {
                data: [{ ...candidate, id: '02PRODUCT', name: 'Silk saree' }],
                has_more: false,
            },
        ]);
        fireEvent.click(await screen.findByTestId('picker-add'));
        act(() =>
            (
                routerPost.mock.calls[0][2] as { onSuccess: () => void }
            ).onSuccess(),
        );
        fireEvent.click(screen.getByText('content_library.picker.load_more'));

        expect(await screen.findByText('Silk saree')).toBeInTheDocument();
        expect(screen.getByText('Cotton panjabi')).toBeInTheDocument();
        expect(decodeURIComponent(listed.mock.calls[1][0] as string)).toBe(
            '/admin/websites/01WEBSITE/products/available?q=&page=2&added[]=01PRODUCT',
        );
    });

    it('shows a refusal on the product it is about', async () => {
        await openPanel([{ data: [candidate], has_more: false }]);
        fireEvent.click(await screen.findByTestId('picker-add'));
        act(() =>
            (
                routerPost.mock.calls[0][2] as {
                    onError: (errors: Record<string, string>) => void;
                }
            ).onError({ product: 'The publish limit is reached.' }),
        );

        expect(
            screen.getByText('The publish limit is reached.'),
        ).toBeInTheDocument();
    });

    it('says so when nothing the partner can sell matches', async () => {
        await openPanel([{ data: [], has_more: false }]);

        expect(await screen.findByTestId('picker-none')).toBeInTheDocument();
    });

    it('shows the partner their own catalogue link and no picker', () => {
        const { container } = render(<WebsiteProducts {...productProps} />);

        expect(container.querySelector('[data-test="add-product"]')).toBeNull();
        expect(
            screen.getAllByText('website.products.choose').length,
        ).toBeGreaterThan(0);
    });
});
