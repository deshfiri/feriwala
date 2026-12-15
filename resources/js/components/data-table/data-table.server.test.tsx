// @vitest-environment node

import { renderToString } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import type { Column, Paginator } from '@/types';

vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn(), on: () => () => {} },
    usePage: () => ({ props: { translations: {} } }),
}));

const { default: DataTable } = await import('./data-table');

type Row = { id: string; name: string };

const columns: Column<Row>[] = [
    { key: 'name', header: 'Name', cell: (row) => row.name },
];

const paginator: Paginator<Row> = {
    data: [{ id: 'a', name: 'Rumi Traders' }],
    current_page: 1,
    last_page: 1,
    per_page: 25,
    from: 1,
    to: 1,
    total: 1,
};

/**
 * A page rendered on the server does not know the screen it is going to. It
 * carries both the cards and the table, and the stylesheet shows the right
 * one from the first paint; the browser drops the other once it has the
 * width.
 */
describe('DataTable rendered on the server', () => {
    it('draws the cards and the table, filters inline and behind the button', () => {
        const html = renderToString(
            <DataTable
                columns={columns}
                paginator={paginator}
                rowKey={(row) => row.id}
                filters={<select aria-label="Status" />}
            />,
        );

        expect(html).toContain('data-slot="data-table-card"');
        expect(html).toContain('<table');
        // Inline from md up, hidden below it ...
        expect(html).toContain('class="contents max-md:hidden"');
        expect(html).toContain('aria-label="Status"');
        // ... where the Filter button stands in for them.
        expect(html).toContain('common.actions.filter');
    });
});
