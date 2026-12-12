// @vitest-environment jsdom

import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { PartnerProductCard } from '@/types/catalog';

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
        router: { put: vi.fn(), get: vi.fn() },
        usePage: () => ({ props: { translations: {} } }),
    };
});

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key, locale: 'en' }),
}));

vi.mock('@/hooks/use-confirm', () => ({ useConfirm: () => vi.fn() }));

const { MyProductRow } = await import('./products');

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

afterEach(() => cleanup());

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const product: PartnerProductCard = {
    slug: 'cotton-panjabi',
    name: 'Cotton Panjabi — Navy',
    bpc: 'DEMO-PANJABI',
    sku: 'DEMO-PANJABI',
    category: "Men's Fashion",
    brand: null,
    is_featured: false,
    purchased: true,
    variant_count: 0,
    package_scope: 'all',
    image: null,
    modes: { wholesale: true, partner_selling: true },
    wholesale: {
        price: money('950.00'),
        min_order_quantity: 1,
        max_order_quantity: null,
        in_stock: true,
        tiers: [],
    },
    partner_selling: {
        suggested_selling_price: money('1490.00'),
        minimum_selling_price: null,
        maximum_selling_price: null,
    },
};

describe('a product on My Products', () => {
    it('shows how many units are where, and the way to buy it again', () => {
        render(
            <MyProductRow
                product={product}
                ownership={{
                    units: [],
                    totals: {
                        purchased: 25,
                        available: 18,
                        reserved: 2,
                        sold: 5,
                        unavailable: 0,
                    },
                    storefronts: [],
                }}
            />,
        );

        const figure = (key: string) =>
            document.querySelector(`[data-test="ownership-${key}"]`)
                ?.textContent;

        expect(figure('available')).toBe('18');
        expect(figure('reserved')).toBe('2');
        expect(figure('sold')).toBe('5');
        expect(figure('purchased')).toBe('25');
        expect(
            screen.getByText('partner_products.actions.reorder'),
        ).toBeTruthy();
        expect(
            screen.getByText('partner_products.ownership.no_storefront'),
        ).toBeTruthy();
    });
});
