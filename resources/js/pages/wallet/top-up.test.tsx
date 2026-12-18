// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { post: vi.fn(), on: vi.fn(() => () => {}) },
        Head: () => null,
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
        Form: ({ children }: { children: unknown }) =>
            createElement(
                'form',
                {},
                typeof children === 'function'
                    ? (children as (state: object) => never)({
                          errors: {},
                          processing: false,
                      })
                    : (children as never),
            ),
        usePage: () => ({ props: { translations: {} }, url: '/wallet/top-up' }),
    };
});

const { default: WalletTopUp } = await import('./top-up');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const page = (gateways: { value: string; label: string }[]) =>
    render(
        <WalletTopUp
            {...({
                balances: {},
                minimum: money('1.00'),
                suggested: money('0.00'),
                gateways,
                presets: [money('1000.00'), money('5000.00')],
                change: null,
                owed: null,
            } as unknown as Parameters<typeof WalletTopUp>[0])}
        />,
    );

describe('Add money', () => {
    it('shows the one way to pay by its logo, with no choice to make', () => {
        page([{ value: 'eps', label: 'eps' }]);

        expect(
            document.querySelector('[data-test="top-up-gateway-logo"]'),
        ).not.toBeNull();
        expect(document.querySelector('select[name="gateway"]')).toBeNull();
        expect(
            document.querySelector<HTMLInputElement>(
                'input[type="hidden"][name="gateway"]',
            )?.value,
        ).toBe('eps');
    });

    it('offers a choice only when there is more than one way to pay', () => {
        page([
            { value: 'eps', label: 'eps' },
            { value: 'sslcommerz', label: 'sslcommerz' },
        ]);

        expect(document.querySelector('select[name="gateway"]')).not.toBeNull();
        expect(
            document.querySelector('[data-test="top-up-gateway-logo"]'),
        ).toBeNull();
    });

    it('starts empty, and a preset puts its amount in', () => {
        page([{ value: 'eps', label: 'eps' }]);
        const field = document.querySelector<HTMLInputElement>(
            'input[name="amount"]',
        );

        expect(field?.value).toBe('');

        fireEvent.click(screen.getByRole('button', { name: '৳5000.00' }));

        expect(field?.value).toBe('5000.00');
        expect(
            screen
                .getByRole('button', { name: '৳5000.00' })
                .getAttribute('aria-pressed'),
        ).toBe('true');
    });

    it('shows no balance figures', () => {
        page([{ value: 'eps', label: 'eps' }]);

        expect(document.querySelector('dl')).toBeNull();
    });
});
