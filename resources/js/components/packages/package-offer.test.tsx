// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { Money } from '@/lib/money';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            translations: {
                package: {
                    offer: {
                        was: 'Regular price',
                        off: ':percent% OFF',
                        ends: 'Ends :date',
                    },
                },
            },
        },
    }),
}));

const { OfferBadge, OfferPrice } = await import('./package-offer');

const money = (amount: string): Money => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

describe('a package on offer', () => {
    it('strikes the regular price through beside the offer price and the discount', () => {
        const { container } = render(
            <OfferPrice
                amount={money('25,000.00')}
                regular={money('50,000.00')}
                percent={50}
                ends="9 Jan 2027"
            />,
        );

        expect(container.querySelector('s')?.textContent).toBe('৳50,000.00');
        expect(screen.getByText('৳25,000.00').closest('s')).toBeNull();

        // The last day stands beside the discount, in one line with it.
        const badge = screen.getByText('50% OFF');
        const day = screen.getByText('Ends 9 Jan 2027');
        expect(badge.parentElement).toBe(day.parentElement);
    });

    it('says in words which price is the regular one', () => {
        render(
            <OfferPrice
                amount={money('25,000.00')}
                regular={money('50,000.00')}
                percent={50}
                ends="9 Jan 2027"
            />,
        );

        expect(screen.getByText('Regular price:')).toBeTruthy();
    });

    it('has no badge for less than one percent', () => {
        const { container } = render(<OfferBadge percent={0} />);

        expect(container.textContent).toBe('');
    });
});
