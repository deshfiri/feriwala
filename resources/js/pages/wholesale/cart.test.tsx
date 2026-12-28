// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { CartSummary } from '@/types/wholesale';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        // Keeps what a Button drawn as this link gives it (data-slot, data-tall).
        Link: ({
            children,
            href: _href,
            ...rest
        }: {
            children?: unknown;
            href?: unknown;
        }) => createElement('a', { ...rest, href: '#' }, children as never),
        Form: ({
            action,
            children,
        }: {
            action: string;
            children: (state: { processing: boolean }) => unknown;
        }) =>
            createElement(
                'form',
                { action, method: 'post' },
                children({ processing: false }) as never,
            ),
        useForm: () => ({
            errors: {},
            processing: false,
            transform: vi.fn(),
            submit: vi.fn(),
        }),
        usePage: () => ({
            props: {
                translations: {
                    platform_fee: { line: 'Platform fee (:percent%)' },
                    wholesale: {
                        cart: {
                            remove: 'Remove :name',
                            remove_confirm: 'Remove',
                        },
                    },
                },
            },
        }),
    };
});

const { ConfirmProvider } =
    await import('@/components/confirm/confirm-provider');
const { default: WholesaleCart } = await import('./cart');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const name =
    'V&G Professional Hair Straightener | Electric Ceramic Flat Iron for Women';

const cart: CartSummary = {
    lines: [
        {
            id: '01LINE',
            product: {
                slug: 'hair-straightener',
                name,
                sku: 'VG-1',
                image: null,
            },
            variant: null,
            quantity: 5,
            min_order_quantity: 5,
            max_order_quantity: null,
            available: 40,
            unit_price: money('900.00'),
            base_price: money('900.00'),
            line_total: money('4500.00'),
            unit_price_seen: null,
            price_changed: false,
            problems: [],
            purchasable: true,
        },
    ],
    subtotal: money('4500.00'),
    line_count: 1,
    has_problems: false,
    has_price_changes: false,
    ready_for_checkout: true,
};

describe('the wholesale cart summary', () => {
    it('counts the products beside their label', () => {
        render(
            <ConfirmProvider>
                <WholesaleCart facility_allowed cart={cart} />
            </ConfirmProvider>,
        );

        const label = screen.getByText('wholesale.cart.lines');
        expect(label.tagName).toBe('DT');
        expect(label.nextElementSibling?.textContent).toBe('1');
    });

    it('shows the total of a line below its minimum, as the subtotal counts it', () => {
        render(
            <ConfirmProvider>
                <WholesaleCart
                    facility_allowed
                    cart={{
                        ...cart,
                        lines: [
                            {
                                ...cart.lines[0],
                                quantity: 2,
                                line_total: money('1800.00'),
                                problems: ['below_minimum'],
                                purchasable: false,
                            },
                        ],
                        subtotal: money('1800.00'),
                        has_problems: true,
                        ready_for_checkout: false,
                    }}
                />
            </ConfirmProvider>,
        );

        // Once on the line and once as the subtotal.
        expect(screen.getAllByText('৳1800.00')).toHaveLength(2);
    });

    it('lists the Platform fee between the subtotal and what both come to (D140)', () => {
        render(
            <ConfirmProvider>
                <WholesaleCart
                    facility_allowed
                    cart={{
                        ...cart,
                        platform_fee: {
                            percent: '1.5',
                            amount: money('67.50'),
                        },
                        total_so_far: money('4567.50'),
                    }}
                />
            </ConfirmProvider>,
        );

        const rows = Array.from(
            screen
                .getByText('wholesale.cart.lines')
                .closest('dl')!
                .querySelectorAll('dt'),
        ).map((term) => [
            term.textContent,
            term.nextElementSibling?.textContent,
        ]);

        expect(rows).toEqual([
            ['wholesale.cart.lines', '1'],
            ['wholesale.cart.subtotal', '৳4500.00'],
            ['Platform fee (1.5%)', '৳67.50'],
            ['wholesale.cart.total_so_far', '৳4567.50'],
        ]);
    });

    it('shows the subtotal alone while there is no Platform fee', () => {
        render(
            <ConfirmProvider>
                <WholesaleCart
                    facility_allowed
                    cart={{
                        ...cart,
                        platform_fee: null,
                        total_so_far: money('4500.00'),
                    }}
                />
            </ConfirmProvider>,
        );

        expect(screen.getByText('wholesale.cart.subtotal')).toBeInTheDocument();
        expect(screen.queryByText(/Platform fee/)).not.toBeInTheDocument();
        expect(
            screen.queryByText('wholesale.cart.total_so_far'),
        ).not.toBeInTheDocument();
    });

    it.each([
        ['ready', true],
        ['not ready', false],
    ])(
        'stands the checkout button as tall as Buy now when %s',
        (_state, ready) => {
            render(
                <ConfirmProvider>
                    <WholesaleCart
                        facility_allowed
                        cart={{ ...cart, ready_for_checkout: ready }}
                    />
                </ConfirmProvider>,
            );

            const button = screen
                .getByText('wholesale.cart.checkout')
                .closest('[data-slot="button"]');
            expect(button?.hasAttribute('data-tall')).toBe(true);
        },
    );
});

describe('removing a product from the wholesale cart', () => {
    it('asks with a short "Remove", not the product name', async () => {
        const submitted = vi.fn((event: Event) => event.preventDefault());
        document.addEventListener('submit', submitted);

        render(
            <ConfirmProvider>
                <WholesaleCart facility_allowed cart={cart} />
            </ConfirmProvider>,
        );

        // The icon button still names the product for a screen reader.
        fireEvent.click(screen.getByRole('button', { name: `Remove ${name}` }));

        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.queryByText(/Hair Straightener/)).toBeNull();
        expect(submitted).not.toHaveBeenCalled();

        fireEvent.click(dialog.getByRole('button', { name: 'Remove' }));

        await vi.waitFor(() => expect(submitted).toHaveBeenCalledTimes(1));
        document.removeEventListener('submit', submitted);
    });
});
