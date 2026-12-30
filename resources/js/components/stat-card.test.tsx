// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import MoneyAmount from './money-amount';
import StatCard, { StatCardGrid } from './stat-card';
import { Wallet } from '@/components/icons';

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

        expect(tile).toHaveClass(
            'size-7',
            'sm:size-8',
            'rounded-lg',
            'bg-success-subtle',
        );
    });

    it('has one look, the compact Store updates card, wherever it is used', () => {
        render(<StatCard label="Behind" value="30" />);

        const figure = screen.getByText('30');
        const card = figure.closest('[data-slot=card]');

        expect(figure).toHaveClass('text-lg', 'sm:text-xl', 'leading-[26px]');
        expect(figure).not.toHaveClass('leading-none');
        expect(figure).not.toHaveClass('text-2xl');
        expect(card).toHaveClass('py-3', 'sm:py-4');
        expect(card).not.toHaveClass('sm:py-5');
    });

    it('is 120px whatever it holds: three lines of label room (four on a phone), one figure line', () => {
        render(
            <StatCard
                label="Profit credited to your wallet"
                value="৳0.00"
                change={{ label: 'Up 12%', direction: 'up' }}
                hint="Previous period: ৳0.00"
            />,
        );

        const label = screen.getByText('Profit credited to your wallet');
        const line = screen.getByRole('definition');

        expect(label.closest('dt')).toHaveClass('h-16', 'sm:h-[54px]');
        expect(label).toHaveClass('line-clamp-4', 'sm:line-clamp-3');
        expect(label).not.toHaveClass('hyphens-auto');
        expect(line).toHaveClass('h-[26px]');
        expect(line).toHaveTextContent('Up 12%');
        const hint = screen.getByText('Previous period: ৳0.00');

        expect(hint).toHaveAttribute('title', 'Previous period: ৳0.00');
        expect(hint).toHaveClass(
            'line-clamp-2',
            'text-[11px]',
            'leading-[13px]',
        );
        expect(hint).not.toHaveClass('sm:text-xs');
        // Never narrower than its longest word, and never at the figure's
        // cost: with no room beside the figure it wraps into the line above.
        expect(hint).toHaveClass('min-w-min', 'max-w-max', 'flex-1');
        expect(line).toHaveClass('flex-wrap-reverse', 'content-start');
    });

    it('gives a status in words more lines instead of cutting it, and keeps a figure on one', () => {
        render(
            <>
                <StatCard label="Order status" value="Partially delivered" />
                <StatCard label="Payment" value="Needs reconciliation" />
                <StatCard label="Sales" value="৳1,250.00" />
            </>,
        );

        const words = screen.getByText('Partially delivered');

        // 3 + 20 + 3px: one line of words stands exactly as high as a figure.
        expect(words).toHaveClass('line-clamp-3', 'py-[3px]', 'leading-5');
        expect(words).not.toHaveClass('truncate');
        expect(words).toHaveAttribute('title', 'Partially delivered');

        // The longest step down as well, where cards are narrowest.
        expect(screen.getByText('Needs reconciliation')).toHaveClass(
            'max-sm:text-sm',
            'lg:max-xl:text-sm',
        );

        expect(screen.getByText('৳1,250.00')).toHaveClass(
            'truncate',
            'leading-[26px]',
        );
    });

    it('presses in under the finger when it opens something', () => {
        render(
            <a href="/wallet">
                <StatCard label="Wallet" value="3" />
            </a>,
        );

        expect(screen.getByText('3').closest('[data-slot=card]')).toHaveClass(
            'in-[a]:active:scale-[0.98]',
        );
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
