// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import ListEmptyState from '@/components/data-table/list-empty-state';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, replacements?: Record<string, string>) =>
            replacements ? `${key} ${replacements.search}` : key,
    }),
}));

afterEach(() => window.history.replaceState({}, '', '/'));

it('says the list is empty when nothing was searched for', () => {
    window.history.replaceState({}, '', '/withdrawals?status=paid&search=%20');
    render(<ListEmptyState title="No withdrawals yet" />);

    expect(screen.getByText('No withdrawals yet')).toBeInTheDocument();
});

it('says what was searched for and not found, never that there is nothing yet', () => {
    window.history.replaceState({}, '', '/withdrawals?search=WDR-99');
    render(<ListEmptyState title="No withdrawals yet" />);

    expect(screen.queryByText('No withdrawals yet')).not.toBeInTheDocument();
    expect(screen.getByText('common.table.nothing_found')).toBeInTheDocument();
    expect(
        screen.getByText('common.table.nothing_found_help WDR-99'),
    ).toBeInTheDocument();
});
