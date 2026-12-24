// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { WholesaleRequirements } from '@/types/wholesale';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

const { default: OrderRequirements } = await import('./order-requirements');

const money = (amount: string) => ({
    currency: 'BDT',
    amount,
    formatted: `৳${amount}`,
});

function requirements(
    overrides: Partial<WholesaleRequirements> = {},
): WholesaleRequirements {
    return {
        enabled: true,
        met: false,
        logic: 'or',
        per_product: { minimum: 3, met: true, lines_short: 0 },
        order_amount: {
            required: money('500.00'),
            current: money('350.00'),
            met: false,
            percent: 70,
        },
        order_quantity: { required: 6, current: 3, met: false, percent: 50 },
        messages: [
            'Add ৳150.00 more or 3 more items to complete your wholesale order.',
        ],
        ...overrides,
    };
}

/*
 * The wholesale order requirements in the cart (D116): every figure and
 * message is the server's, shown as it is.
 */
describe('wholesale order requirements', () => {
    it('shows each rule that is on, how far along, and what is missing', () => {
        render(<OrderRequirements requirements={requirements()} />);

        expect(screen.getByText('৳350.00 / ৳500.00')).toBeTruthy();
        expect(
            screen
                .getAllByRole('progressbar')
                .map((bar) => bar.getAttribute('aria-valuenow')),
        ).toEqual(['70', '50']);
        expect(
            screen.getByText(
                'Add ৳150.00 more or 3 more items to complete your wholesale order.',
            ),
        ).toBeTruthy();
    });

    it('says in the card header whether the order meets them', () => {
        const { rerender } = render(
            <OrderRequirements requirements={requirements()} />,
        );

        expect(
            screen.getByRole('heading', {
                name: 'wholesale.requirements.title',
            }),
        ).toBeTruthy();
        expect(
            screen.getByText('wholesale.requirements.status_not_met'),
        ).toBeTruthy();

        rerender(
            <OrderRequirements
                requirements={requirements({
                    met: true,
                    messages: ['Wholesale order requirements met.'],
                })}
            />,
        );

        expect(
            screen.getByText('wholesale.requirements.status_met'),
        ).toBeTruthy();
        expect(
            screen.queryByText('wholesale.requirements.status_not_met'),
        ).toBeNull();
    });

    it('leaves out a rule that is switched off', () => {
        render(
            <OrderRequirements
                requirements={requirements({ order_quantity: null })}
            />,
        );

        expect(screen.getAllByRole('progressbar')).toHaveLength(1);
    });

    it('shows nothing when the restrictions are off', () => {
        const { container } = render(
            <OrderRequirements
                requirements={requirements({ enabled: false })}
            />,
        );

        expect(container.innerHTML).toBe('');
    });
});
