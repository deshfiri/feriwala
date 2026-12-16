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
                sent_to_you: 0,
            },
        ],
        totals: {
            bought: 25,
            available: 18,
            reserved: 3,
            on_the_way: 4,
            sold: 0,
            back: 0,
            sent_to_you: 0,
        },
        can_sell: true,
        can_buy_more: true,
        storefronts: [],
        ...overrides,
    };
}

const send = {
    addresses: [
        {
            id: '01ADDRESS',
            is_default: true,
            contact_name: 'Karim',
            contact_mobile: '01712345678',
            line: 'House 12',
            place: 'Dhanmondi, Dhaka',
            has_postcode: true,
            has_area: true,
        },
    ],
    payment_methods: [
        { name: 'sslcommerz', label: 'SSLCommerz' },
        { name: 'wallet', label: 'Wallet' },
    ],
};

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
            <MyProducts
                products={page([card()])}
                filters={{ search: '' }}
                send={send}
            />,
        );

        expect(byTest('figure-bought')).toHaveTextContent('25');
        expect(byTest('figure-available')).toHaveTextContent('18');
        expect(byTest('figure-on_the_way')).toHaveTextContent('4');
        expect(screen.queryByText(/warehouse/i)).not.toBeInTheDocument();
    });

    it('buys more kept at Banij Warehouse, from the smallest quantity allowed', () => {
        render(
            <MyProducts
                products={page([card()])}
                filters={{ search: '' }}
                send={send}
            />,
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
                send={send}
            />,
        );

        expect(
            screen.getByText('partner_products.my_products.not_on_offer'),
        ).toBeInTheDocument();
        expect(maybeTest('buy-more')).not.toBeInTheDocument();
    });
    it('lists each variation with its own figures', () => {
        const unit = card().units[0];

        render(
            <MyProducts
                products={page([
                    card({
                        units: [
                            {
                                ...unit,
                                bpc: 'FW-PJ-M',
                                variant: 'M',
                                variant_sku: 'FW-PJ-M',
                                available: 7,
                            },
                            {
                                ...unit,
                                bpc: 'FW-PJ-L',
                                variant: 'L',
                                variant_sku: 'FW-PJ-L',
                                available: 11,
                            },
                        ],
                    }),
                ])}
                filters={{ search: '' }}
                send={send}
            />,
        );

        const rows = byTest('my-product-variations').querySelectorAll(
            'tbody tr',
        );

        expect(rows).toHaveLength(2);
        expect(rows[0]).toHaveTextContent('FW-PJ-M');
        expect(rows[0].querySelectorAll('td')[0]).toHaveTextContent('7');
        expect(rows[1].querySelectorAll('td')[0]).toHaveTextContent('11');
    });

    it('says when a search finds nothing, and offers to clear it', () => {
        render(
            <MyProducts
                products={page([])}
                filters={{ search: 'kurta' }}
                send={send}
            />,
        );

        expect(
            screen.getByText('partner_products.my_products.no_matches'),
        ).toBeTruthy();
        expect(
            screen.getByText('partner_products.my_products.clear_search'),
        ).toBeTruthy();
        expect(
            screen.queryByText('partner_products.my_products.empty_title'),
        ).not.toBeInTheDocument();
    });
});
