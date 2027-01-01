// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { Column, Paginator } from '@/types';

/**
 * Below `md` the table is a list of cards. `useCardMode` reads
 * `window.matchMedia` the first time it runs, so the stand-in has to be in
 * place before the table is imported; `phone` decides what it answers.
 */
let phone = true;
const widthListeners = new Set<() => void>();

window.matchMedia = vi.fn().mockImplementation(() => ({
    get matches() {
        return phone;
    },
    addEventListener: (_type: string, listener: () => void) =>
        widthListeners.add(listener),
    removeEventListener: (_type: string, listener: () => void) =>
        widthListeners.delete(listener),
}));

const { visited } = vi.hoisted(() => ({ visited: vi.fn() }));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        router: { get: vi.fn(), on: () => () => {} },
        usePage: () => ({
            props: {
                translations: {
                    access: { roles: { select_all: 'Select all' } },
                    common: {
                        actions: { filter: 'Filter' },
                        table: {
                            showing: 'Showing :from to :to of :total',
                            no_results: 'No results match your filters.',
                        },
                    },
                    orders: { page: 'Page :current of :last' },
                },
            },
        }),
        // An Inertia link: a real anchor whose click is a visit.
        Link: ({ href, children }: { href: string; children?: unknown }) =>
            createElement(
                'a',
                {
                    href,
                    onClick: (event: Event) => {
                        event.preventDefault();
                        visited(href);
                    },
                },
                children as never,
            ),
    };
});

const { Link } = await import('@inertiajs/react');
const { default: DataTable } = await import('./data-table');
const { cardLayout } = await import('./data-table-card');
const { default: MoreFilters } = await import('./more-filters');
const { default: TablePagination } = await import('./table-pagination');

type Row = {
    id: string;
    reference: string;
    account: string;
    amount: string;
    status: string;
    created: string;
};

const rows: Row[] = [
    {
        id: 'a',
        reference: 'PAY-001',
        account: 'Rumi Traders',
        amount: '৳6,500.00',
        status: 'Paid',
        created: '15 Dec 2026',
    },
    {
        id: 'b',
        reference: 'PAY-002',
        account: 'Karim Stores',
        amount: '৳2,500.00',
        status: 'Draft',
        created: '14 Dec 2026',
    },
];

const paginator = (data: Row[] = rows): Paginator<Row> => ({
    data,
    current_page: 1,
    last_page: 1,
    per_page: 25,
    from: data.length > 0 ? 1 : null,
    to: data.length > 0 ? data.length : null,
    total: data.length,
});

const columns: Column<Row>[] = [
    {
        key: 'reference',
        header: 'Reference',
        cell: (row) => (
            <Link href={`/payments/${row.id}`}>{row.reference}</Link>
        ),
    },
    { key: 'account', header: 'Account', cell: (row) => row.account },
    {
        key: 'amount',
        header: 'Amount',
        align: 'end',
        cell: (row) => row.amount,
    },
    { key: 'status', header: 'Status', cell: (row) => row.status },
    {
        key: 'created',
        header: 'Created',
        priority: 'secondary',
        cell: (row) => row.created,
    },
    {
        key: 'note',
        header: 'Note',
        priority: 'tertiary',
        cell: () => 'internal note',
    },
    {
        key: 'actions',
        header: '',
        alwaysVisible: true,
        align: 'end',
        cell: (row) => <button type="button">Refund {row.reference}</button>,
    },
];

const keys = (list: Column<Row>[]) => list.map((column) => column.key);

const setWidth = (isPhone: boolean) =>
    act(() => {
        phone = isPhone;
        widthListeners.forEach((listener) => listener());
    });

beforeEach(() => {
    phone = true;
    visited.mockClear();
});

describe('cardLayout', () => {
    it('reads a card out of the columns when the screen gives no hints', () => {
        const layout = cardLayout(columns);

        expect(keys(layout.title)).toEqual(['reference']);
        // The key figure beside the heading, the status pill under it.
        expect(keys(layout.aside)).toEqual(['amount']);
        expect(keys(layout.badges)).toEqual(['status']);
        // Tertiary columns only show on a wide screen, so not on a phone.
        expect(keys(layout.fields)).toEqual(['account', 'created']);
        expect(keys(layout.actions)).toEqual(['actions']);
    });

    it('keeps a bare count on a labelled line, not beside the heading', () => {
        const quantity: Column<Row> = {
            key: 'quantity',
            header: 'Quantity',
            align: 'end',
            cell: (row) => (row.id === 'a' ? 3 : '১২'),
        };
        const layout = cardLayout(
            [columns[0], quantity, ...columns.slice(1)],
            rows,
        );

        // "3" beside the heading says nothing; the amount after it does.
        expect(keys(layout.aside)).toEqual(['amount']);
        expect(keys(layout.fields)).toContain('quantity');
    });

    it('keeps the status under the heading even with nothing beside it', () => {
        const layout = cardLayout(
            columns.filter((column) => column.key !== 'amount'),
        );

        // A long status beside a name would leave the name no room.
        expect(layout.aside).toEqual([]);
        expect(keys(layout.badges)).toEqual(['status']);
    });

    it('lets a column hint replace the defaults', () => {
        const layout = cardLayout<Row>(
            columns.map((column) => {
                switch (column.key) {
                    case 'reference':
                        return { ...column, card: 'field' as const };
                    case 'account':
                        return { ...column, card: 'title' as const };
                    case 'amount':
                        return { ...column, card: 'hidden' as const };
                    case 'status':
                        return { ...column, card: 'aside' as const };
                    case 'note':
                        return { ...column, card: 'field' as const };
                    default:
                        return column;
                }
            }),
        );

        expect(keys(layout.title)).toEqual(['account']);
        expect(keys(layout.aside)).toEqual(['status']);
        expect(layout.badges).toEqual([]);
        expect(keys(layout.fields)).toEqual(['reference', 'created', 'note']);
    });
});

describe('DataTable on a phone', () => {
    it('shows each row as a card instead of a table that scrolls sideways', () => {
        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
            />,
        );

        expect(screen.queryByRole('table')).not.toBeInTheDocument();

        const cards = document.querySelectorAll(
            '[data-slot="data-table-card"]',
        );
        expect(cards).toHaveLength(2);

        const first = within(cards[0] as HTMLElement);
        expect(first.getByRole('link', { name: 'PAY-001' })).toBeVisible();
        expect(first.getByText('৳6,500.00')).toBeInTheDocument();
        expect(first.getByText('Paid')).toBeInTheDocument();
        // A label-and-value line per remaining column, as a description list.
        expect(first.getByText('Account').tagName).toBe('DT');
        expect(first.getByText('Rumi Traders').closest('dd')).not.toBeNull();
        expect(first.queryByText('internal note')).not.toBeInTheDocument();
        expect(
            first.getByRole('button', { name: 'Refund PAY-001' }),
        ).toBeInTheDocument();
    });

    it('has the search and the filter button on one line', () => {
        const { container } = render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                filters={<select aria-label="State" />}
            />,
        );

        expect(
            container.querySelector('[data-slot="data-table-toolbar"]'),
        ).toHaveClass('max-md:flex-nowrap');
        expect(
            container.querySelector('[data-slot="data-table-search"]'),
        ).toHaveClass('min-w-0', 'flex-1');
        expect(
            screen.getByRole('button', { name: 'Filter' }).parentElement,
        ).toHaveClass('shrink-0');
    });

    it('opens the row when the card itself is tapped, but not from its controls', () => {
        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
            />,
        );

        const card = within(
            document.querySelector(
                '[data-slot="data-table-card"]',
            ) as HTMLElement,
        );

        fireEvent.click(card.getByRole('button', { name: 'Refund PAY-001' }));
        expect(visited).not.toHaveBeenCalled();

        fireEvent.click(card.getByText('Rumi Traders'));
        expect(visited).toHaveBeenCalledExactlyOnceWith('/payments/a');
    });

    it('keeps rows selectable, one at a time or the whole page', () => {
        const onChange = vi.fn();

        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                selection={{ selected: new Set(['b']), onChange }}
            />,
        );

        const boxes = screen.getAllByRole('checkbox', { name: 'Select row' });
        expect(boxes).toHaveLength(2);
        expect(boxes[1]).toBeChecked();

        fireEvent.click(boxes[0]);
        expect(onChange).toHaveBeenLastCalledWith(new Set(['b', 'a']));
        // Ticking a box is not a tap on the card.
        expect(visited).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('checkbox', { name: 'Select all' }));
        expect(onChange).toHaveBeenLastCalledWith(new Set(['b', 'a']));
    });

    it('moves the filters into a sheet behind one button', () => {
        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                filters={
                    <select aria-label="Status">
                        <option value="">Any status</option>
                    </select>
                }
                activeFilters={2}
            />,
        );

        // Not inline, and no column menu: a card shows what it shows.
        expect(
            screen.queryByRole('combobox', { name: 'Status' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: 'Columns' }),
        ).not.toBeInTheDocument();

        const trigger = screen.getByRole('button', { name: 'Filter 2' });
        fireEvent.click(trigger);

        const sheet = screen.getByRole('dialog', { name: 'Filter' });
        expect(
            within(sheet).getByRole('combobox', { name: 'Status' }),
        ).toBeInTheDocument();
        expect(
            within(sheet).getByText('Showing 1 to 2 of 2'),
        ).toBeInTheDocument();
    });

    it('builds no card when the screen draws its own', () => {
        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                renderCard={(row) => <p>Own card {row.reference}</p>}
            />,
        );

        expect(screen.getByText('Own card PAY-001')).toBeInTheDocument();
        expect(
            document.querySelector('[data-slot="data-table-card"]'),
        ).toBeNull();
    });
});

describe('DataTable with tiles only', () => {
    it('shows each row as its own tile at every width, with no table and no view switch', () => {
        phone = false;

        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                tilesOnly
                renderTile={(row) => <p>Tile {row.reference}</p>}
            />,
        );

        expect(screen.getByText('Tile PAY-001')).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
        expect(screen.queryByRole('group')).not.toBeInTheDocument();
    });
});

describe('DataTable from md up', () => {
    it('is the table, with its filters inline, as before', () => {
        phone = false;

        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                filters={
                    <select aria-label="Status">
                        <option value="">Any status</option>
                    </select>
                }
            />,
        );

        expect(screen.getByRole('table')).toBeInTheDocument();
        expect(
            document.querySelector('[data-slot="data-table-card"]'),
        ).toBeNull();
        expect(
            screen.getByRole('combobox', { name: 'Status' }),
        ).toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /Filter/ }),
        ).not.toBeInTheDocument();
    });

    it('follows the screen when it narrows to a phone', () => {
        phone = false;

        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
            />,
        );

        expect(screen.getByRole('table')).toBeInTheDocument();

        setWidth(true);

        expect(screen.queryByRole('table')).not.toBeInTheDocument();
        expect(
            document.querySelectorAll('[data-slot="data-table-card"]'),
        ).toHaveLength(2);
    });
});

describe('DataTable column choices', () => {
    beforeEach(() => {
        phone = false;
        sessionStorage.clear();
    });

    const table = () =>
        render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                caption="Payments"
            />,
        );

    it('keeps the columns someone hid when the table is opened again', () => {
        const { unmount } = table();

        fireEvent.keyDown(screen.getByRole('button', { name: /columns/i }), {
            key: 'Enter',
        });
        fireEvent.click(
            screen.getByRole('menuitemcheckbox', { name: 'Account' }),
        );

        expect(
            screen.queryByRole('columnheader', { name: 'Account' }),
        ).not.toBeInTheDocument();

        // Opened again — Back from a row, which mounts the list afresh.
        unmount();
        table();

        expect(
            screen.queryByRole('columnheader', { name: 'Account' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('columnheader', { name: 'Status' }),
        ).toBeInTheDocument();
    });

    it('marks the box the table scrolls in, so Back restores it', () => {
        table();

        expect(
            document.querySelector('[data-slot="data-table-scroll"]'),
        ).toHaveAttribute('scroll-region');
    });
});

describe('the hint in the search box', () => {
    it('is the box’s name, and says the rest on hover where there is more', () => {
        const list = (searchHelp?: string) => (
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                searchPlaceholder="Order or customer"
                searchHelp={searchHelp}
            />
        );
        const { rerender } = render(list());

        const box = screen.getByRole('searchbox', {
            name: 'Order or customer',
        });
        expect(box).not.toHaveAttribute('title');

        rerender(list('Order, store reference, customer or phone'));

        expect(box).toHaveAttribute('placeholder', 'Order or customer');
        expect(box).toHaveAttribute(
            'title',
            'Order, store reference, customer or phone',
        );
        expect(box).toHaveAccessibleName(
            'Order, store reference, customer or phone',
        );
    });
});

describe('the board of a list', () => {
    it('is the top of the list’s own card, over the search', () => {
        const { container } = render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                board={<div data-test="board" />}
            />,
        );

        const card = container.firstElementChild!;
        const board = card.querySelector('[data-test="board"]')!;

        expect(card).toHaveClass('rounded-xl', 'border');
        expect(board.parentElement).toBe(card);
        expect(board.nextElementSibling).toHaveAttribute(
            'data-slot',
            'data-table-toolbar',
        );
    });
});

/**
 * The filters stand beside the search when all of them fit, else together on the
 * next line (owner, 2026-12-31); the buttons at the end stay on the first.
 */
describe('the line over a list', () => {
    beforeEach(() => {
        phone = false;
    });

    it('holds the search and every filter together, before the buttons', () => {
        const { container } = render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                filters={
                    <div className="flex flex-wrap gap-2">
                        <select aria-label="State" />
                        <select aria-label="Package" />
                        <select aria-label="Wallet" />
                    </div>
                }
                actions={<button type="button">Export</button>}
            />,
        );
        const line = container.querySelector(
            '[data-slot="data-table-controls"]',
        )!;

        expect(line.firstElementChild).toHaveAttribute(
            'data-slot',
            'data-table-search',
        );
        expect(line.querySelectorAll('select')).toHaveLength(3);
        expect(line.nextElementSibling).toContainElement(
            screen.getByRole('button', { name: 'Export' }),
        );
    });

    it('opens the less used filters on a line of their own, outside the others', () => {
        const { container } = render(
            <DataTable
                columns={columns}
                paginator={paginator()}
                rowKey={(row) => row.id}
                filters={
                    <>
                        <select aria-label="State" />
                        <MoreFilters active={0}>
                            <input aria-label="From" />
                        </MoreFilters>
                    </>
                }
            />,
        );

        fireEvent.click(container.querySelector('[data-test="more-filters"]')!);

        const from = screen.getByLabelText('From');
        // Inside their line it would count as wide, and send them to the next.
        expect(from.closest('[data-slot="data-table-filters"]')).toBeNull();
        expect(
            from.closest('[data-slot="data-table-under-filters"]')
                ?.parentElement,
        ).toBe(container.querySelector('[data-slot="data-table-toolbar"]'));
    });

    it('moves the filters as one, and never makes the search small for them', () => {
        const styles = readFileSync('resources/css/app.css', 'utf8');
        const rule = (selector: RegExp) =>
            Array.from(styles.matchAll(/([^{}]+)\{([^{}]*)\}/g)).filter(
                ([, name]) => selector.test(name.trim()),
            );
        const [box] = rule(/(^|\/)\s*\[data-slot='data-table-filters'\]$/);
        const search = rule(/data-table-filters[^]*data-table-search'\]$/);

        expect(box[2]).toMatch(/display: flex/);
        // Always on a line of their own is what it was before.
        expect(box[2]).not.toMatch(/flex-basis:\s*100%/);
        expect(search).toHaveLength(1);
        expect(search[0][2]).toContain('min-width: 20rem');
        // A `:has()` in a `:has()` makes a browser drop the whole rule.
        expect(search[0][1].match(/:has\(/g)).toHaveLength(1);
    });
});

describe('TablePagination', () => {
    it('says which page of how many, between previous and next', () => {
        const onPageChange = vi.fn();

        render(
            <TablePagination
                paginator={{
                    ...paginator(),
                    current_page: 2,
                    last_page: 3,
                    from: 26,
                    to: 50,
                    total: 60,
                }}
                onPageChange={onPageChange}
            />,
        );

        const nav = screen.getByRole('navigation', { name: 'Pagination' });
        expect(within(nav).getByText('Page 2 of 3')).toBeInTheDocument();
        expect(screen.getByText('Showing 26 to 50 of 60')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Previous page' }));
        fireEvent.click(screen.getByRole('button', { name: 'Next page' }));
        expect(onPageChange.mock.calls).toEqual([[1], [3]]);
    });
});
