// @vitest-environment jsdom

import { act, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Column, Paginator } from '@/types';

const listeners = vi.hoisted(
    () => new Map<string, Set<(event: unknown) => void>>(),
);

vi.mock('@inertiajs/react', () => ({
    router: {
        get: vi.fn(),
        on: (name: string, listener: (event: unknown) => void) => {
            const all = listeners.get(name) ?? new Set();
            all.add(listener);
            listeners.set(name, all);

            return () => all.delete(listener);
        },
    },
    usePage: () => ({ props: { translations: {} } }),
}));

const { default: DataTable } = await import('./data-table');

type Row = { id: string; reference: string };

const paginator = (data: Row[]): Paginator<Row> => ({
    data,
    current_page: 1,
    last_page: 1,
    per_page: 25,
    from: data.length > 0 ? 1 : null,
    to: data.length,
    total: data.length,
});
const columns: Column<Row>[] = [
    { key: 'reference', header: 'Reference', cell: (row) => row.reference },
];
const list = (data: Row[]) => (
    <DataTable
        columns={columns}
        paginator={paginator(data)}
        rowKey={(row) => row.id}
    />
);

const say = (name: string, path: string, more = {}) =>
    act(() =>
        listeners.get(name)?.forEach((listener) =>
            listener({
                detail: {
                    visit: {
                        method: 'get',
                        prefetch: false,
                        url: new URL(path, window.location.origin),
                        ...more,
                    },
                },
            }),
        ),
    );
const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));
const bones = () => document.querySelector('tbody[data-skeleton]');

describe('a list waiting for other rows', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        window.history.replaceState(null, '', '/orders');
    });

    afterEach(() => vi.useRealTimers());

    it('turns only the rows to bars, as many as there were, under the same headings', async () => {
        const { rerender } = render(
            list([
                { id: 'a', reference: 'ORD-1' },
                { id: 'b', reference: 'ORD-2' },
            ]),
        );

        say('start', '/orders?search=rahim');
        await wait(260);

        expect(bones()?.querySelectorAll('tr')).toHaveLength(2);
        expect(screen.queryByText('ORD-1')).not.toBeInTheDocument();
        // What is not about to change stays as it was.
        expect(
            screen.getByRole('columnheader', { name: 'Reference' }),
        ).toBeInTheDocument();
        expect(
            screen.getByLabelText('common.table.search_placeholder'),
        ).toBeEnabled();
        expect(screen.getByRole('status')).toHaveTextContent(
            'common.table.loading',
        );

        rerender(list([{ id: 'c', reference: 'ORD-3' }]));
        say('finish', '/orders?search=rahim');

        expect(bones()).toBeNull();
        expect(
            within(screen.getByRole('table')).getByText('ORD-3'),
        ).toBeInTheDocument();
    });

    it('does nothing for an answer that comes quickly', async () => {
        render(list([{ id: 'a', reference: 'ORD-1' }]));

        say('start', '/orders?search=rahim');
        await wait(200);
        say('finish', '/orders?search=rahim');
        await wait(1000);

        expect(bones()).toBeNull();
        expect(screen.getByText('ORD-1')).toBeInTheDocument();
    });

    it('never covers rows that are still right: a refresh, a hover, another page', async () => {
        render(list([{ id: 'a', reference: 'ORD-1' }]));

        say('start', '/orders');
        say('start', '/orders?page=2', { prefetch: true });
        say('start', '/orders?page=2', { method: 'post' });
        say('start', '/customers?page=2');
        await wait(1000);

        expect(bones()).toBeNull();
        expect(screen.getByText('ORD-1')).toBeInTheDocument();
    });

    it('leaves an empty list as it is', async () => {
        render(list([]));

        say('start', '/orders?search=rahim');
        await wait(1000);

        expect(document.querySelector('[data-skeleton]')).toBeNull();
    });
});
