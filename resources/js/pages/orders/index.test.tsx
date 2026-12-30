// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const actual =
        await vi.importActual<typeof import('@inertiajs/react')>(
            '@inertiajs/react',
        );

    return {
        ...actual,
        Head: () => null,
        Link: ({
            href,
            ...props
        }: Omit<ComponentProps<'a'>, 'href'> & {
            href: string | { url: string };
        }) => (
            <a {...props} href={typeof href === 'string' ? href : href.url} />
        ),
        router: { on: () => () => {}, get: vi.fn() },
        usePage: () => ({ props: { translations: {} }, url: '/orders' }),
    };
});

const { default: OrdersIndex } = await import('./index');

const show = (sells: boolean) =>
    render(
        <OrdersIndex
            orders={
                {
                    data: [],
                    current_page: 1,
                    last_page: 1,
                    per_page: 25,
                    total: 0,
                    from: null,
                    to: null,
                    links: [],
                } as unknown as ComponentProps<typeof OrdersIndex>['orders']
            }
            filters={{
                search: null,
                source: null,
                store: null,
                status: null,
                payment: null,
                from: null,
                to: null,
                sort: 'placed_at',
                direction: 'desc',
                section: sells ? null : 'wholesale',
            }}
            sells_to_customers={sells}
            section_counts={{ all: 0, store: 0, wholesale: 0 }}
            tabs={[{ value: 'all', kind: 'all' }]}
            counts={{ all: 0 }}
            options={{
                sources: ['website', 'wholesale', 'external'].map((value) => ({
                    value,
                    label: value,
                })),
                stores: [],
                statuses: [],
                payments: [],
            }}
            creatable_storefronts={[]}
            create_urls={{
                create: '/orders/storefront/create',
                wholesale: '/products',
            }}
        />,
    );

describe('all orders', () => {
    it('offers a business that only buys at wholesale nothing of storefronts', () => {
        const { container } = show(false);

        expect(
            container.querySelector('[data-test="buy-wholesale"]'),
        ).toBeTruthy();
        expect(
            container.querySelector('[data-test="new-store-order"]'),
        ).toBeNull();
        expect(
            container.querySelector('[data-test^="order-section-"]'),
        ).toBeNull();
        expect(
            screen.queryByLabelText('orders.unified.columns.source'),
        ).toBeNull();
        expect(screen.queryByText('orders.unified.empty_help')).toBeNull();
        expect(
            screen.getAllByText('orders.unified.empty_wholesale_help').length,
        ).toBeGreaterThan(0);
    });

    it('offers a business that sells both kinds of order', () => {
        const { container } = show(true);

        expect(
            container.querySelector('[data-test="new-store-order"]'),
        ).toBeTruthy();
        expect(
            container.querySelectorAll('[data-test^="order-section-"]'),
        ).toHaveLength(3);
    });
});
