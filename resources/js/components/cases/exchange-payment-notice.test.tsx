// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { ExchangePaymentPanel } from '@/types/cases';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            translations: {
                cases: {
                    exchange_payment: {
                        give_back: 'Give this back to the customer.',
                        give_back_extra: 'Give :amount back.',
                        short: 'Paid :amount of :due.',
                        in_flight: 'Being confirmed.',
                    },
                },
            },
        },
    }),
}));

const { default: ExchangePaymentNotice } =
    await import('./exchange-payment-notice');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const panel = (
    notice: ExchangePaymentPanel['notice'],
): ExchangePaymentPanel => ({
    method: 'online',
    status: 'paid',
    amount: money('880.00'),
    expires_at: null,
    awaiting: false,
    can_share: false,
    has_email: false,
    sends_left: 6,
    link_url: '',
    give_back: notice?.kind.startsWith('give_back') ?? false,
    notice,
});

describe('what needs a person about an exchange payment', () => {
    it('says nothing when all is in order', () => {
        const { container } = render(
            <ExchangePaymentNotice payment={panel(null)} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('says how much arrived against what is owed', () => {
        render(
            <ExchangePaymentNotice
                payment={panel({
                    kind: 'short',
                    amount: money('800.00'),
                    due: money('880.00'),
                })}
            />,
        );

        expect(screen.getByText('Paid ৳800.00 of ৳880.00.')).toBeVisible();
    });

    it('says how much to give back', () => {
        render(
            <ExchangePaymentNotice
                payment={panel({
                    kind: 'give_back_extra',
                    amount: money('100.00'),
                    due: null,
                })}
            />,
        );

        expect(screen.getByText('Give ৳100.00 back.')).toBeVisible();
    });
});
