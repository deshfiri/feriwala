// @vitest-environment jsdom

import {
    cleanup,
    fireEvent,
    render,
    screen,
    within,
} from '@testing-library/react';
import type { ComponentProps } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The list is the computer's table, not a phone's cards.
window.matchMedia = vi.fn().mockReturnValue({
    matches: false,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
}) as unknown as typeof window.matchMedia;

/** What the page asks the server for, and which of its parts it reloads. */
const { asked } = vi.hoisted(() => ({ asked: vi.fn() }));

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Link: ({
            href,
            children,
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url },
                children as never,
            ),
        router: { get: vi.fn(), on: () => () => {} },
        usePage: () => ({
            props: { translations: {}, locale: { current: 'en' } },
        }),
    };
});

vi.mock('@/hooks/use-table-query', () => ({
    useTableQuery: ({ only = [] }: { only?: string[] } = {}) => ({
        search: '',
        setSearch: vi.fn(),
        sort: null,
        toggleSort: vi.fn(),
        setFilter: (key: string, value: unknown) =>
            asked({ [key]: value }, only),
        setFilters: (next: Record<string, unknown>) => asked(next, only),
        goToPage: vi.fn(),
        clearAll: vi.fn(),
        getFilter: () => undefined,
    }),
}));

const { default: PlatformFees } = await import('./index');

type Props = ComponentProps<typeof PlatformFees>;
type FeeRecord = Props['records']['data'][number];

const EVERYTHING = ['figures', 'records', 'filters'];

/** As the server sends them on 27 December 2026, with nothing asked for. */
const filters: Props['filters'] = {
    period: 'all_time',
    from: null,
    to: '2026-12-27',
    previous_from: null,
    previous_to: null,
    partner: null,
    website: null,
    granularity: 'month',
    today: '2026-12-27',
    ranges: {
        this_month: { from: '2026-12-01', to: '2026-12-27' },
        all_time: { from: null, to: '2026-12-27' },
    },
    vendor: null,
    category: null,
    method: null,
    stage: null,
    type: null,
    search: null,
};

const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const figures = (
    collected: string,
    refunded: string,
    net: string,
    pending: string,
) => ({
    collected: money(collected),
    refunded: money(refunded),
    net: money(net),
    pending: money(pending),
});

const record = (changes: Partial<FeeRecord> = {}): FeeRecord => ({
    id: 'entry-1',
    type: 'collected',
    type_label: 'Collected',
    type_tone: 'success',
    at: '2026-12-10T10:00:00+06:00',
    on: { reference: 'ORD-261210-A', url: '/admin/orders/A' },
    charged: { name: 'Karim Traders', url: '/admin/accounts/K' },
    category_label: 'Partner Selling, cash on delivery',
    cause: null,
    products: money('1000.00'),
    percent: '1.50',
    amount: money('15.00'),
    given_back: false,
    transaction: { reference: 'TXN-1', url: '/admin/wallets/K' },
    ...changes,
});

const records = (...data: FeeRecord[]): Props['records'] => ({
    data,
    current_page: 1,
    last_page: 1,
    per_page: 25,
    from: data.length ? 1 : null,
    to: data.length || null,
    total: data.length,
});

const show = (changes: Partial<Props> = {}) =>
    render(
        <PlatformFees
            filters={filters}
            figures={{
                total: figures('930.00', '233.00', '697.00', '720.45'),
                categories: [
                    {
                        category: 'partner_cod',
                        label: 'Partner Selling, cash on delivery',
                        ...figures('60.00', '5.00', '55.00', '20.45'),
                    },
                    {
                        category: 'vendor',
                        label: 'Vendor',
                        ...figures('870.00', '228.00', '642.00', '700.00'),
                    },
                ],
            }}
            records={records(record())}
            choices={{
                partners: [{ value: 'K', label: 'Karim Traders' }],
                vendors: [{ value: 'V', label: 'Rahim Mills' }],
                categories: [{ value: 'vendor', label: 'Vendor' }],
                methods: [{ value: 'cod', label: 'Cash on delivery' }],
                stages: [{ value: 'delivered', label: 'Delivered' }],
            }}
            {...changes}
        />,
    );

/** The filters above the figures, which narrow the whole page. */
const bar = () => within(screen.getByRole('group', { name: /filters.title/ }));

const choose = (box: HTMLElement, option: RegExp) => {
    fireEvent.click(box);
    fireEvent.mouseDown(screen.getByRole('option', { name: option }));
};

beforeEach(() => asked.mockClear());
afterEach(cleanup);

describe('the Platform fees report', () => {
    it('shows each category beside all of them together', () => {
        show();

        const row = (name: RegExp) =>
            screen
                .getByRole('rowheader', { name })
                .closest('tr')!
                .textContent!.match(/৳[\d,.]+/g);

        expect(row(/^Partner Selling/)).toEqual([
            '৳60.00',
            '৳5.00',
            '৳55.00',
            '৳20.45',
        ]);
        expect(row(/report.total$/)).toEqual([
            '৳930.00',
            '৳233.00',
            '৳697.00',
            '৳720.45',
        ]);
    });

    it('leaves the categories out when only one is asked for, as the cards say the same', () => {
        show({
            figures: {
                total: figures('870.00', '228.00', '642.00', '700.00'),
                categories: [
                    {
                        category: 'vendor',
                        label: 'Vendor',
                        ...figures('870.00', '228.00', '642.00', '700.00'),
                    },
                ],
            },
        });

        expect(screen.queryByRole('rowheader')).toBeNull();
        expect(screen.getByText('৳870.00')).toBeInTheDocument();
    });

    it('shows a fee given back with a minus, its reason, and its transaction', () => {
        show({
            records: records(
                record({
                    type: 'refunded',
                    type_label: 'Refunded',
                    type_tone: 'neutral',
                    cause: 'Products came back',
                    amount: money('5.00'),
                    given_back: true,
                    transaction: { reference: 'TXN-2', url: null },
                }),
            ),
        });

        const row = screen
            .getByRole('link', { name: 'ORD-261210-A' })
            .closest('tr')!;

        expect(row).toHaveTextContent(/[-−]\s?৳5\.00/);
        expect(row).toHaveTextContent('Products came back');
        // A reader who may not open the wallet still sees its number.
        expect(within(row).getByText('TXN-2')).toBeInTheDocument();
        expect(within(row).queryByRole('link', { name: 'TXN-2' })).toBeNull();
    });

    it('narrows everything to one partner or one vendor, never both', () => {
        show();

        choose(bar().getByRole('combobox', { name: /charged/ }), /Karim/);
        expect(asked).toHaveBeenLastCalledWith(
            { partner: 'K', vendor: undefined },
            EVERYTHING,
        );

        choose(bar().getByRole('combobox', { name: /charged/ }), /Rahim/);
        expect(asked).toHaveBeenLastCalledWith(
            { partner: undefined, vendor: 'V' },
            EVERYTHING,
        );
    });

    it('writes a long name out in the picker, on as many lines as it needs', () => {
        show();

        fireEvent.click(bar().getByRole('combobox', { name: /charged/ }));

        const name = within(
            screen.getByRole('option', { name: /Karim/ }),
        ).getByText(/Karim/);

        expect(name).toHaveClass('break-words');
        expect(name).not.toHaveClass('truncate');
    });

    it('narrows everything by category, payment and status, and only the list by record', () => {
        show();

        const pick = (name: RegExp, value: string) =>
            fireEvent.change(screen.getByRole('combobox', { name }), {
                target: { value },
            });

        pick(/report.category$/, 'vendor');
        expect(asked).toHaveBeenLastCalledWith(
            { category: 'vendor' },
            EVERYTHING,
        );
        pick(/filters.method$/, 'cod');
        expect(asked).toHaveBeenLastCalledWith({ method: 'cod' }, EVERYTHING);
        pick(/filters.stage$/, 'delivered');
        expect(asked).toHaveBeenLastCalledWith(
            { stage: 'delivered' },
            EVERYTHING,
        );
        pick(/columns.type$/, 'pending');
        expect(asked).toHaveBeenLastCalledWith({ type: 'pending' }, [
            'records',
            'filters',
        ]);
    });

    it('takes a period, and leaves the address clean for all time', () => {
        show();

        const apply = (preset: string) => {
            fireEvent.click(
                document.querySelector('[data-test="period-trigger"]')!,
            );
            fireEvent.click(
                document.querySelector(`[data-period="${preset}"]`)!,
            );
            fireEvent.click(
                screen.getByRole('button', { name: /filters.apply$/ }),
            );
        };

        apply('this_month');
        expect(asked).toHaveBeenLastCalledWith(
            { period: 'this_month', from: undefined, to: undefined },
            EVERYTHING,
        );
        apply('all_time');
        expect(asked).toHaveBeenLastCalledWith(
            { period: undefined, from: undefined, to: undefined },
            EVERYTHING,
        );
    });

    it('says there are none yet, or that none match', () => {
        show({ records: records() });
        expect(screen.getByText(/report.empty$/)).toBeInTheDocument();
        cleanup();

        show({
            records: records(),
            filters: { ...filters, category: 'vendor' },
        });
        expect(screen.getByText(/report.empty_filtered$/)).toBeInTheDocument();
    });
});
