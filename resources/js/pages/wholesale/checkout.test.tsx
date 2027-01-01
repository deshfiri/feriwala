// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { CheckoutSummary } from '@/types/wholesale';

const put = vi.hoisted(() => vi.fn());
const page = vi.hoisted(() => ({ errors: {} as Record<string, string> }));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { put },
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
        usePage: () => ({
            props: {
                errors: page.errors,
                translations: {
                    platform_fee: { line: 'Platform fee (:percent%)' },
                },
            },
        }),
    };
});

const { default: WholesaleCheckout } = await import('./checkout');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const address = {
    contact_name: 'Karim Uddin',
    contact_mobile: '01712345678',
    line_1: 'House 12, Road 5',
    line_2: null,
    area: 'Mirpur',
    city: 'Dhaka',
    district: null,
    postcode: '1216',
    country: 'BD',
};

function checkout(overrides: Partial<CheckoutSummary> = {}): CheckoutSummary {
    return {
        fingerprint: 'f'.repeat(64),
        payment_methods: [{ name: 'sslcommerz', label: 'SSLCommerz' }],
        confirmation: {
            status: 'confirmed',
            payment_method: { name: 'sslcommerz', label: 'SSLCommerz' },
            confirmed_at: '2026-09-15T10:00:00+06:00',
            total: money('20000.00'),
        },
        lines: [
            {
                id: '01LINE',
                name: 'Electric kettle',
                sku: 'FW-KT',
                variant: null,
                quantity: 10,
                unit_price: money('2000.00'),
                line_total: money('20000.00'),
            },
        ],
        subtotal: money('20000.00'),
        coupon: null,
        discount: money('0.00'),
        delivery: money('0.00'),
        delivery_priced: true,
        delivery_area: null,
        delivery_free: false,
        delivery_weight: null,
        delivery_problem: null,
        tax: [],
        tax_added: money('0.00'),
        total: money('20000.00'),
        addresses: { billing: address, shipping: address },
        address_book: [],
        selected_address_id: null,
        ready_to_confirm: true,
        destination: 'address',
        destinations: [
            {
                value: 'warehouse',
                label: 'Store at Banij Warehouse',
                hint: 'Kept for you in My Products.',
            },
            {
                value: 'address',
                label: 'Deliver to My Address',
                hint: 'Sent to your address.',
            },
        ],
        pending_order: null,
        resale_channels: ['own_website', 'marketplace', 'other'],
        ...overrides,
    } as CheckoutSummary;
}

/**
 * Paying for a confirmed wholesale checkout (P4-9, P4-14): the page sends the
 * summary's fingerprint and nothing priced, offers the optional resale channel,
 * and never offers a second way to pay while an order waits for its payment.
 */
describe('where the products go (2026-12-14)', () => {
    it('offers only Store at Banij Warehouse and Deliver to My Address, and saves the choice at once', () => {
        render(<WholesaleCheckout checkout={checkout()} />);

        const store = screen.getByRole('radio', {
            name: /Store at Banij Warehouse/,
        });
        const deliver = screen.getByRole('radio', {
            name: /Deliver to My Address/,
        });

        expect(
            screen.getAllByRole('radio', {
                name: /Banij Warehouse|My Address/,
            }),
        ).toHaveLength(2);
        expect(deliver).toBeChecked();
        expect(store).not.toBeChecked();

        fireEvent.click(store);

        expect(put).toHaveBeenCalledWith(
            expect.stringContaining('/wholesale/checkout/destination'),
            { destination: 'warehouse' },
            expect.anything(),
        );
    });

    it('asks only for a billing address when the products are kept at Banij Warehouse', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({ destination: 'warehouse' })}
            />,
        );

        expect(
            screen.getByText('wholesale.checkout.destination.billing_title'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText('wholesale.checkout.address.choose'),
        ).not.toBeInTheDocument();
    });
});

describe('wholesale checkout payment', () => {
    it('places the order in one step, sending the method and fingerprint and no figure', () => {
        const { container } = render(
            <WholesaleCheckout checkout={checkout({ confirmation: null })} />,
        );

        const pay = screen.getByRole('button', {
            name: /wholesale\.checkout\.place\.online/,
        });
        const form = pay.closest('form') as HTMLFormElement;

        expect(form).toHaveAttribute(
            'action',
            expect.stringContaining('/wholesale/orders'),
        );
        expect(form.querySelector('input[name="fingerprint"]')).toHaveAttribute(
            'value',
            'f'.repeat(64),
        );

        const names = Array.from(form.querySelectorAll('[name]')).map((field) =>
            field.getAttribute('name'),
        );

        expect(names).toHaveLength(2);
        expect(names).toEqual(
            expect.arrayContaining(['fingerprint', 'payment_method']),
        );
        // The note sits beside the address and is sent with this form.
        expect(screen.getByLabelText('orders.pay.note')).toHaveAttribute(
            'form',
            'wholesale-place-order',
        );
        expect(
            form.querySelector('input[name="payment_method"]'),
        ).toHaveAttribute('value', 'sslcommerz');
        // There is no separate "Confirm order summary" step any more.
        expect(
            screen.queryByRole('button', {
                name: 'wholesale.checkout.confirmation.confirm',
            }),
        ).not.toBeInTheDocument();
        expect(container.querySelector('[name="total"]')).toBeNull();
    });

    it('states one amount to pay, the whole total, with no "due now" part and no resale amount (D34)', () => {
        const { container } = render(
            <WholesaleCheckout
                checkout={checkout({ delivery: money('0.00') })}
            />,
        );

        expect(
            screen.queryByText('wholesale.checkout.due_now'),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByText('wholesale.checkout.due_now_help'),
        ).not.toBeInTheDocument();
        expect(container.querySelector('[name="resale_amount"]')).toBeNull();
        expect(
            screen.getByRole('button', {
                name: /wholesale\.checkout\.place\.online/,
            }),
        ).toBeInTheDocument();
    });

    it('lists the Platform fee last before the total, and nothing where there is none (D140)', () => {
        const { rerender } = render(
            <WholesaleCheckout
                checkout={checkout({
                    delivery: money('120.00'),
                    tax_added: money('80.00'),
                    platform_fee: { percent: '3', amount: money('600.00') },
                    total: money('20800.00'),
                })}
            />,
        );
        const rows = () =>
            Array.from(
                screen
                    .getByText('wholesale.checkout.subtotal')
                    .closest('dl')!
                    .querySelectorAll('dt'),
            ).map((term) => [
                term.textContent,
                term.nextElementSibling?.textContent,
            ]);

        expect(rows()).toEqual([
            ['wholesale.checkout.subtotal', '৳20000.00'],
            ['wholesale.checkout.delivery', '৳120.00'],
            ['wholesale.checkout.tax', '৳80.00'],
            ['Platform fee (3%)', '৳600.00'],
            ['wholesale.checkout.total', '৳20800.00'],
        ]);

        rerender(
            <WholesaleCheckout checkout={checkout({ platform_fee: null })} />,
        );

        expect(rows()).toEqual([
            ['wholesale.checkout.subtotal', '৳20000.00'],
            ['wholesale.checkout.delivery', '৳0.00'],
            ['wholesale.checkout.total', '৳20000.00'],
        ]);
    });

    it('says why the buyer is back here when the fee moved on before the order was paid (D140)', () => {
        page.errors = { platform_fee: 'The Platform fee has changed.' };
        const { unmount } = render(<WholesaleCheckout checkout={checkout()} />);

        expect(screen.getByRole('alert')).toHaveTextContent(
            'The Platform fee has changed.',
        );
        // The way to order again is right there.
        expect(
            screen.getByRole('button', {
                name: /wholesale\.checkout\.place\.online/,
            }),
        ).toBeEnabled();
        unmount();

        page.errors = {};
        render(<WholesaleCheckout checkout={checkout()} />);

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('asks only for an optional note, and no longer where the goods will be sold', () => {
        render(<WholesaleCheckout checkout={checkout()} />);

        expect(screen.getByLabelText('orders.pay.note')).toBeInTheDocument();
        expect(screen.queryByLabelText('orders.resale.label')).toBeNull();
        expect(
            screen.queryByRole('list', {
                name: 'wholesale.checkout.steps.label',
            }),
        ).toBeNull();
    });

    it('points to the order waiting for payment instead of offering a second way to pay', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    pending_order: {
                        id: '01ORDER',
                        reference: 'ORD-260915-TEST0001',
                    },
                })}
            />,
        );

        expect(
            screen.getByText('orders.pay.pending_title'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'orders.pay.pending_link' }),
        ).toHaveAttribute('href', expect.stringContaining('01ORDER'));
        expect(
            screen.queryByRole('button', {
                name: /wholesale\.checkout\.place/,
            }),
        ).not.toBeInTheDocument();
    });

    it('says the wallet places the order at once when the wallet is chosen', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    confirmation: null,
                    payment_methods: [
                        {
                            name: 'wallet',
                            label: 'Wallet',
                            balance: money('25000.00'),
                            sufficient: true,
                        },
                        { name: 'sslcommerz', label: 'SSLCommerz' },
                    ],
                })}
            />,
        );

        expect(
            screen.getByRole('button', {
                name: /wholesale\.checkout\.place\.wallet/,
            }),
        ).toBeInTheDocument();
    });

    it('offers no way to place the order before the address is given', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    confirmation: null,
                    ready_to_confirm: false,
                })}
            />,
        );

        expect(
            (
                screen.getByRole('button', {
                    name: /wholesale\.checkout\.place\.online/,
                }) as HTMLButtonElement
            ).disabled,
        ).toBe(true);
        expect(
            screen.getByText('wholesale.checkout.place.needs_address'),
        ).toBeInTheDocument();
    });
});

describe('the delivery charge (D160)', () => {
    /** What stands on the summary line that starts with "Delivery". */
    const deliveryLine = () =>
        screen.getByText(/^wholesale\.checkout\.delivery( \(|$)/).parentElement
            ?.textContent;

    it('names the zone, and says what the weight added', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    delivery: money('220.00'),
                    delivery_area: 'Outside Dhaka',
                    delivery_weight: {
                        grams: 5500,
                        extra_kg: 5,
                        charge: money('100.00'),
                    },
                })}
            />,
        );

        expect(deliveryLine()).toBe(
            'wholesale.checkout.delivery (Outside Dhaka)৳220.00',
        );
        expect(
            screen.getByText('store_orders.create.delivery_weight'),
        ).toBeInTheDocument();
    });

    it('says free delivery where the zone costs nothing', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    delivery_area: 'Inside Dhaka',
                    delivery_free: true,
                })}
            />,
        );

        expect(deliveryLine()).toBe(
            'wholesale.checkout.delivery (Inside Dhaka)delivery_charges.free',
        );
    });

    it('never shows ৳0 before there is an address to price', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    delivery_priced: false,
                    ready_to_confirm: false,
                })}
            />,
        );

        expect(deliveryLine()).toBe(
            'wholesale.checkout.deliverywholesale.checkout.delivery_needs_address',
        );
    });

    it('says why delivery has no price, instead of asking for an address already given', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    delivery_priced: false,
                    delivery_problem: 'No charge for this area yet.',
                    ready_to_confirm: false,
                })}
            />,
        );

        expect(deliveryLine()).toBe(
            'wholesale.checkout.deliverydelivery_charges.not_set',
        );
        expect(screen.getByRole('alert')).toHaveTextContent(
            'No charge for this area yet.',
        );
        expect(
            screen.queryByText('wholesale.checkout.place.needs_address'),
        ).not.toBeInTheDocument();
    });
});

describe('wholesale checkout after the order changed', () => {
    it('lets an order whose earlier confirmation no longer stands be placed with the new summary', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    confirmation: {
                        status: 'stale',
                        payment_method: {
                            name: 'sslcommerz',
                            label: 'SSLCommerz',
                        },
                        confirmed_at: '2026-09-15T10:00:00+06:00',
                        total: money('18000.00'),
                    },
                })}
            />,
        );

        const pay = screen.getByRole('button', {
            name: /wholesale\.checkout\.place\.online/,
        });

        // The summary on the page now, never the one confirmed earlier.
        expect(
            pay.closest('form')?.querySelector('input[name="fingerprint"]'),
        ).toHaveAttribute('value', 'f'.repeat(64));
        expect(screen.queryByText('৳18000.00')).not.toBeInTheDocument();
    });
});

/**
 * Where the order goes: a saved address, or a new one added from checkout with
 * the address book's own form. Only the chosen address's identifier is sent.
 */
describe('wholesale checkout delivery address', () => {
    const saved = [
        {
            id: '01HOME',
            is_default: true,
            contact_name: 'Karim Uddin',
            contact_mobile: '01712345678',
            line: 'House 12, Road 5',
            place: 'Mirpur, Dhaka, 1216',
            has_postcode: true,
        },
        {
            id: '01SHOP',
            is_default: false,
            contact_name: 'Karim Store',
            contact_mobile: '01812345678',
            line: 'Shop 4, Market Road',
            place: 'Uttara, Dhaka',
            has_postcode: false,
        },
    ];
    const newAddress = {
        can_create: true,
        types: ['home'],
        dialling_codes: [],
    };
    const byTest = (id: string) =>
        Array.from(document.querySelectorAll(`[data-test="${id}"]`));

    it('lists saved addresses as cards, marking the one in use, and sends only its identifier', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    address_book: saved,
                    selected_address_id: '01HOME',
                    new_address: newAddress,
                })}
            />,
        );

        expect(byTest('checkout-address')).toHaveLength(2);
        expect(
            screen.getByText('wholesale.checkout.address.in_use'),
        ).toBeInTheDocument();
        expect(
            screen.getByText('wholesale.checkout.address.postcode_missing'),
        ).toBeInTheDocument();

        // No "Use this address" button: choosing an address puts it in use.
        expect(byTest('use-address')).toHaveLength(0);

        fireEvent.click(screen.getByText('Karim Store'));

        expect(put).toHaveBeenCalledWith(
            expect.stringContaining('/wholesale/checkout/address'),
            { address: '01SHOP' },
            expect.anything(),
        );
    });

    it('marks none as chosen while none is in use, so any of them can be picked', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    address_book: saved,
                    selected_address_id: null,
                    new_address: newAddress,
                })}
            />,
        );

        expect(
            document.querySelectorAll(
                '[data-test="checkout-address"] input:checked, input[data-test="checkout-address"]:checked',
            ),
        ).toHaveLength(0);
    });

    it('opens on adding a new address when none is saved', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    address_book: [],
                    new_address: newAddress,
                })}
            />,
        );

        expect(byTest('add-checkout-address')).toHaveLength(1);
        expect(byTest('checkout-address')).toHaveLength(0);
    });

    it('tells a person who may not add addresses whom to ask', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    address_book: [],
                    new_address: { ...newAddress, can_create: false },
                })}
            />,
        );

        expect(byTest('add-checkout-address')).toHaveLength(0);
        expect(
            screen.getByText('wholesale.checkout.address.no_permission'),
        ).toBeInTheDocument();
    });
});

describe('wholesale checkout wallet', () => {
    it('shows the wallet with its icon among the ways to pay', () => {
        render(
            <WholesaleCheckout
                checkout={checkout({
                    confirmation: null,
                    payment_methods: [
                        { name: 'sslcommerz', label: 'SSLCommerz' },
                        {
                            name: 'wallet',
                            label: 'Wallet',
                            balance: money('50000.00'),
                            sufficient: true,
                        },
                    ],
                })}
            />,
        );

        expect(
            document.querySelectorAll('[data-test="wallet-icon"]').length,
        ).toBeGreaterThan(0);
        expect(screen.getAllByText('Wallet').length).toBeGreaterThan(0);

        // Its balance as a figure on the row's right, label over amount, and
        // every row one height (owner 2026-12-26).
        const balance = document.querySelector(
            '[data-test="wallet-balance"]',
        ) as HTMLElement;

        expect(balance).toHaveTextContent('wallet.pay.balance');
        expect(balance).toHaveTextContent('৳50000.00');
        expect(
            [
                ...document.querySelectorAll(
                    'label:has(input[name="payment_method"])',
                ),
            ].map((row) => row.className.includes('min-h-18')),
        ).toEqual([true, true]);
    });
});

/**
 * Part from the wallet, the rest online (D138): a short wallet with money to
 * spend is a box to tick; ticked, the page shows the server's figures and sends
 * the gateway, the choice and the wallet's part as shown.
 */
describe('wholesale checkout, part from the wallet (D138)', () => {
    const short = () =>
        checkout({
            confirmation: null,
            payment_methods: [
                { name: 'sslcommerz', label: 'SSLCommerz' },
                {
                    name: 'wallet',
                    label: 'Wallet',
                    balance: money('6000.00'),
                    sufficient: false,
                },
            ],
            wallet_part: {
                balance: money('6000.00'),
                wallet: money('6000.00'),
                online: money('14000.00'),
            },
        });

    it('offers the short wallet as a box to tick, not a greyed-out choice', () => {
        render(<WholesaleCheckout checkout={short()} />);

        const tick = document.querySelector(
            'input[name="pay_part_from_wallet"]',
        ) as HTMLInputElement;

        expect(tick).toHaveAttribute('type', 'checkbox');
        expect(tick).not.toBeDisabled();
        expect(tick).not.toBeChecked();
        expect(screen.getByText('wallet.pay.part')).toBeInTheDocument();
        expect(screen.queryByText('wallet.pay.short')).toBeNull();
        // The breakdown gives the balance: the row shows only its own line.
        expect(
            document.querySelector('[data-test="wallet-balance"]'),
        ).toBeNull();
        expect(document.querySelector('[data-test="wallet-part"]')).toBeNull();
    });

    it('shows the total, the balance, the wallet part and what is left online once ticked, and sends them as shown', () => {
        render(<WholesaleCheckout checkout={short()} />);

        fireEvent.click(
            document.querySelector(
                'input[name="pay_part_from_wallet"]',
            ) as HTMLInputElement,
        );

        const breakdown = document.querySelector(
            '[data-test="wallet-part"]',
        ) as HTMLElement;

        expect(breakdown).toHaveTextContent('wholesale.checkout.split.balance');
        expect(breakdown).toHaveTextContent('wholesale.checkout.split.wallet');
        expect(breakdown).toHaveTextContent('wholesale.checkout.split.online');
        expect(breakdown).toHaveTextContent('৳14000.00');

        const form = screen
            .getByRole('button', { name: /wholesale\.checkout\.place\.online/ })
            .closest('form') as HTMLFormElement;
        const sent = Object.fromEntries(new FormData(form).entries());

        expect(sent).toMatchObject({
            payment_method: 'sslcommerz',
            pay_part_from_wallet: '1',
            wallet_part: '6000.00',
        });
    });
});
