// @vitest-environment jsdom

import { act, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            translations: {
                common: {
                    table: { showing: 'Showing :from to :to of :total' },
                },
                orders: { page: 'Page :current of :last' },
            },
        },
    }),
}));

const { default: PagedList } = await import('./paged-list');

const pagedListItems = (count: number) =>
    Array.from({ length: count }, (_, index) => `Entry ${index + 1}`);

function renderPagedList(count: number, perPage?: number) {
    return render(
        <PagedList
            items={pagedListItems(count)}
            perPage={perPage}
            pageKey="history_page"
        >
            {(rows) => (
                <ul>
                    {rows.map((row) => (
                        <li key={row}>{row}</li>
                    ))}
                </ul>
            )}
        </PagedList>,
    );
}

afterEach(() => {
    window.history.replaceState(null, '', '/');
});

describe('a list shown a page at a time', () => {
    it('shows only the first page of rows', () => {
        renderPagedList(25);

        expect(screen.getAllByRole('listitem')).toHaveLength(10);
        expect(screen.getByText('Entry 1')).toBeInTheDocument();
        expect(screen.getByText('Entry 10')).toBeInTheDocument();
        expect(screen.queryByText('Entry 11')).not.toBeInTheDocument();
        expect(screen.getByText('Showing 1 to 10 of 25')).toBeInTheDocument();
    });

    it('draws no footer when the list fits on one page', () => {
        renderPagedList(10);

        expect(screen.getAllByRole('listitem')).toHaveLength(10);
        expect(screen.queryByText(/Showing/)).not.toBeInTheDocument();
        expect(screen.queryByRole('navigation')).not.toBeInTheDocument();
    });

    it('honours its own page size', () => {
        renderPagedList(12, 5);

        expect(screen.getAllByRole('listitem')).toHaveLength(5);
        expect(screen.getByText('Showing 1 to 5 of 12')).toBeInTheDocument();
    });

    it('moves to another page and keeps it in the address', () => {
        window.history.replaceState({ page: 'kept' }, '', '/wallet?tab=rules');

        renderPagedList(25);

        act(() => {
            screen.getByRole('button', { name: 'Next page' }).click();
        });

        expect(screen.getByText('Entry 11')).toBeInTheDocument();
        expect(screen.queryByText('Entry 1')).not.toBeInTheDocument();
        expect(window.location.search).toBe('?tab=rules&history_page=2');
        // Inertia's own record of the visit survives the change.
        expect(window.history.state).toEqual({ page: 'kept' });

        act(() => {
            screen.getByRole('button', { name: '3' }).click();
        });

        expect(screen.getAllByRole('listitem')).toHaveLength(5);
        expect(screen.getByText('Entry 25')).toBeInTheDocument();
        expect(window.location.search).toBe('?tab=rules&history_page=3');

        act(() => {
            screen.getByRole('button', { name: '1' }).click();
        });

        expect(screen.getByText('Entry 1')).toBeInTheDocument();
        expect(window.location.search).toBe('?tab=rules');
    });

    it('opens on the page the address names', () => {
        window.history.replaceState(null, '', '/wallet?history_page=2');

        renderPagedList(25);

        expect(screen.getByText('Entry 11')).toBeInTheDocument();
        expect(screen.queryByText('Entry 10')).not.toBeInTheDocument();
        expect(screen.getByText('Showing 11 to 20 of 25')).toBeInTheDocument();
    });

    it('shows the last page when the address names one past the end', () => {
        window.history.replaceState(null, '', '/wallet?history_page=9');

        renderPagedList(25);

        expect(screen.getAllByRole('listitem')).toHaveLength(5);
        expect(screen.getByText('Showing 21 to 25 of 25')).toBeInTheDocument();
    });

    it('shows the first page when the address names nonsense', () => {
        window.history.replaceState(null, '', '/wallet?history_page=-3');

        renderPagedList(25);

        expect(screen.getByText('Entry 1')).toBeInTheDocument();
        expect(screen.getByText('Showing 1 to 10 of 25')).toBeInTheDocument();
    });
});
