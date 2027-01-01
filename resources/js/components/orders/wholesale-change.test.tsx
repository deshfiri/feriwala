// @vitest-environment jsdom

import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { ChangeSettlement } from './change-settlement';
import type { OrderChangeEntry } from './order-changes-card';
import type { OrderEditorAmend } from './order-editor-dialog';
import type { WaitingChangeData } from './waiting-change';
import type { Money } from '@/lib/money';

const submit = vi.fn();
const routerPost = vi.fn();
const asked = vi.fn();
let answer = true;
let transformed: Record<string, unknown> = {};
let settlement: ChangeSettlement;
let platformFee: { percent: string; amount: Money } | null = null;

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

vi.mock('@inertiajs/react', async () => {
    const { createElement, useState } = await import('react');

    return {
        router: { post: (...args: unknown[]) => routerPost(...args) },
        Link: ({ href, children }: { href: string; children?: unknown }) =>
            createElement('a', { href }, children as never),
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = useState<T>(initial);

            return {
                data,
                setData: (key: keyof T | T, value?: unknown) =>
                    typeof key === 'object'
                        ? setState(key)
                        : setState((previous) => ({
                              ...previous,
                              [key]: value,
                          })),
                transform: (callback: (data: T) => Record<string, unknown>) => {
                    transformed = callback(data);
                },
                submit,
                clearErrors: vi.fn(),
                processing: false,
                errors: {},
            };
        },
        useHttp: () => ({
            transform: vi.fn(),
            submit: () =>
                Promise.resolve({
                    data: {
                        ok: true,
                        totals: {
                            subtotal: money('7500.00'),
                            discount: money('0.00'),
                            delivery: money('100.00'),
                            tax: money('0.00'),
                            platform_fee: platformFee,
                            total: money('7600.00'),
                            total_before: money('5100.00'),
                            difference: money('2500.00'),
                        },
                        settlement,
                    },
                }),
        }),
        usePage: () => ({
            props: {
                translations: {
                    orders: { changes: { pay: 'Pay :amount' } },
                    platform_fee: {
                        line: 'Platform fee (:percent%)',
                        included: 'Includes Platform fee',
                    },
                },
            },
        }),
    };
});

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => (request: unknown) => {
        asked(request);

        return Promise.resolve(answer);
    },
}));

const { default: OrderEditorDialog } = await import('./order-editor-dialog');
const { default: WaitingChange } = await import('./waiting-change');
const { default: OrderChangesCard } = await import('./order-changes-card');

const none: ChangeSettlement = {
    paid: money('5100.00'),
    additional: null,
    refund: null,
    wallet_available: null,
    shortfall: null,
    message: null,
};

const amend = (staff: boolean): OrderEditorAmend => ({
    reference: 'ORD-1',
    lines_editable: true,
    lines: [
        {
            id: 'LINE1',
            sku: 'FW-1',
            name: 'Cotton panjabi',
            variant: null,
            quantity: 10,
            unit_price: '500.00',
            price: money('500.00'),
            line_total: money('5000.00'),
        },
    ],
    discount: '0.00',
    delivery: '100.00',
    extra_charge: staff ? { amount: '0.00', label: null } : null,
    settles_at_once: true,
    totals: {
        subtotal: money('5000.00'),
        discount: money('0.00'),
        delivery: money('100.00'),
        tax: money('0.00'),
        total: money('5100.00'),
    },
    payment_options: staff
        ? null
        : {
              store: '/wholesale/orders/ORD/changes',
              gateways: [{ name: 'sslcommerz', label: 'SSLCommerz' }],
              payer_address: {
                  gateways: ['sslcommerz'],
                  current: { line_1: 'House 12, Road 5' },
                  place: null,
              },
          },
});

/** Open the editor, take one unit more, give a reason, and let the server answer. */
async function change(staff: boolean, next: Partial<ChangeSettlement>) {
    settlement = { ...none, ...next };
    render(
        <OrderEditorDialog
            reference="ORD-1"
            details={{
                number: 0,
                form: {
                    customer: null,
                    shipping_address: null,
                    billing_address: null,
                    customer_note: null,
                },
            }}
            amend={amend(staff)}
            can={{
                edit_customer: true,
                edit_address: true,
                revise_items: true,
                revise_prices: staff,
                edit_delivery: staff,
            }}
            urls={{
                save: { url: '/save', method: 'post' },
                preview: { url: '/preview', method: 'post' },
                products: '/products',
            }}
            staff={staff}
            open
        />,
    );
    fireEvent.click(
        screen.getByRole('tab', { name: /orders.amend.tabs.products/ }),
    );
    fireEvent.click(
        screen.getByRole('button', { name: /increase|common.*increase/i }),
    );
    const list = screen.queryByDisplayValue('reasons.choose');

    if (list) {
        fireEvent.change(list, { target: { value: '__other' } });
    }

    fireEvent.change(screen.getByPlaceholderText('reasons.write'), {
        target: { value: 'We need more for the weekend.' },
    });
    await act(async () => {
        await vi.advanceTimersByTimeAsync(1500);
    });
}

const saveButton = () => screen.getByText('orders.amend.save');

/** Where the order's charges and what they come to are. */
const openPricing = () =>
    fireEvent.click(
        screen.getByRole('tab', { name: /orders.amend.tabs.pricing/ }),
    );

beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
    answer = true;
    transformed = {};
    platformFee = null;

    return () => vi.useRealTimers();
});

describe('what a change costs, in the editor', () => {
    it('says what will be taken, asks first, and sends the total that was shown', async () => {
        await change(true, {
            additional: money('2500.00'),
            wallet_available: money('4000.00'),
        });

        expect(
            screen.getByText('orders.amend.settlement.additional'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText('orders.amend.settlement.refund'),
        ).not.toBeInTheDocument();

        await act(async () => {
            fireEvent.click(saveButton());
            fireEvent.click(saveButton());
        });

        expect(asked).toHaveBeenCalledTimes(1);
        expect(asked.mock.calls[0][0]).toMatchObject({ destructive: false });
        expect(submit).toHaveBeenCalledTimes(1);
        expect(transformed).toMatchObject({
            expected_total: '7600.00',
            lines: [{ id: 'LINE1', quantity: 11, unit_price: null }],
        });
    });

    it('shows the Platform fee of the order as it would be, and no line for none (D140)', async () => {
        platformFee = { percent: '3', amount: money('225.00') };
        await change(true, { additional: money('2500.00') });
        openPricing();

        const line = screen.getByText('Platform fee (3%)');
        expect(line.nextElementSibling).toHaveTextContent('৳225.00');
        // Last, right before what it all comes to.
        expect(
            line.parentElement?.nextElementSibling?.querySelector('dt'),
        ).toHaveTextContent('orders.amend.fields.total');
    });

    it('tells the business how much of its new total is the fee, before it pays (D140)', async () => {
        platformFee = { percent: '3', amount: money('225.00') };
        await change(false, { additional: money('2500.00') });

        expect(
            screen.getByText('Includes Platform fee').nextElementSibling,
        ).toHaveTextContent('৳225.00');
    });

    it.each([true, false])(
        'shows no Platform fee on an order that has none (staff: %s)',
        async (staff) => {
            await change(staff, { additional: money('2500.00') });

            if (staff) {
                openPricing();
            }

            expect(
                screen.getByText('orders.amend.fields.total_before'),
            ).toBeInTheDocument();
            expect(screen.queryByText(/Platform fee/)).not.toBeInTheDocument();
        },
    );

    it('waits for the total before an address is saved, and sends it (D161)', async () => {
        settlement = { ...none, additional: money('60.00') };
        render(
            <OrderEditorDialog
                reference="ORD-1"
                details={{
                    number: 0,
                    form: {
                        customer: null,
                        shipping_address: { line_1: 'House 12' },
                        billing_address: null,
                        customer_note: null,
                    },
                }}
                amend={amend(false)}
                can={{
                    edit_customer: true,
                    edit_address: true,
                    revise_items: true,
                    revise_prices: false,
                    edit_delivery: false,
                }}
                urls={{
                    save: { url: '/save', method: 'post' },
                    preview: { url: '/preview', method: 'post' },
                    products: '/products',
                }}
                staff={false}
                open
            />,
        );
        fireEvent.click(
            screen.getByRole('tab', { name: /orders.amend.tabs.address/ }),
        );
        fireEvent.change(screen.getByDisplayValue('House 12'), {
            target: { value: 'House 14' },
        });
        const list = screen.queryByDisplayValue('reasons.choose');

        if (list) {
            fireEvent.change(list, { target: { value: '__other' } });
        }

        fireEvent.change(screen.getByPlaceholderText('reasons.write'), {
            target: { value: 'We moved to another house.' },
        });

        expect(saveButton().closest('button')).toBeDisabled();

        await act(async () => {
            await vi.advanceTimersByTimeAsync(1500);
        });
        await act(async () => {
            fireEvent.click(saveButton());
        });

        expect(asked).toHaveBeenCalledTimes(1);
        expect(transformed).toMatchObject({
            expected_total: '7600.00',
            shipping_address: { line_1: 'House 14' },
        });
    });

    it('saves nothing when the person says no', async () => {
        answer = false;
        await change(true, { refund: money('500.00') });
        await act(async () => {
            fireEvent.click(saveButton());
        });

        expect(asked).toHaveBeenCalledTimes(1);
        expect(submit).not.toHaveBeenCalled();
    });

    it('does not ask when no money moves', async () => {
        await change(true, {});
        await act(async () => {
            fireEvent.click(saveButton());
        });

        expect(asked).not.toHaveBeenCalled();
        expect(submit).toHaveBeenCalledTimes(1);
        expect(
            screen.getByText('orders.amend.settlement.none'),
        ).toBeInTheDocument();
    });

    it('lets staff see a short wallet but never save past it, or pay another way', async () => {
        await change(true, {
            additional: money('2500.00'),
            wallet_available: money('1000.00'),
            shortfall: money('1500.00'),
            message: 'The wallet cannot cover this.',
        });

        expect(saveButton().closest('button')).toBeDisabled();
        expect(
            screen.getByText('The wallet cannot cover this.'),
        ).toBeInTheDocument();
        expect(
            screen.queryByText('orders.changes.option_top_up'),
        ).not.toBeInTheDocument();
    });

    it('offers the business three ways to pay what its wallet lacks', async () => {
        await change(false, {
            additional: money('2500.00'),
            wallet_available: money('1000.00'),
            shortfall: money('1500.00'),
            message: 'Your wallet cannot cover this yet.',
        });

        // A price it may not set is text, never a closed field.
        expect(document.getElementById('price-LINE1')).toBeNull();
        expect(
            screen.queryByRole('tab', { name: /orders.amend.tabs.pricing/ }),
        ).not.toBeInTheDocument();

        // The wallet and the rest online, by default: only the rest is paid there.
        expect(
            screen.getByRole('button', { name: 'Pay ৳1500.00' }),
        ).toBeEnabled();
        fireEvent.click(
            screen.getByRole('radio', { name: /orders.changes.option_online/ }),
        );
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Pay ৳2500.00' }),
            );
        });

        expect(submit.mock.calls[0][0]).toEqual({
            url: '/wholesale/orders/ORD/changes',
            method: 'post',
        });
        expect(transformed).toMatchObject({
            method: 'online',
            gateway: 'sslcommerz',
            reason: 'We need more for the weekend.',
            // Asked for here, because none is on file.
            address: { line_1: 'House 12, Road 5' },
        });
    });

    it('works the total out again after a refusal, before it can be saved again', async () => {
        await change(true, {});
        await act(async () => {
            fireEvent.click(saveButton());
        });
        const { onError } = submit.mock.calls[0][1] as {
            onError: (errors: Record<string, string>) => void;
        };
        settlement = { ...none, additional: money('3250.00') };
        act(() => onError({ lines: 'A price has changed.' }));
        expect(saveButton().closest('button')).toBeDisabled();

        await act(async () => {
            await vi.advanceTimersByTimeAsync(1500);
        });
        expect(saveButton().closest('button')).toBeEnabled();
        expect(screen.getByText('৳3250.00')).toBeInTheDocument();
    });

    it('keeps the way to pay and the address typed when a payment is refused', async () => {
        await change(false, {
            additional: money('2500.00'),
            wallet_available: money('1000.00'),
            shortfall: money('1500.00'),
        });
        fireEvent.click(
            screen.getByRole('radio', { name: /orders.changes.option_online/ }),
        );
        fireEvent.change(screen.getByDisplayValue('House 12, Road 5'), {
            target: { value: 'House 40, Road 2' },
        });
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'Pay ৳2500.00' }),
            );
        });
        const { onError } = submit.mock.calls[0][1] as {
            onError: (errors: Record<string, string>) => void;
        };
        act(() => onError({ gateway: 'Not now.' }));
        await act(async () => {
            await vi.advanceTimersByTimeAsync(1500);
        });

        expect(
            screen.getByRole('radio', { name: /orders.changes.option_online/ }),
        ).toBeChecked();
        expect(
            screen.getByDisplayValue('House 40, Road 2'),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('button', { name: 'Pay ৳2500.00' }),
        ).toBeEnabled();
    });

    it('never saves a total nobody has seen yet', async () => {
        await change(true, { additional: money('2500.00') });
        expect(saveButton().closest('button')).toBeEnabled();

        // One more, and Save pressed before the server has answered for it.
        fireEvent.click(
            screen.getByRole('button', { name: /increase|common.*increase/i }),
        );
        expect(saveButton().closest('button')).toBeDisabled();
        await act(async () => {
            fireEvent.submit(saveButton().closest('form') as HTMLFormElement);
        });
        expect(asked).not.toHaveBeenCalled();
        expect(submit).not.toHaveBeenCalled();

        await act(async () => {
            await vi.advanceTimersByTimeAsync(1500);
        });
        expect(saveButton().closest('button')).toBeEnabled();
    });
});

const waiting = (over: Partial<WaitingChangeData> = {}): WaitingChangeData => ({
    id: 'CHG1',
    status: 'saved',
    method: 'top_up',
    expires_at: null,
    amount_due: money('2500.00'),
    wallet_amount: money('0.00'),
    online_amount: money('0.00'),
    confirming: false,
    preview: {
        ok: true,
        totals: { total: money('7600.00') },
        settlement: {
            ...none,
            additional: money('2500.00'),
            wallet_available: money('2600.00'),
        },
    },
    urls: {
        finish: '/finish',
        pay: null,
        cancel: '/cancel',
        top_up: '/wallet/top-up',
    },
    ...over,
});

describe('a change waiting for money', () => {
    it('is finished at the total shown, once asked', async () => {
        render(<WaitingChange change={waiting()} />);
        await act(async () => {
            fireEvent.click(
                screen.getByRole('button', { name: 'orders.changes.finish' }),
            );
        });

        expect(asked).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0].slice(0, 2)).toEqual([
            '/finish',
            { expected_total: '7600.00' },
        ]);
    });

    it.each([
        ['how much of it is the Platform fee', '225.00'],
        ['nothing of a fee when there is none', null],
    ])('says what the order comes to now, and %s (D140)', (_, fee) => {
        render(
            <WaitingChange
                change={waiting({
                    preview: {
                        ok: true,
                        totals: {
                            total: money('7825.00'),
                            platform_fee: fee
                                ? { percent: '3', amount: money(fee) }
                                : null,
                        },
                        settlement: { ...none, additional: money('2725.00') },
                    },
                })}
            />,
        );
        const line = screen.queryByText('Includes Platform fee');

        expect(screen.getByText('৳7825.00')).toBeInTheDocument();
        expect(line?.nextElementSibling?.textContent ?? null).toBe(
            fee && `৳${fee}`,
        );
    });

    it('sends the business to add money while the wallet is short', () => {
        render(
            <WaitingChange
                change={waiting({
                    preview: {
                        ok: true,
                        totals: { total: money('7600.00') },
                        settlement: {
                            ...none,
                            additional: money('2500.00'),
                            wallet_available: money('1000.00'),
                            shortfall: money('1500.00'),
                        },
                    },
                })}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'orders.changes.finish' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'orders.changes.top_up' }),
        ).toHaveAttribute('href', '/wallet/top-up');
    });

    it('offers nothing to press while the gateway is confirming', () => {
        render(
            <WaitingChange
                change={waiting({
                    status: 'awaiting_payment',
                    confirming: true,
                    preview: null,
                    urls: {
                        finish: null,
                        pay: null,
                        cancel: null,
                        top_up: null,
                    },
                })}
            />,
        );

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(
            screen.getByText('orders.changes.confirming_body'),
        ).toBeInTheDocument();
    });
});

describe('the changes made to an order', () => {
    const entry: OrderChangeEntry = {
        id: 'REV1',
        number: 1,
        at: null,
        by_you: false,
        reason: null,
        total_before: money('5100.00'),
        total_after: money('4600.00'),
        difference: money('-500.00'),
        lines: [
            {
                name: 'Cotton panjabi',
                sku: 'FW-1',
                change: 'quantity_changed',
                quantity_before: 10,
                quantity_after: 9,
                price_before: money('500.00'),
                price_after: money('500.00'),
            },
        ],
        money: [
            {
                kind: 'wallet_credit',
                amount: money('500.00'),
                method: 'wallet',
                payment: 'PAY-1',
                reference: 'WTX-9',
            },
        ],
    };

    it('lists each with its products, its money and its reference', () => {
        render(<OrderChangesCard changes={[entry]} />);

        expect(screen.getByText('Cotton panjabi')).toBeInTheDocument();
        expect(
            screen.getByText('orders.changes.refunded_wallet'),
        ).toBeInTheDocument();
        expect(screen.getByText('orders.changes.by_banij')).toBeInTheDocument();
    });

    it('shows no card on an order nobody has changed', () => {
        const { container } = render(<OrderChangesCard changes={[]} />);

        expect(container).toBeEmptyDOMElement();
    });
});
