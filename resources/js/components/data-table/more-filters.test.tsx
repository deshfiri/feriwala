// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import MoreFilters from './more-filters';

const phone = vi.hoisted(() => ({ cards: false }));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, number>) =>
            values ? `${key} ${values.count}` : key,
        locale: 'en',
    }),
}));
vi.mock('./use-card-mode', () => ({ useCardMode: () => phone.cards }));

describe('MoreFilters', () => {
    afterEach(() => {
        cleanup();
        phone.cards = false;
    });

    it('keeps its filters behind the button until it is pressed', () => {
        render(<MoreFilters active={0}>From</MoreFilters>);
        const button = screen.getByRole('button');

        expect(screen.queryByText('From')).toBeNull();
        fireEvent.click(button);
        expect(screen.getByText('From')).toBeTruthy();
        expect(button.getAttribute('aria-expanded')).toBe('true');
    });

    it('is open from the start, and says how many are on, when one is in force', () => {
        render(<MoreFilters active={2}>From</MoreFilters>);

        expect(screen.getByText('From')).toBeTruthy();
        expect(screen.getByText('common.table.filters_active 2')).toBeTruthy();
    });

    it('shows them without a button in the filter sheet of a phone', () => {
        phone.cards = true;
        render(<MoreFilters active={0}>From</MoreFilters>);

        expect(screen.getByText('From')).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
    });
});
