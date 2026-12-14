// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { MyProductCard } from './my-products';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { post, put: vi.fn(), get: vi.fn(), reload: vi.fn() },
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
        usePage: () => ({ props: { translations: {} }, url: '/my-products' }),
    };
});

vi.mock('@/hooks/use-table-query', () => ({
    useTableQuery: () => ({
        search: '',
        setSearch: vi.fn(),
        setFilter: vi.fn(),
        goToPage: vi.fn(),
    }),
}));

const { default: MyProducts } = await import('./my-products');

const byTest = (name: string) => {
    const found = document.querySelector(`[data-test="${name}"]`);

    if (!found) {
        throw new Error(`No [data-test="${name}"]`);
    }

    return found as HTMLElement;
};
const maybeTest = (name: string) =>
    document.querySelector(`[data-test="${name}"]`);

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

function card(overrides: Partial<MyProductCard> = {}): MyProductCard {
    return {
        id: '01PRODUCT',
        slug: 'cotton-panjabi',
        name: 'Cotton panjabi',
        bpc: 'FW-PJ',
        image: null,
        min_order_quantity: 2,
        price_paid: money('1500.00'),
        units: [
            {
                bpc: 'FW-PJ',
                variant: null,
                variant_sku: null,
                price_paid: money('1500.00'),
                bought: 25,
                available: 18,
                reserved: 3,
                on_the_way: 4,
                sold: 0,
                back: 0,
            },
        ],
        totals: {
            bought: 25,
            available: 18,
            reserved: 3,
            on_the_way: 4,
            sold: 0,
            back: 0,
        },
        can_sell: true,
        can_buy_more: true,
        storefronts: [],
        ...overrides,
    };
}

function page(products: MyProductCard[]) {
    return {
        data: products,
        current_page: 1,
        last_page: 1,
        per_page: 12,
        total: products.length,
        from: products.length ? 1 : null,
        to: products.length,
        links: [],
    } as never;
}

describe('My Products', () => {
    it('shows what the Partner owns, with no warehouse named', () => {
        render(
            <MyProducts products={page([card()])} filters={{ search: '' }} />,
        );

        expect(byTest('figure-bought')).toHaveTextContent('25');
        expect(byTest('figure-available')).toHaveTextContent('18');
        expect(byTest('figure-on_the_way')).toHaveTextContent('4');
        expect(screen.queryByText(/warehouse/i)).not.toBeInTheDocument();
    });

    it('buys more kept at Banij Warehouse, from the smallest quantity allowed', () => {
        render(
            <MyProducts products={page([card()])} filters={{ search: '' }} />,
        );

        fireEvent.click(byTest('buy-more'));
        fireEvent.click(byTest('buy-more-continue'));

        expect(post).toHaveBeenCalledWith(
            expect.stringContaining('/wholesale/cart/items'),
            expect.objectContaining({
                product: 'cotton-panjabi',
                quantity: '2',
                destination: 'warehouse',
                order_now: true,
            }),
            expect.anything(),
        );
    });

    it('says why a product no longer on offer cannot be sold or bought again', () => {
        render(
            <MyProducts
                products={page([
                    card({ can_sell: false, can_buy_more: false }),
                ])}
                filters={{ search: '' }}
            />,
        );

        expect(
            screen.getByText('partner_products.my_products.not_on_offer'),
        ).toBeInTheDocument();
        expect(maybeTest('buy-more')).not.toBeInTheDocument();
    });
});
