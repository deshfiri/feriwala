// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

type Answer =
    | { data: Record<string, unknown> }
    | { errors: Record<string, string> }
    | 'offline';

const post = vi.hoisted(() => vi.fn());
const asked = vi.hoisted(() => [] as unknown[]);
const answers = vi.hoisted(() => [] as unknown[]);

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { post },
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
        // As Inertia's own: a refusal (422) answers through `onError` and the
        // promise still settles; only a failure to reach the server throws.
        useHttp: () => {
            let payload: () => unknown = () => ({});

            return {
                transform: (next: () => unknown) => {
                    payload = next;
                },
                submit: async (
                    _route: unknown,
                    options: {
                        onSuccess?: (answer: unknown) => void;
                        onError?: (errors: Record<string, string>) => void;
                    },
                ) => {
                    asked.push(payload());
                    const answer = (answers.shift() ?? 'offline') as Answer;

                    if (answer === 'offline') {
                        throw new Error('offline');
                    }

                    if ('errors' in answer) {
                        options.onError?.(answer.errors);

                        return undefined;
                    }

                    options.onSuccess?.(answer);

                    return answer;
                },
            };
        },
        usePage: () => ({ props: { translations: {} }, url: '/my-products' }),
    };
});

const { default: SendToMeDialog } = await import('./send-to-me-dialog');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const eps = {
    name: 'eps',
    label: 'EPS',
    fx: null,
    balance: null,
    sufficient: true,
};
const wallet = (balance: string, sufficient = true) => ({
    name: 'wallet',
    label: 'Wallet',
    fx: null,
    balance: money(balance),
    sufficient,
});

const address = (id: string, overrides: Record<string, unknown> = {}) => ({
    id,
    is_default: false,
    contact_name: `Person ${id}`,
    contact_mobile: '01712345678',
    line: 'House 12',
    place: 'Dhanmondi, Dhaka, 1209',
    has_postcode: true,
    has_area: true,
    ...overrides,
});

const product = {
    slug: 'cotton-panjabi',
    name: 'Cotton panjabi',
    image: { url: '/panjabi.jpg', alt: null },
    units: [
        { bpc: 'PJ-M', variant: 'M', variant_sku: 'PJ-M', available: 7 },
        { bpc: 'PJ-L', variant: 'L', variant_sku: 'PJ-L', available: 0 },
        { bpc: 'PJ-XL', variant: 'XL', variant_sku: 'PJ-XL', available: 2 },
    ],
};

const quote = (
    total: string,
    walletChoice = wallet('1000.00'),
    after: string | null = '920.00',
) => ({
    data: {
        delivery: money(total),
        tax: money('0.00'),
        total: money(total),
        payment_methods: [eps, walletChoice],
        wallet_after: after === null ? null : money(after),
    },
});

const byTest = (name: string) =>
    document.querySelector(`[data-test="${name}"]`) as HTMLElement;
const radio = (value: string) =>
    document.querySelector(
        `input[type="radio"][value="${value}"]`,
    ) as HTMLInputElement;

const open = (
    addresses = [address('HOME', { is_default: true })],
    onClose = vi.fn(),
) => {
    render(
        <SendToMeDialog
            product={product}
            send={{ addresses, payment_methods: [eps, wallet('1000.00')] }}
            onClose={onClose}
        />,
    );

    return onClose;
};

/** Lets the short wait before a quote pass, and its answer arrive. */
const settle = async () => {
    await act(async () => {
        await vi.advanceTimersByTimeAsync(400);
    });
};

describe('Send to me', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        post.mockReset();
        asked.length = 0;
        answers.length = 0;
    });

    afterEach(() => vi.useRealTimers());

    it('shows what can be sent, and the wallet balance and the gateway logo before anything is priced', () => {
        open();

        // The variation with none left is not offered.
        expect(byTest('send-units').querySelectorAll('li')).toHaveLength(2);
        expect(byTest('send-units')).toHaveTextContent('Cotton panjabi — M');
        expect(byTest('send-units')).toHaveTextContent('PJ-XL');

        expect(screen.getByAltText('EPS')).toHaveAttribute(
            'src',
            '/images/eps_logo.png',
        );
        expect(byTest('wallet-icon')).toBeInTheDocument();
        expect(screen.getByText('wallet.pay.available')).toBeInTheDocument();
        expect(byTest('send-to-me-pay')).toBeDisabled();
    });

    it('prices the delivery, and pays it from the wallet with one key', async () => {
        answers.push(quote('80.00'));
        open();
        await settle();

        expect(asked).toEqual([
            {
                lines: [
                    { product: 'cotton-panjabi', variant: 'PJ-M', quantity: 1 },
                ],
                address: 'HOME',
            },
        ]);
        expect(byTest('send-quote')).toHaveTextContent('৳80.00');
        // What the wallet is left with, as the server worked it out.
        expect(byTest('send-quote')).toHaveTextContent('৳920.00');
        expect(radio('wallet')).toBeChecked();

        fireEvent.click(byTest('send-to-me-pay'));

        expect(post).toHaveBeenCalledWith(
            expect.stringContaining('/send'),
            expect.objectContaining({
                address: 'HOME',
                payment_method: 'wallet',
                key: expect.stringMatching(/^[0-9a-f-]{36}$/),
            }),
            expect.anything(),
        );
    });

    it('pays online when that is chosen, without a wallet figure', async () => {
        answers.push(quote('80.00'));
        open();
        await settle();
        fireEvent.click(radio('eps'));

        expect(byTest('send-quote')).not.toHaveTextContent('৳920.00');

        fireEvent.click(byTest('send-to-me-pay'));

        expect(post.mock.calls[0][1]).toMatchObject({ payment_method: 'eps' });
    });

    it('offers no way out of the window while the order is being placed', async () => {
        answers.push(quote('80.00', wallet('20.00', false), null));
        open();
        await settle();

        expect(
            screen.getByText('wholesale.checkout.address.manage'),
        ).toBeInTheDocument();
        expect(byTest('send-top-up')).toBeInTheDocument();

        // Another page opened now would drop the answer, not the order: the
        // Partner would be told nothing, and might pay for it twice.
        post.mockImplementation(
            (_url: string, _data: unknown, options: { onStart: () => void }) =>
                options.onStart(),
        );
        fireEvent.click(byTest('send-to-me-pay'));

        expect(
            screen.queryByText('wholesale.checkout.address.manage'),
        ).toBeNull();
        expect(byTest('send-top-up')).not.toBeInTheDocument();
        expect(byTest('send-to-me-pay')).toBeDisabled();
    });

    it('moves to a way that can pay when the wallet cannot, and offers a top-up', async () => {
        answers.push(quote('80.00', wallet('20.00', false), null));
        open();

        expect(byTest('send-top-up')).not.toBeInTheDocument();

        await settle();

        expect(radio('wallet')).toBeDisabled();
        expect(radio('eps')).toBeChecked();
        expect(screen.getByText('wallet.pay.insufficient')).toBeInTheDocument();
        expect(byTest('send-top-up')).toHaveAttribute(
            'href',
            expect.stringContaining('/wallet/top-up'),
        );

        fireEvent.click(byTest('send-to-me-pay'));

        expect(post.mock.calls[0][1]).toMatchObject({ payment_method: 'eps' });
    });

    it("gives the server's own reason when it refuses, and nothing to pay", async () => {
        answers.push({
            errors: { address: 'Delivery is not available here.' },
        });
        open();
        await settle();

        expect(byTest('send-quote')).toHaveTextContent(
            'Delivery is not available here.',
        );
        expect(screen.queryByText('common.actions.retry')).toBeNull();
        expect(byTest('send-to-me-pay')).toBeDisabled();
    });

    it('can ask again after failing to reach the server', async () => {
        open();
        await settle();

        expect(byTest('send-quote')).toHaveTextContent(
            'partner_products.my_products.send.quote_failed',
        );

        answers.push(quote('80.00'));
        fireEvent.click(screen.getByText('common.actions.retry'));
        await settle();

        expect(byTest('send-quote')).toHaveTextContent('৳80.00');
        expect(byTest('send-to-me-pay')).toBeEnabled();
    });

    it('never starts on an address with no area, which says why it cannot be used', async () => {
        answers.push(quote('80.00'));
        open([
            address('OLD', { is_default: true, has_area: false }),
            address('SHOP'),
        ]);
        await settle();

        expect(radio('OLD')).toBeDisabled();
        expect(radio('SHOP')).toBeChecked();
        expect(
            screen.getByText('partner_products.my_products.send.no_area'),
        ).toBeInTheDocument();
        expect(asked).toHaveLength(1);
        expect(asked[0]).toMatchObject({ address: 'SHOP' });
    });

    it('shows the first four addresses, then all of them', () => {
        open(['A', 'B', 'C', 'D', 'E'].map((id) => address(id)));

        expect(
            document.querySelectorAll('[data-test="send-address"]'),
        ).toHaveLength(4);

        fireEvent.click(
            screen.getByText(
                'partner_products.my_products.send.more_addresses',
            ),
        );

        expect(
            document.querySelectorAll('[data-test="send-address"]'),
        ).toHaveLength(5);
    });

    it('points to Addresses when none is saved, and asks for no price', async () => {
        open([]);
        await settle();

        expect(
            screen.getByText('partner_products.my_products.send.add_address'),
        ).toHaveAttribute('href', expect.stringContaining('/addresses'));
        expect(asked).toHaveLength(0);
        expect(byTest('send-to-me-pay')).toBeDisabled();
    });
});
