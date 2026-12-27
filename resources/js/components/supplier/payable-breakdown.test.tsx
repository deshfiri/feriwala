// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            locale: 'en',
            translations: {
                supplier: {
                    payables: {
                        paid_on_approval: 'Paid when Banij approves the goods',
                        approved_units: ':approved of :quantity approved',
                        awaiting_approval: 'Waiting for Banij',
                        delivered: 'Delivered',
                        awaiting_delivery: 'Awaiting delivery',
                        payment_settled: 'Payment settled',
                        awaiting_payment: 'Awaiting payment',
                        breakdown: {
                            goods: 'Goods (:quantity × :rate)',
                            taken_off: ':reason (:quantity)',
                            platform_fee: 'Platform fee (:percent% of :amount)',
                            rate_may_change:
                                'The Platform fee is set when Banij pays you.',
                            vendor: {
                                waiting: 'You will receive',
                                paid: 'Paid to you',
                                closed: 'Net amount',
                            },
                            staff: {
                                waiting: 'The vendor will receive',
                                paid: 'Paid to the vendor',
                                closed: 'Net amount',
                            },
                        },
                    },
                },
            },
        },
    }),
}));

const { PayableBreakdownList, PayableProgress } =
    await import('./payable-breakdown');

const money = (amount: string) => ({
    amount: amount.replace(',', ''),
    currency: 'BDT',
    formatted: `৳${amount}`,
});

/** Three of four units approved at ৳1,000, with a fee of 1.5%. */
const breakdown = {
    state: 'paid' as const,
    goods: money('4,000.00'),
    taken_off: [
        {
            label: 'Not approved by Banij',
            quantity: 1,
            amount: money('1,000.00'),
        },
    ],
    platform_fee: {
        percent: '1.5',
        base: money('3,000.00'),
        amount: money('45.00'),
    },
    net: money('2,955.00'),
};

/** Each line as it reads: its label, then its figure. */
const lines = () =>
    [...document.querySelectorAll('[data-test="payable-breakdown"] > div')].map(
        (row) => [
            row.querySelector('dt')?.textContent,
            row.querySelector('dd')?.textContent,
        ],
    );

const shown = (props = {}) =>
    render(
        <PayableBreakdownList
            breakdown={breakdown}
            quantity={4}
            rate={money('1,000.00')}
            {...props}
        />,
    );

describe('PayableBreakdownList', () => {
    it('goes from every unit asked for down to what the vendor got', () => {
        shown();

        expect(lines()).toEqual([
            ['Goods (4 × ৳1,000.00)', '৳4,000.00'],
            ['Not approved by Banij (1)', '−৳1,000.00'],
            ['Platform fee (1.5% of ৳3,000.00)', '−৳45.00'],
            ['Paid to you', '৳2,955.00'],
        ]);
    });

    it('names the vendor on the staff page', () => {
        shown({ forStaff: true });

        expect(lines().at(-1)).toEqual(['Paid to the vendor', '৳2,955.00']);
    });

    it('has no fee line where there is no fee', () => {
        shown({
            breakdown: {
                ...breakdown,
                taken_off: [],
                platform_fee: null,
                net: money('4,000.00'),
            },
        });

        expect(lines()).toEqual([
            ['Goods (4 × ৳1,000.00)', '৳4,000.00'],
            ['Paid to you', '৳4,000.00'],
        ]);
    });

    it('tells only a vendor still waiting that the fee is set on payment', () => {
        const waiting = { ...breakdown, state: 'waiting' as const };
        const note = 'The Platform fee is set when Banij pays you.';

        const { rerender } = shown({ breakdown: waiting });
        expect(lines().at(-1)?.[0]).toBe('You will receive');
        expect(screen.getByText(note)).toBeTruthy();

        rerender(
            <PayableBreakdownList
                breakdown={waiting}
                quantity={4}
                rate={money('1,000.00')}
                forStaff
            />,
        );
        expect(screen.queryByText(note)).toBeNull();
    });
});

describe('PayableProgress', () => {
    const payable = {
        paid_on_approval: true,
        quantity: 4,
        approved_quantity: 3,
        eligible_at: '2026-12-27T10:00:00+06:00',
        delivered_at: null,
        payment_settled_at: null,
    };

    it('follows the check for goods paid on approval, never a delivery', () => {
        const { container } = render(<PayableProgress payable={payable} />);

        expect(container.textContent).toBe(
            'Paid when Banij approves the goods · 3 of 4 approved',
        );
    });

    it('follows the delivery and the payment on the older rule', () => {
        const { container } = render(
            <PayableProgress
                payable={{
                    ...payable,
                    paid_on_approval: false,
                    delivered_at: '2026-12-27T10:00:00+06:00',
                }}
            />,
        );

        expect(container.textContent).toBe('Delivered · Awaiting payment');
    });
});
