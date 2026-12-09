// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

const { StorefrontProfitCard } = await import('./storefront-profit-card');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const base = {
    status: 'holding',
    status_label: 'Awaiting Payment',
    status_tone: 'info',
    settlement: 'awaiting_payment' as const,
    description:
        'Your profit has been calculated and will be credited 24 hours after successful delivery.',
    reason: null,
    profit: money('389.20'),
    credited: money('0.00'),
    reversed: money('0.00'),
    delivered_at: '2026-12-02T10:00:00+06:00',
    release_at: '2026-12-03T10:00:00+06:00',
    released_at: null,
    reported_only: false,
};

describe('storefront profit card', () => {
    it('shows a cash-on-delivery settlement line by line, with the 1% COD charge', () => {
        render(
            <StorefrontProfitCard
                profit={{
                    ...base,
                    payment_method: 'cod',
                    breakdown: {
                        selling: money('1000.00'),
                        delivery: money('80.00'),
                        customer_collection: money('1080.00'),
                        cost: money('600.00'),
                        cod_charge: money('10.80'),
                        cod_charge_percent: '1',
                        formula_version: 2,
                    },
                }}
            />,
        );

        expect(screen.getByText('Awaiting Payment')).toBeInTheDocument();
        expect(screen.getByText(/credited 24 hours after/)).toBeInTheDocument();
        const breakdown = document.querySelector(
            '[data-test="profit-breakdown"]',
        )!;
        expect(breakdown.textContent).toContain('৳1080.00');
        expect(breakdown.textContent).toContain('−৳600.00');
        expect(breakdown.textContent).toContain('−৳10.80');
        expect(breakdown.textContent).toContain('৳389.20');
    });

    it('shows no COD charge on an order paid online', () => {
        render(
            <StorefrontProfitCard
                profit={{
                    ...base,
                    profit: money('400.00'),
                    payment_method: 'online',
                    breakdown: {
                        selling: money('1000.00'),
                        delivery: money('80.00'),
                        customer_collection: money('1080.00'),
                        cost: money('600.00'),
                        cod_charge: money('0.00'),
                        cod_charge_percent: '0',
                        formula_version: 2,
                    },
                }}
            />,
        );

        // Online, never a COD line at all (D54).
        const breakdown = document.querySelector(
            '[data-test="profit-breakdown"]',
        )!;
        expect(breakdown.textContent).not.toContain(
            'storefront_profit.partner.fields.cod_charge',
        );
        expect(breakdown.textContent).not.toContain('−৳0.00');
    });

    it('takes the payment gateway fee off an online order the Partner covers it on (D54)', () => {
        render(
            <StorefrontProfitCard
                profit={{
                    ...base,
                    profit: money('367.60'),
                    payment_method: 'online',
                    breakdown: {
                        selling: money('1000.00'),
                        delivery: money('80.00'),
                        customer_collection: money('1080.00'),
                        cost: money('600.00'),
                        cod_charge: money('0.00'),
                        cod_charge_percent: '0',
                        gateway_fee: money('32.40'),
                        gateway_fee_percent: '3.00',
                        gateway_fee_payer: 'partner',
                        formula_version: 3,
                    },
                }}
            />,
        );

        const breakdown = document.querySelector(
            '[data-test="profit-breakdown"]',
        )!;
        expect(breakdown.textContent).toContain(
            'storefront_profit.partner.fields.gateway_fee_of',
        );
        expect(breakdown.textContent).toContain('−৳32.40');
        expect(breakdown.textContent).not.toContain(
            'storefront_profit.partner.fields.cod_charge',
        );
    });

    it('says the customer paid the fee when they covered it', () => {
        render(
            <StorefrontProfitCard
                profit={{
                    ...base,
                    profit: money('400.00'),
                    payment_method: 'online',
                    breakdown: {
                        selling: money('1000.00'),
                        delivery: money('80.00'),
                        customer_collection: money('1080.00'),
                        cost: money('600.00'),
                        cod_charge: money('0.00'),
                        cod_charge_percent: '0',
                        gateway_fee: money('0.00'),
                        gateway_fee_percent: '3.00',
                        gateway_fee_payer: 'customer',
                        formula_version: 3,
                    },
                }}
            />,
        );

        expect(
            document.querySelector('[data-test="profit-breakdown"]')!
                .textContent,
        ).toContain('storefront_profit.partner.gateway_fee_customer');
    });
});
