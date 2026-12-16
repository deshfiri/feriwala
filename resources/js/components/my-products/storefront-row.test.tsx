// @vitest-environment jsdom

import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { PartnerOwnership } from '@/types';

const put = vi.hoisted(() => vi.fn());
const destroy = vi.hoisted(() => vi.fn());
const answer = vi.hoisted(() => ({ yes: true }));

vi.mock('@inertiajs/react', () => ({
    router: { put, delete: destroy },
    usePage: () => ({ props: { translations: {} } }),
}));

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => vi.fn(async () => answer.yes),
}));

const { default: StorefrontRow } = await import('./storefront-row');

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

afterEach(() => cleanup());
beforeEach(() => {
    put.mockReset();
    destroy.mockReset();
    answer.yes = true;
});

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

type Shop = PartnerOwnership['storefronts'][number];

const shop = (overrides: Partial<Shop> = {}): Shop => ({
    id: 'shop-1',
    name: 'Rahim Fashion',
    state: 'published',
    selection: 'selection-1',
    price: money('1500.00'),
    terms: {
        allows_user_pricing: true,
        minimum: money('1200.00'),
        maximum: money('1800.00'),
        suggested: money('1490.00'),
    },
    ...overrides,
});

const byTest = (name: string) =>
    document.querySelector(`[data-test="${name}"]`) as HTMLElement | null;

const renderRow = (value: Shop) =>
    render(
        <ul>
            <StorefrontRow shop={value} slug="cotton-panjabi" />
        </ul>,
    );

describe('a storefront of a product on My Products', () => {
    it('shows the selling price as text, with nothing to type into until Edit price', () => {
        renderRow(shop());

        expect(byTest('selling-price')).toHaveTextContent('৳1500.00');
        expect(document.querySelector('input')).toBeNull();
        expect(byTest('edit-price')).not.toBeNull();
    });

    it('saves a new price only after Edit price, the price, and Save', () => {
        renderRow(shop());

        fireEvent.click(byTest('edit-price')!);

        const field = screen.getByLabelText(
            'partner_products.ownership.your_price',
        ) as HTMLInputElement;

        expect(field.value).toBe('1500.00');
        expect(
            screen.getByText(/partner_products\.ownership\.range/),
        ).toBeTruthy();

        fireEvent.change(field, { target: { value: '1650.00' } });
        fireEvent.click(byTest('price-dialog-save')!);

        expect(put).toHaveBeenCalledWith(
            expect.stringContaining(
                '/my-products/cotton-panjabi/websites/shop-1',
            ),
            { published: true, price: '1650.00' },
            expect.anything(),
        );
    });

    it('asks for the price before putting a product on sale, starting from the suggested one', () => {
        renderRow(
            shop({ state: 'not_selected', selection: null, price: null }),
        );

        expect(byTest('selling-price')).toHaveTextContent(
            'partner_products.ownership.suggested',
        );
        expect(byTest('edit-price')).toBeNull();

        fireEvent.click(byTest('put-on-sale')!);

        expect(put).not.toHaveBeenCalled();
        expect(
            (
                screen.getByLabelText(
                    'partner_products.ownership.your_price',
                ) as HTMLInputElement
            ).value,
        ).toBe('1490.00');

        fireEvent.click(byTest('price-dialog-save')!);

        expect(put).toHaveBeenCalledWith(
            expect.any(String),
            { published: true, price: '1490.00' },
            expect.anything(),
        );
    });

    it('puts it on sale straight away when Banij sets the price', () => {
        renderRow(
            shop({
                state: 'selected',
                price: null,
                terms: {
                    allows_user_pricing: false,
                    minimum: null,
                    maximum: null,
                    suggested: money('1490.00'),
                },
            }),
        );

        expect(byTest('selling-price')).toHaveTextContent(
            'partner_products.ownership.price_fixed',
        );

        fireEvent.click(byTest('put-on-sale')!);

        expect(put).toHaveBeenCalledWith(
            expect.any(String),
            { published: true },
            expect.anything(),
        );
    });

    it('deletes it from the storefront once it is off sale, after asking', async () => {
        renderRow(shop({ state: 'selected' }));

        fireEvent.click(byTest('delete-from-storefront')!);

        await waitFor(() =>
            expect(destroy).toHaveBeenCalledWith(
                expect.stringContaining(
                    '/websites/shop-1/products/selection-1',
                ),
                expect.anything(),
            ),
        );
        expect(put).not.toHaveBeenCalled();
    });

    it('deletes nothing when the answer is no', async () => {
        answer.yes = false;
        renderRow(shop({ state: 'selected' }));

        fireEvent.click(byTest('delete-from-storefront')!);
        await act(async () => {});

        expect(destroy).not.toHaveBeenCalled();
    });

    it('offers no delete while it is on sale, or where it was never chosen', () => {
        renderRow(shop());
        expect(byTest('delete-from-storefront')).toBeNull();
        cleanup();

        renderRow(
            shop({ state: 'not_selected', selection: null, price: null }),
        );
        expect(byTest('delete-from-storefront')).toBeNull();
    });
});
