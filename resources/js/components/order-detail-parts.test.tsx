// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { OrderTotalsData } from './order-detail-parts';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            translations: {
                platform_fee: { line: 'Platform fee (:percent%)' },
            },
        },
    }),
}));

const { OrderTotals } = await import('./order-detail-parts');

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const totals: OrderTotalsData = {
    subtotal: money('5000.00'),
    discount: money('500.00'),
    delivery: money('100.00'),
    tax: money('40.00'),
    extra_charge: { label: 'Gift wrapping', amount: money('50.00') },
    platform_fee: { percent: '1.5', amount: money('67.50') },
    total: money('4757.50'),
};

/** Each line as somebody reads it: its name and its figure. */
function lines(data: OrderTotalsData): (string | null | undefined)[][] {
    const { container, unmount } = render(<OrderTotals totals={data} />);
    const read = Array.from(container.querySelectorAll('dt')).map((term) => [
        term.textContent,
        term.nextElementSibling?.textContent,
    ]);
    unmount();

    return read;
}

describe('what an order comes to', () => {
    it('lists the Platform fee by its rate, last before the total (D140)', () => {
        expect(lines(totals).slice(-4)).toEqual([
            ['orders.summary.tax', '৳40.00'],
            ['Gift wrapping', '৳50.00'],
            ['Platform fee (1.5%)', '৳67.50'],
            ['orders.view.grand_total', '৳4757.50'],
        ]);
    });

    it('has no line for a fee there is none of', () => {
        lines({ ...totals, platform_fee: null }).forEach(([name]) =>
            expect(name).not.toContain('Platform fee'),
        );
        expect(screen.queryByText(/Platform fee/)).not.toBeInTheDocument();
    });
});
