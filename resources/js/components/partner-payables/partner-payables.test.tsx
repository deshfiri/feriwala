// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { PartnerPayableDetail, SettlePayable } from './types';

const post = vi.fn();

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { post: (...args: unknown[]) => post(...args) },
        Link: ({
            href,
            children,
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url },
                children as never,
            ),
        usePage: () => ({
            props: {
                translations: {
                    payables: {
                        settle: {
                            button: 'Settle payable',
                            pay_wallet: 'Pay :amount',
                            wallet_part: ':amount now, the rest stays owed',
                            wallet_full: ':amount will be taken',
                            wallet_empty: 'No money to spend',
                            pay_online: 'Continue to payment',
                            online_body: 'Add :amount to your wallet',
                        },
                    },
                },
            },
        }),
    };
});

const { default: SettlePayableButton } = await import('./settle-payable');
const { default: PayableDetail } = await import('./payable-detail');

const settle = (over: Partial<SettlePayable> = {}): SettlePayable => ({
    url: '/wallet/payables/pb1/pay',
    due: money('100.00'),
    from_wallet: null,
    top_up: money('100.00'),
    ...over,
});

const open = (data: SettlePayable) => {
    render(<SettlePayableButton settle={data} />);
    fireEvent.click(screen.getByRole('button', { name: 'Settle payable' }));
};

beforeEach(() => {
    post.mockReset();
});

describe('settling what is owed', () => {
    it('offers only the online payment when the wallet has nothing to spend', () => {
        open(settle());

        expect(screen.getByText('No money to spend')).toBeTruthy();
        expect(screen.queryByRole('button', { name: /^Pay / })).toBeNull();
        expect(
            screen
                .getByRole('link', { name: 'Continue to payment' })
                .getAttribute('href'),
        ).toBe('/wallet/top-up');
    });

    it('offers both when the wallet can pay a part, and posts once', () => {
        open(settle({ from_wallet: money('30.00'), top_up: money('70.00') }));

        expect(
            screen.getByText('৳30.00 now, the rest stays owed'),
        ).toBeTruthy();
        expect(screen.getByText('Add ৳70.00 to your wallet')).toBeTruthy();

        post.mockImplementation((_url, _data, options) => options.onStart());
        const pay = screen.getByRole('button', { name: 'Pay ৳30.00' });
        fireEvent.click(pay);
        fireEvent.click(pay);

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/wallet/payables/pb1/pay');
    });

    it('offers only the wallet when it covers all of it', () => {
        open(settle({ from_wallet: money('100.00') }));

        expect(screen.getByText('৳100.00 will be taken')).toBeTruthy();
        expect(screen.queryByRole('link')).toBeNull();
    });

    it('says why a payment was refused', async () => {
        open(settle({ from_wallet: money('100.00') }));
        post.mockImplementation((_url, _data, options) => {
            options.onError({ payable: 'Nothing is owed any more.' });
            options.onFinish();
        });
        fireEvent.click(screen.getByRole('button', { name: 'Pay ৳100.00' }));

        expect((await screen.findByRole('alert')).textContent).toBe(
            'Nothing is owed any more.',
        );
    });
});

describe('one record', () => {
    const payable: PartnerPayableDetail = {
        id: 'pb1',
        reference: 'PBL-1',
        kind: 'order',
        status: 'partially_paid',
        status_label: 'Partially paid',
        status_tone: 'info',
        order: { reference: 'ORD-1', url: '/store-orders/o1' },
        reason: null,
        staff_reference: null,
        raised_by: null,
        partner: null,
        product: 'Cotton panjabi',
        more_products: 0,
        original: money('65.00'),
        increased: money('0.00'),
        amount: money('65.00'),
        adjusted: false,
        recovered: money('20.00'),
        reversed: money('0.00'),
        remaining: money('45.00'),
        created_at: '2026-11-02T15:00:00+06:00',
        settled_at: null,
        reversed_at: null,
        lines: [
            {
                product: 'Cotton panjabi',
                variant: 'Large',
                sku: 'FW-1',
                quantity: 1,
                selling_unit_price: money('500.00'),
                wholesale_unit_price: money('550.00'),
                wholesale_unit_price_when_sold: money('400.00'),
                sold_for: money('500.00'),
                wholesale_total: money('550.00'),
                shortfall: money('50.00'),
            },
        ],
        breakdown: {
            below_wholesale: money('50.00'),
            fees: money('15.00'),
            earned_on_other_products: money('0.00'),
        },
        entries: [
            {
                id: 'e1',
                type: 'recovered',
                type_label: 'Taken from the wallet',
                amount: money('20.00'),
                reason: null,
                by: null,
                transaction: {
                    reference: 'TRX-9',
                    url: '/wallet/transactions/t9',
                },
                at: '2026-11-03T10:00:00+06:00',
            },
        ],
    };

    it('shows why it is owed and what has been paid, without empty lines', () => {
        render(<PayableDetail payable={payable} />);

        expect(screen.getByText('৳550.00')).toBeTruthy();
        expect(screen.getByText('৳15.00')).toBeTruthy();
        expect(screen.queryByText('payables.breakdown.earned')).toBeNull();
        expect(screen.getByText('Taken from the wallet')).toBeTruthy();
        expect(
            screen.getByRole('link', { name: 'TRX-9' }).getAttribute('href'),
        ).toBe('/wallet/transactions/t9');
        expect(
            screen.getByRole('link', { name: 'ORD-1' }).getAttribute('href'),
        ).toBe('/store-orders/o1');
    });

    it('shows a due Banij added by its reason and reference, with no order or products', () => {
        render(
            <PayableDetail
                payable={{
                    ...payable,
                    kind: 'manual',
                    order: null,
                    reason: 'Courier charge for March, not paid yet.',
                    staff_reference: 'INV-204',
                    raised_by: 'Banij',
                    product: null,
                    lines: [],
                }}
            />,
        );

        expect(screen.getByText('payables.manual.label')).toBeTruthy();
        expect(screen.getByText('INV-204')).toBeTruthy();
        expect(screen.getByText('Banij')).toBeTruthy();
        expect(
            screen.getByText('Courier charge for March, not paid yet.'),
        ).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'ORD-1' })).toBeNull();
        expect(screen.queryByText('payables.breakdown.total')).toBeNull();
    });
});
