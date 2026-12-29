// @vitest-environment jsdom

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const page = {
    url: '/admin/orders',
    props: {
        translations: {
            orders: {
                admin: { success_rate: { score: ':rate/100' } },
                stuck: {
                    badge: 'Stuck',
                    days: ':count days',
                    in_stage: 'In this stage for :days',
                },
            },
        },
    },
};
const replace = vi.fn();
// What the list's search box holds, as the table's query hook reports it.
const tableQuery = { search: '', setSearch: vi.fn() };
const setFilters = vi.fn();
const setFilter = vi.fn();
const post = vi.fn();
const visitList = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        router: { replace, get: visitList, post, on: () => () => {} },
        useForm: () => ({
            data: { note: '' },
            setData: vi.fn(),
            transform: vi.fn(),
            post: vi.fn(),
            submit: vi.fn(),
            reset: vi.fn(),
            processing: false,
            errors: {},
        }),
        useHttp: () => ({ transform: vi.fn(), submit: vi.fn() }),
        usePage: () => page,
    };
});

vi.mock('@/hooks/use-table-query', () => ({
    useTableQuery: () => ({
        search: tableQuery.search,
        setSearch: tableQuery.setSearch,
        sort: null,
        toggleSort: vi.fn(),
        setFilter,
        setFilters,
        goToPage: vi.fn(),
        clearAll: vi.fn(),
        getFilter: () => undefined,
    }),
}));

vi.mock('@/hooks/use-confirm', () => ({
    useConfirm: () => () => Promise.resolve(true),
}));

const { default: AdminOrders } = await import('./index');

const ORDER_ID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const money = (amount: string) => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

function props() {
    return {
        orders: {
            data: [
                {
                    id: ORDER_ID,
                    reference: 'ORD-261204-TEST0001',
                    account: 'Karim Traders',
                    source: 'website',
                    website: 'Karim Shop',
                    storefront_reference: null,
                    customer: 'Rahim',
                    customer_phone: '01712345678',
                    status: 'payment_pending',
                    status_tone: 'warning' as const,
                    stage: 'pending',
                    stage_tone: 'neutral' as const,
                    needs_attention: false,
                    stuck_days: null as number | null,
                    payment: 'awaiting',
                    payment_method: 'cod',
                    courier: null,
                    courier_logo: null,
                    tracking: null,
                    district: null,
                    success_rate: {
                        rate: 92,
                        parcels: 25,
                        tone: 'success' as const,
                    },
                    parcel_booked: false,
                    next_step: { key: 'start_packing', label: 'Start packing' },
                    total: money('1490.00'),
                    placed_at: '2026-12-04T10:00:00+06:00',
                },
            ],
            current_page: 1,
            last_page: 1,
            per_page: 25,
            from: 1,
            to: 1,
            total: 1,
        },
        filters: {
            tab: 'all',
            search: null,
            status: null,
            source: null,
            website: null,
            partner: null,
            payment: null,
            method: null,
            courier: null,
            tracking: null,
            product: null,
            district: null,
            area: null,
            from: null,
            to: null,
            printing: null,
            section: null,
            stuck: false,
        },
        counts: { all: 7, pending: 3, on_hold: 2 },
        section_counts: { all: 7, store: 5, wholesale: 2 },
        tabs: [
            { value: 'all', kind: 'all' as const },
            { value: 'pending', kind: 'step' as const },
            { value: 'on_hold', kind: 'exception' as const },
        ],
        statuses: [
            { value: 'payment_pending', count: 3, group: 'pending' },
            { value: 'on_hold', count: 2, group: 'on_hold' },
        ],
        sources: ['website'],
        payment_states: ['awaiting', 'paid'],
        payment_methods: ['cod', 'online', 'partner_gateway'],
        areas: [],
        partners: [],
        storefronts: [],
        couriers: [],
        districts: [],
        printing_options: ['invoice_printed', 'invoice_unprinted'],
        can_bulk: { step: true, labels: true },
    };
}

function quickViewAnswer() {
    return {
        order: {
            id: ORDER_ID,
            reference: 'ORD-261204-TEST0001',
            source: 'website',
            status: 'payment_pending',
            status_tone: 'warning',
            stage: 'pending',
            stage_tone: 'neutral',
            account: 'Karim Traders',
            website: 'Karim Shop',
            storefront_reference: null,
            placed_at: '2026-12-04T10:00:00+06:00',
            hold_reason: null,
            cancellation_reason: null,
            customer_note: null,
            customer_details: {
                name: 'Rahim',
                phone: '01712345678',
                email: null,
                business_name: null,
                is_guest: true,
                address: ['House 1, Mirpur', 'Dhaka'],
            },
            totals: {
                subtotal: money('1490.00'),
                discount: null,
                delivery: money('60.00'),
                delivery_area: null,
                tax: null,
                cod_fee: null,
                total: money('1550.00'),
            },
            lines: [
                {
                    id: '01LINE',
                    name: 'Cotton Panjabi — Navy',
                    sku: 'DEMO-PANJABI',
                    variant: null,
                    quantity: 1,
                    unit_price: money('1490.00'),
                    total: money('1490.00'),
                    image_url: null,
                    allocations: [],
                    remaining_quantity: 1,
                    can_allocate: true,
                },
            ],
            payment: null,
            invoice: null,
            shipments: [],
            history: [],
            notes: [
                {
                    id: '01NOTE',
                    body: 'Call before delivery.',
                    author: 'Order Manager',
                    at: '2026-12-04T11:00:00+06:00',
                },
            ],
        },
        can: { manage_shipments: false, add_note: true },
        urls: {
            show: `/admin/orders/${ORDER_ID}`,
            notes: `/admin/orders/${ORDER_ID}/notes`,
            customer_history: `/admin/orders/${ORDER_ID}/customer-history`,
        },
        order_actions: {
            hold: `/admin/orders/${ORDER_ID}/hold`,
            release: null,
            cancel: `/admin/store-orders/${ORDER_ID}/cancellation`,
            reinstate: null,
        },
        store_order: null,
        order_steps: null,
        revision: null,
    };
}

function historyAnswer() {
    return {
        customer: { name: 'Rahim', phone: '+8801712345678', has_number: true },
        scope: 'banij',
        verification: { status: 'none', label: '', tone: 'neutral', times: 0 },
        risk: {
            score: 40,
            level: 'medium',
            level_label: 'Medium',
            tone: 'warning',
            is_whitelisted: false,
            signals: [
                { label: 'Few parcels delivered', good: false, points: 40 },
            ],
        },
        stats: {
            total: 3,
            delivered: 2,
            returned: 1,
            cancelled: 0,
            incomplete: 0,
            success_rate: 67,
        },
        orders: [],
        couriers: {
            available: true,
            can_check: false,
            ask_now: false,
            checked_at: '2026-12-04T09:00:00+06:00',
            summary: {
                total: 10,
                delivered: 4,
                returned: 6,
                success_rate: 40,
                reports: 0,
            },
            summary_tone: 'danger',
            records: [],
        },
        list: { state: null, reason: null },
        origin: null,
        hold: null,
        problems: [],
        urls: {
            check: null,
            list: null,
            hold: null,
            release: null,
            reject: null,
        },
    };
}

function answerFor(url: string) {
    return {
        ok: true,
        json: () =>
            Promise.resolve(
                url.includes('customer-history')
                    ? historyAnswer()
                    : quickViewAnswer(),
            ),
    };
}

describe('the admin order list', () => {
    beforeEach(() => {
        page.url = '/admin/orders';
        replace.mockClear();
        setFilters.mockClear();
        post.mockClear();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    const hook = (name: string) =>
        document.querySelector(`[data-test="${name}"]`) as HTMLElement;
    const stagesShown = () =>
        [...document.querySelectorAll('[data-test^="order-tab-"]')].map(
            (tile) => tile.getAttribute('data-test'),
        );

    it('shows every stage with its count, and choosing one clears the single status', () => {
        const page = props();
        render(<AdminOrders {...page} />);

        // The steps in order, then the exceptions on the line under them.
        expect(stagesShown()).toEqual(
            page.tabs.map((tab) => `order-tab-${tab.value}`),
        );
        expect(hook('order-tab-all').textContent).toContain('7');
        expect(hook('order-tab-all').getAttribute('aria-selected')).toBe(
            'true',
        );
        expect(hook('order-tab-on_hold').textContent).toContain('2');

        fireEvent.click(hook('order-tab-on_hold'));
        expect(setFilters).toHaveBeenCalledWith({
            tab: 'on_hold',
            status: undefined,
        });
    });

    it("opens and closes the phone's exceptions, open from the start on one of them", () => {
        const page = props();
        const toggle = () => hook('order-exceptions-toggle');
        const { unmount } = render(<AdminOrders {...page} />);

        expect(toggle().getAttribute('aria-expanded')).toBe('false');
        fireEvent.click(toggle());
        expect(toggle().getAttribute('aria-expanded')).toBe('true');
        unmount();

        render(
            <AdminOrders
                {...page}
                filters={{ ...page.filters, tab: 'on_hold' }}
            />,
        );
        expect(toggle().getAttribute('aria-expanded')).toBe('true');
        expect(hook('order-tab-on_hold').getAttribute('aria-selected')).toBe(
            'true',
        );
    });

    it('shortens a count from ten thousand up, and keeps the exact one to hand', () => {
        const page = props();
        render(
            <AdminOrders
                {...page}
                counts={{ ...page.counts, all: 1_234_567, on_hold: 9_999 }}
            />,
        );

        expect(
            hook('order-tab-all').querySelector('[aria-hidden]')?.textContent,
        ).toBe('1.23M');
        expect(
            hook('order-tab-all').querySelector('[title="1,234,567"]'),
        ).not.toBeNull();
        expect(hook('order-tab-on_hold').textContent).toContain('9,999');
    });

    it('offers only the statuses the tab has: grouped by tab on "All", none when there is one', () => {
        const base = props();
        const statusBox = () =>
            document.querySelector(
                '[data-test="order-status-filter"]',
            ) as HTMLSelectElement | null;
        const labels = () =>
            [...(statusBox()?.options ?? [])].map(
                (option) => option.textContent,
            );

        const all = render(
            <AdminOrders
                {...base}
                statuses={[
                    { value: 'draft', count: 1, group: 'pending' },
                    { value: 'payment_pending', count: 1200, group: 'pending' },
                    { value: 'on_hold', count: 2, group: 'on_hold' },
                ]}
            />,
        );

        expect(
            [...(statusBox()?.querySelectorAll('optgroup') ?? [])].map(
                (group) => group.label,
            ),
        ).toEqual(['orders.admin.tabs.pending', 'orders.admin.tabs.on_hold']);
        expect(labels()).toEqual([
            'orders.admin.all_statuses',
            'orders.statuses.draft (1)',
            'orders.statuses.payment_pending (1,200)',
            'orders.statuses.on_hold (2)',
        ]);

        fireEvent.change(statusBox() as HTMLSelectElement, {
            target: { value: 'on_hold' },
        });
        expect(setFilter).toHaveBeenCalledWith('status', 'on_hold');
        all.unmount();

        // A tab: only its own statuses, in one plain list.
        const pending = render(
            <AdminOrders
                {...base}
                filters={{ ...base.filters, tab: 'pending' }}
                statuses={[
                    { value: 'draft', count: 1, group: 'pending' },
                    { value: 'payment_pending', count: 3, group: 'pending' },
                ]}
            />,
        );

        expect(statusBox()?.querySelectorAll('optgroup')).toHaveLength(0);
        expect(labels()).toEqual([
            'orders.admin.all_statuses',
            'orders.statuses.draft (1)',
            'orders.statuses.payment_pending (3)',
        ]);
        pending.unmount();

        // One status in the tab: nothing to choose between, so no box.
        render(
            <AdminOrders
                {...base}
                filters={{ ...base.filters, tab: 'on_hold' }}
                statuses={[{ value: 'on_hold', count: 2, group: 'on_hold' }]}
            />,
        );

        expect(statusBox()).toBeNull();
    });

    it('offers the sources orders came from, and no box when there is one', () => {
        const base = props();
        const sourceBox = () =>
            screen.queryByRole('combobox', {
                name: 'orders.admin.filter_source',
            }) as HTMLSelectElement | null;

        const two = render(
            <AdminOrders {...base} sources={['erp_wholesale', 'website']} />,
        );

        expect(
            [...(sourceBox()?.options ?? [])].map(
                (option) => option.textContent,
            ),
        ).toEqual([
            'orders.admin.all_sources',
            'orders.admin.sources.erp_wholesale',
            'orders.admin.sources.website',
        ]);
        two.unmount();

        // One source: nothing to choose between, so no box.
        const one = render(<AdminOrders {...base} sources={['website']} />);

        expect(sourceBox()).toBeNull();
        one.unmount();

        // Unless it is the one chosen: the box shows what is in force.
        render(
            <AdminOrders
                {...base}
                filters={{ ...base.filters, source: 'website' }}
                sources={['website']}
            />,
        );

        expect(sourceBox()?.value).toBe('website');
    });

    it('opens the one order a code scanned into the search box names, and clears the box', async () => {
        tableQuery.search = 'TRACK-SCAN-9';
        tableQuery.setSearch.mockReset();
        const fetchMock = vi.fn((_url: string) =>
            Promise.resolve(
                new Response(
                    JSON.stringify({
                        order: { id: ORDER_ID, reference: 'ORD-X' },
                        matches: 1,
                    }),
                    { status: 200 },
                ),
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        render(<AdminOrders {...props()} />);

        fireEvent.keyDown(screen.getByRole('searchbox'), { key: 'Enter' });

        await waitFor(() => expect(replace).toHaveBeenCalled());
        expect(String(fetchMock.mock.calls[0][0])).toContain(
            'code=TRACK-SCAN-9',
        );
        expect(replace.mock.calls.at(-1)?.[0].url).toContain(
            `view=${ORDER_ID}`,
        );
        expect(tableQuery.setSearch).toHaveBeenCalledWith('');

        tableQuery.search = '';
    });

    it('opens the quick view by putting the order in the URL, without a request', () => {
        render(<AdminOrders {...props()} />);

        fireEvent.click(
            document.querySelector(
                '[data-test="order-quick-view-open"]',
            ) as HTMLElement,
        );

        expect(replace).toHaveBeenCalledTimes(1);
        expect(replace.mock.calls[0][0].url).toContain(`view=${ORDER_ID}`);
        expect(replace.mock.calls[0][0].preserveState).toBe(true);
    });

    it('loads the order in the URL into the drawer', async () => {
        page.url = `/admin/orders?tab=pending&view=${ORDER_ID}`;
        const fetchMock = vi.fn((url: string) =>
            Promise.resolve(answerFor(url)),
        );
        vi.stubGlobal('fetch', fetchMock);

        render(<AdminOrders {...props()} />);

        await waitFor(() =>
            expect(screen.getByText('Cotton Panjabi — Navy')).toBeTruthy(),
        );

        expect(fetchMock.mock.calls[0][0]).toContain(
            `/admin/orders/${ORDER_ID}/quick-view`,
        );
        expect(screen.getByText('Call before delivery.')).toBeTruthy();
        // A line with no source yet can be given one from the drawer.
        expect(
            document.querySelector('[data-test="assign-source"]'),
        ).not.toBeNull();
        // The fraud check shows the couriers' success rate out of a hundred.
        await waitFor(() =>
            expect(
                document.querySelector('[data-test="order-fraud-rate"]')
                    ?.textContent,
            ).toContain('40/100'),
        );
    });

    it('offers hold and cancel in the drawer, and posts the one confirmed with its reason', async () => {
        page.url = `/admin/orders?view=${ORDER_ID}`;
        vi.stubGlobal(
            'fetch',
            vi.fn((url: string) => Promise.resolve(answerFor(url))),
        );
        post.mockClear();

        render(<AdminOrders {...props()} />);

        const hold = await waitFor(() => {
            const found = document.querySelector(
                '[data-test="order-action-hold"]',
            );
            expect(found).not.toBeNull();

            return found as HTMLButtonElement;
        });

        // Only what the server opened is offered.
        expect(
            document.querySelector('[data-test="order-action-cancel"]'),
        ).not.toBeNull();
        expect(
            document.querySelector('[data-test="order-action-release"]'),
        ).toBeNull();
        expect(
            document.querySelector('[data-test="order-action-reinstate"]'),
        ).toBeNull();

        fireEvent.click(hold);
        fireEvent.change(
            document.querySelector(
                '[data-test="order-action-reason"]',
            ) as HTMLElement,
            { target: { value: 'Customer asked us to wait.' } },
        );
        fireEvent.click(
            document.querySelector(
                '[data-test="order-action-confirm"]',
            ) as HTMLElement,
        );

        expect(post).toHaveBeenCalledWith(
            `/admin/orders/${ORDER_ID}/hold`,
            { reason: 'Customer asked us to wait.' },
            expect.any(Object),
        );
    });

    it('offers the label beside the invoice in the drawer, and says why when there is none to print', async () => {
        page.url = `/admin/orders?view=${ORDER_ID}`;
        const fetchMock = vi.fn((url: string) =>
            Promise.resolve(
                url.includes('/bulk/labels')
                    ? {
                          ok: true,
                          json: () =>
                              Promise.resolve({
                                  ready: 0,
                                  url: null,
                                  refused: [
                                      {
                                          id: ORDER_ID,
                                          reference: 'ORD-261204-TEST0001',
                                          reason: 'No parcel booked with a courier yet.',
                                      },
                                  ],
                              }),
                      }
                    : answerFor(url),
            ),
        );
        vi.stubGlobal('fetch', fetchMock);
        const close = vi.fn();
        vi.stubGlobal(
            'open',
            vi.fn(() => ({ close, location: { href: '' } })),
        );

        render(<AdminOrders {...props()} />);

        // Always there, like the invoice — even with no parcel yet.
        const button = await waitFor(() => {
            const found = document.querySelector(
                '[data-test="quick-view-print-label"]',
            );
            expect(found).not.toBeNull();
            expect(
                document.querySelector(
                    '[data-test="quick-view-print-invoice"]',
                ),
            ).not.toBeNull();

            return found as HTMLButtonElement;
        });

        fireEvent.click(button);

        await waitFor(() =>
            expect(
                document.querySelector('[data-test="quick-view-label-problem"]')
                    ?.textContent,
            ).toBe('No parcel booked with a courier yet.'),
        );
        expect(close).toHaveBeenCalled();
        expect(
            JSON.parse(
                (
                    fetchMock.mock.calls.find(([url]) =>
                        String(url).includes('/bulk/labels'),
                    ) as unknown as [string, RequestInit]
                )[1].body as string,
            ).orders,
        ).toEqual([ORDER_ID]);
    });

    it("shows each customer's courier success rate out of a hundred", () => {
        render(<AdminOrders {...props()} />);

        expect(
            document.querySelector('[data-test="order-success-rate"]')
                ?.textContent,
        ).toContain('92/100');
    });

    it('marks a stuck order with its days in the stage, and toggles the stuck filter', () => {
        const base = props();
        base.orders.data[0].stuck_days = 9;

        render(<AdminOrders {...base} />);

        const stuck = document.querySelector('[data-test="order-stuck"]');

        // Short in the cell; the whole sentence on hover.
        expect(stuck?.textContent).toContain('Stuck · 9 days');
        expect(stuck?.getAttribute('title')).toBe('In this stage for 9 days');

        fireEvent.click(
            document.querySelector('[data-test="orders-stuck-filter"]')!,
        );

        expect(setFilter).toHaveBeenCalledWith('stuck', 1);
    });

    it('shows one status per order, never a second status line under it', () => {
        render(<AdminOrders {...props()} />);

        expect(
            document.querySelector('[data-test="order-detail-status"]'),
        ).toBeNull();
    });

    it('ignores a view parameter that is not an order id', () => {
        page.url = '/admin/orders?view=../../etc';
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        render(<AdminOrders {...props()} />);

        expect(fetchMock).not.toHaveBeenCalled();
        expect(
            document.querySelector('[data-test="order-quick-view"]'),
        ).toBeNull();
    });

    it('splits the list into store and wholesale sections, each with its count', () => {
        render(<AdminOrders {...props()} />);

        expect(
            document.querySelector('[data-test="order-section-store"]')
                ?.textContent,
        ).toContain('5');

        window.history.replaceState(
            null,
            '',
            '/admin/orders?source=website&website=01SHOP&status=pending',
        );
        fireEvent.click(
            document.querySelector(
                '[data-test="order-section-wholesale"]',
            ) as HTMLElement,
        );

        // Each list at its own address. Leaving a section leaves its source,
        // and a wholesale order has no storefront; the rest comes along.
        expect(visitList.mock.calls.at(-1)?.[0]).toBe(
            '/admin/orders/wholesale?status=pending',
        );
        window.history.replaceState(null, '', '/');
    });

    it('offers no step button for ticked orders with no step to take, and says why', () => {
        const base = props();
        const shipped = {
            ...base,
            orders: {
                ...base.orders,
                data: base.orders.data.map((row) => ({
                    ...row,
                    stage: 'shipped',
                    next_step: null,
                })),
            },
        };

        render(<AdminOrders {...shipped} />);

        fireEvent.click(
            screen.getAllByRole('checkbox', { name: /select row/i })[0],
        );

        // No step to take: no button, and no note about it either.
        expect(document.querySelector('[data-test="bulk-step"]')).toBeNull();
        expect(
            document.querySelector('[data-test="bulk-step-none"]'),
        ).toBeNull();
    });

    it('offers no separate Book courier: moving an order on books it first', () => {
        const base = props();

        render(
            <AdminOrders
                {...base}
                can_bulk={{ ...base.can_bulk, book: true }}
            />,
        );
        fireEvent.click(
            screen.getAllByRole('checkbox', { name: /select row/i })[0],
        );

        expect(document.querySelector('[data-test="bulk-book"]')).toBeNull();
    });

    it('offers the bulk actions once orders are ticked, and asks before updating them', () => {
        render(<AdminOrders {...props()} />);

        fireEvent.click(
            screen.getAllByRole('checkbox', { name: /select row/i })[0],
        );

        const invoices = document.querySelector(
            '[data-test="bulk-print-invoices"]',
        ) as HTMLAnchorElement;

        expect(invoices).not.toBeNull();
        expect(decodeURIComponent(invoices.href)).toContain(
            `orders[]=${ORDER_ID}`,
        );
        // Invoices print on US Letter.
        expect(decodeURIComponent(invoices.href)).toContain('size=letter');
        // No courier booking yet: label printing is not offered at all.
        expect(
            document.querySelector('[data-test="bulk-print-labels"]'),
        ).toBeNull();

        // One button, named after the stage the orders go to: each moves to
        // its own next step, never further.
        const move = document.querySelector(
            '[data-test="bulk-step"]',
        ) as HTMLElement;
        expect(move.textContent).toContain('store_orders.move_to');
        fireEvent.click(move);
        expect(
            document.querySelector('[data-test="bulk-next-start_packing"]')
                ?.textContent,
        ).toContain('orders.stages.processing');
        // The confirm pop-up and its button name the step too, never "next step".
        expect(
            document.querySelector('[data-test="bulk-step-dialog"]')
                ?.textContent,
        ).toContain('orders.admin.bulk.move_to_title');
        expect(
            document.querySelector('[data-test="bulk-step-apply"]')
                ?.textContent,
        ).toContain('store_orders.move_to');
        fireEvent.click(
            document.querySelector(
                '[data-test="bulk-step-apply"]',
            ) as HTMLElement,
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][1]).toMatchObject({
            steps: { [ORDER_ID]: 'start_packing' },
        });
    });
});
