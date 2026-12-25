// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { Wallet } from 'lucide-react';
import { describe, expect, it } from 'vitest';
import MoneyAmount from './money-amount';
import StatCard, { StatCardGrid } from './stat-card';

const taka = { amount: '1250.00', currency: 'BDT', formatted: '৳1,250.00' };

describe('the Banij figure card', () => {
    it('pairs the label and the figure, with the icon in its tinted tile', () => {
        const { container } = render(
            <StatCardGrid>
                <StatCard
                    label="Orders placed"
                    value="42"
                    icon={Wallet}
                    tone="success"
                />
            </StatCardGrid>,
        );

        expect(screen.getByRole('term')).toHaveTextContent('Orders placed');
        expect(screen.getByRole('definition')).toHaveTextContent('42');

        const tile = container.querySelector('dt [aria-hidden="true"]');

        expect(tile).toHaveClass('size-7', 'rounded-lg', 'bg-success-subtle');
    });

    it('has one look, the compact Store updates card, wherever it is used', () => {
        render(<StatCard label="Behind" value="30" />);

        const figure = screen.getByText('30');
        const card = figure.closest('[data-slot=card]');

        expect(figure).toHaveClass('text-lg');
        expect(figure).not.toHaveClass('text-2xl');
        expect(card).toHaveClass('py-3', 'sm:py-4');
        expect(card).not.toHaveClass('sm:py-5');
    });

    it('shows money at the figure size, not the small default', () => {
        render(
            <StatCard
                label="Wallet"
                value={<MoneyAmount amount={taka} size="inherit" />}
            />,
        );

        const amount = screen.getByText('৳1,250.00');

        expect(amount).not.toHaveClass('text-sm');
        expect(amount).not.toHaveClass('text-2xl');
        expect(amount.parentElement).toHaveClass('text-lg');
    });
});
