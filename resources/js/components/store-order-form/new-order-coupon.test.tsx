// @vitest-environment jsdom

import {
    configure,
    fireEvent,
    render,
    screen,
    waitFor,
} from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { NewOrderFormData } from './new-order-form';

type Sent = { coupon_code: string };
type Options = { onError?: (errors: Record<string, string>) => void };

const quotes = vi.hoisted(() => ({
    sent: [] as unknown[],
    refusal: null as string | null,
}));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key, locale: 'en' }),
}));
vi.mock('@inertiajs/react', async () => {
    const actual =
        await vi.importActual<typeof import('@inertiajs/react')>(
            '@inertiajs/react',
        );
    const money = (amount: string) => ({
        amount,
        currency: 'BDT',
        formatted: amount,
    });
    let shape: () => Sent = () => ({ coupon_code: '' });

    return {
        ...actual,
        usePage: () => ({ props: {}, url: '/orders' }),
        // Answers as Banij does: a price, or a refusal that is never thrown.
        useHttp: () => ({
            errors: {},
            processing: false,
            transform: (next: () => Sent) => {
                shape = next;
            },
            post: (_url: string, options?: Options) => {
                const body = shape();
                quotes.sent.push(body.coupon_code);

                if (body.coupon_code !== '' && quotes.refusal !== null) {
                    options?.onError?.({ coupon_code: quotes.refusal });

                    return Promise.resolve(undefined);
                }

                return Promise.resolve({
                    data: {
                        lines: [],
                        subtotal: money('100.00'),
                        discount: money(body.coupon_code ? '10.00' : '0.00'),
                        coupon: body.coupon_code
                            ? body.coupon_code.toUpperCase()
                            : null,
                        delivery: null,
                        delivery_area: null,
                        delivery_free: false,
                        delivery_weight: null,
                        tax: money('0.00'),
                        payment_fee: null,
                        total: null,
                    },
                });
            },
        }),
    };
});

configure({ testIdAttribute: 'data-test' });

const { default: NewOrderForm } = await import('./new-order-form');

const start = (withProduct: boolean): NewOrderFormData =>
    ({
        storefronts: [
            {
                value: '01SHOP',
                label: 'My Shop',
                payment_methods: ['cod'],
                cod_maximum: null,
            },
        ],
        payment_windows: [{ minutes: 60, label: '1 hour' }],
        default_payment_window: 60,
        dialling_codes: [
            {
                value: 'BD',
                label: 'Bangladesh (+880)',
                name: 'Bangladesh',
                code: '880',
            },
        ],
        prefill: withProduct
            ? {
                  storefront: '01SHOP',
                  from_reference: 'ORD-1',
                  customer_name: '',
                  customer_phone: '',
                  customer_email: '',
                  address: null,
                  items: [
                      {
                          sku: 'SKU-1',
                          label: 'Earbuds',
                          quantity: 1,
                          price: {
                              amount: '100.00',
                              currency: 'BDT',
                              formatted: '100.00',
                          },
                          image: null,
                          stock: 5,
                      },
                  ],
              }
            : null,
        urls: {
            products: '/p',
            quote: '/q',
            store: '/s',
            customers: '/c',
            back: '/b',
        },
    }) as unknown as NewOrderFormData;

const open = (withProduct: boolean) =>
    render(
        <NewOrderForm {...start(withProduct)}>
            {({ body }) => body}
        </NewOrderForm>,
    );

const apply = (code: string) => {
    fireEvent.change(screen.getByTestId('coupon-input'), {
        target: { value: code },
    });
    fireEvent.click(screen.getByTestId('coupon-apply'));
};

describe('a coupon on a new order', () => {
    beforeEach(() => {
        quotes.sent = [];
        quotes.refusal = null;
        vi.stubGlobal('matchMedia', () => ({
            matches: true,
            addEventListener: () => undefined,
            removeEventListener: () => undefined,
        }));
        vi.stubGlobal(
            'fetch',
            vi.fn(() => Promise.resolve(Response.json({ data: [] }))),
        );
    });

    it('is applied only once the price has it', async () => {
        open(true);
        apply('eid10');

        expect(screen.queryByTestId('coupon-applied')).toBeNull();
        expect(await screen.findByTestId('coupon-applied')).toBeInTheDocument();
    });

    it('is never applied when it is refused: it is said, and the order priced without it', async () => {
        quotes.refusal = 'Please enter a valid coupon.';
        open(true);
        apply('234234234');

        expect(
            await screen.findByText('Please enter a valid coupon.'),
        ).toBeInTheDocument();
        expect(screen.queryByTestId('coupon-applied')).toBeNull();
        expect(screen.getByTestId('coupon-input')).toHaveValue('234234234');
        expect(screen.getByTestId('coupon-input')).toHaveAttribute(
            'aria-invalid',
            'true',
        );
        await waitFor(() => expect(quotes.sent.at(-1)).toBe(''));
    });

    it('is not applied to an order with no products', () => {
        open(false);
        apply('234234234');

        expect(screen.queryByTestId('coupon-applied')).toBeNull();
        expect(
            screen.getByText('store_orders.create.coupon_products_first'),
        ).toBeInTheDocument();
        expect(quotes.sent).toEqual([]);
    });
});
