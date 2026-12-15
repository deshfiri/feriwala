import { Head, Link, router, usePage } from '@inertiajs/react';
import { ClipboardList, Eye, SlidersHorizontal, TimerOff } from 'lucide-react';
import { Fragment, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import AlertError from '@/components/alert-error';
import DataTable from '@/components/data-table/data-table';
import { useCardMode } from '@/components/data-table/use-card-mode';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import PaymentCell from '@/components/orders/payment-cell';
import SuccessRateCell from '@/components/orders/success-rate-cell';
import { useKeepInView } from '@/components/section-tabs';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import OrderBulkActions from '@/pages/admin/orders/order-bulk-actions';
import type { BulkResult } from '@/pages/admin/orders/order-bulk-actions';
import type { BulkDeliveryOptions } from '@/pages/admin/orders/bulk-delivery-outcome-dialog';
import OrderQuickView from '@/pages/admin/orders/order-quick-view';
import {
    index,
    index as allOrders,
    lookup,
    show,
    storefront as storefrontList,
    wholesale as wholesaleList,
} from '@/routes/admin/orders';
import type { Column, Paginator } from '@/types';
import CourierLogo from '@/components/courier/courier-logo';

type OrderRow = {
    id: string;
    reference: string;
    account: string;
    source: string;
    website: string | null;
    storefront_reference: string | null;
    /** Who the order is for, as the order recorded them. */
    customer: string | null;
    customer_phone: string | null;
    status: string;
    status_tone: StatusTone;
    /** The one status everybody sees, worked out from the order's tracks (D50). */
    stage: string;
    stage_tone: StatusTone;
    needs_attention: boolean;
    /** Days in its stage once past that stage's limit; null when not stuck (D58). */
    stuck_days: number | null;
    /** Where the payment stands, as `orders.payment_states` names it. */
    payment: string | null;
    payment_method: string | null;
    courier: string | null;
    courier_logo: string | null;
    tracking: string | null;
    district: string | null;
    /**
     * The couriers' last word on the customer: delivered parcels in a hundred.
     * Null until they were asked; the tone is the server's reading of it.
     */
    success_rate: {
        rate: number | null;
        parcels: number | null;
        tone: StatusTone;
    } | null;
    /** Booked with a courier: only then can its shipping label print. */
    parcel_booked: boolean;
    /** The one step it can take next; null when there is none now. */
    next_step: { key: string; label: string } | null;
    total: Money;
    placed_at: string;
};

type Filters = {
    tab: string;
    search: string | null;
    status: string | null;
    source: string | null;
    /** One storefront's public id, from a website's own admin page. */
    website: string | null;
    /** One Partner's public id. */
    partner: string | null;
    payment: string | null;
    method: string | null;
    courier: string | null;
    tracking: string | null;
    product: string | null;
    district: string | null;
    area: string | null;
    from: string | null;
    to: string | null;
    printing: string | null;
    /** Store orders or wholesale orders; null shows both. */
    section: Section | null;
    /** Only orders standing too long in their stage (D58). */
    stuck: boolean;
};

type Section = 'store' | 'wholesale';

const SECTIONS: (Section | null)[] = [null, 'store', 'wholesale'];

type Option = { value: string; label: string };

type Props = {
    orders: Paginator<OrderRow>;
    filters: Filters;
    /** How many orders each tab would show under the other filters. */
    counts: Record<string, number>;
    /** How many orders each section would show under the other filters. */
    section_counts: { all: number; store: number; wholesale: number };
    /** "All", then one tab per stage: the steps in order, then the exceptions. */
    tabs: { value: string; kind: 'all' | 'step' | 'exception' }[];
    statuses: string[];
    sources: string[];
    payment_states: string[];
    payment_methods: string[];
    areas: Option[];
    /** Partners and storefronts, for narrowing storefront orders. */
    partners: Option[];
    storefronts: Option[];
    couriers: Option[];
    districts: Option[];
    printing_options: string[];
    /** Which bulk actions this person is offered; each order is still checked. */
    can_bulk: { step: boolean; labels: boolean; book?: boolean };
    /** One delivery outcome for many orders at once (D60). */
    bulk_delivery?: BulkDeliveryOptions;
};

/** The filters kept behind "More filters", which say how many are on. */
const ADVANCED: (keyof Filters)[] = [
    'payment',
    'method',
    'courier',
    'tracking',
    'product',
    'district',
    'area',
    'from',
    'to',
    'printing',
];

const PUBLIC_ID = /^[0-9A-Za-z]{26}$/;

/** How each payment state reads at a glance, in the colours the rest of Banij uses. */
const PAYMENT_TONES: Record<string, StatusTone> = {
    awaiting: 'warning',
    confirming: 'info',
    paid: 'success',
    failed: 'danger',
    cancelled: 'neutral',
    reconciliation: 'warning',
    refunded: 'info',
};

/**
 * Every order on the platform, for the staff who review them (§18.4) — storefront
 * orders included, so there is one list to work from rather than two.
 *
 * Tabs group the statuses so the orders at one point in their life are a click
 * away, each with how many there are under the other filters. Held orders come
 * first, then orders waiting for payment, unless a column is sorted. Opening an
 * order's quick view keeps the list, its filters, page and sort exactly where
 * they were: the drawer's order lives in the URL beside them.
 */
export default function AdminOrders({
    orders,
    filters,
    counts,
    section_counts,
    tabs,
    statuses,
    sources,
    payment_states,
    payment_methods,
    areas,
    partners,
    storefronts,
    couriers,
    districts,
    printing_options,
    can_bulk,
    bulk_delivery,
}: Props) {
    const { t, locale } = useTranslation();
    const page = usePage();
    const { setFilter, setFilters } = useTableQuery({
        only: ['orders', 'filters', 'counts', 'section_counts'],
    });
    const [selected, setSelected] = useState<Set<string | number>>(
        () => new Set(),
    );
    const [result, setResult] = useState<BulkResult | null>(null);
    // A new page of orders is a new selection: nothing stays ticked unseen.
    const [selectedOn, setSelectedOn] = useState(orders);

    if (selectedOn !== orders) {
        setSelectedOn(orders);
        setSelected(new Set());
    }
    const advancedOn = ADVANCED.filter((key) => Boolean(filters[key])).length;
    const [showAdvanced, setShowAdvanced] = useState(advancedOn > 0);
    const filtered = Boolean(
        filters.search ||
        filters.status ||
        filters.source ||
        filters.website ||
        filters.partner ||
        filters.stuck ||
        advancedOn > 0,
    );
    // What the phone's Filter button counts: every filter in force but the search.
    const activeFilters =
        [
            filters.status,
            filters.source,
            filters.website,
            filters.partner,
            filters.stuck,
        ].filter(Boolean).length + advancedOn;
    // On a phone the filters are a sheet, and "More filters" opens inside it,
    // under its button, rather than behind the sheet on the page.
    const cards = useCardMode();
    const sectionRef = useRef<HTMLDivElement>(null);
    const tabsRef = useRef<HTMLDivElement>(null);

    useKeepInView(
        sectionRef,
        `[data-section-key="${filters.section ?? 'all'}"]`,
    );
    useKeepInView(tabsRef, `[data-tab-key="${filters.tab}"]`);
    const storefrontOrders =
        filters.source === 'website' || filters.section === 'store';
    // A section narrows the sources it offers: a store order is always a storefront's.
    const sectionSources =
        filters.section === 'wholesale'
            ? sources.filter((value) => value !== 'website')
            : sources;
    const bookedIds = orders.data
        .filter((row) => selected.has(row.id) && row.parcel_booked)
        .map((row) => row.id);
    // Delivery is updated only once the parcel is with the courier (D55, amended 2026-12-14).
    const shippedSelected = orders.data.some(
        (row) =>
            selected.has(row.id) &&
            ['shipped', 'out_for_delivery'].includes(row.stage),
    );
    const nextSteps = orders.data
        .filter((row) => selected.has(row.id))
        .map((row) => ({
            id: row.id,
            reference: row.reference,
            step: row.next_step,
        }));

    const viewParam = new URL(page.url, 'http://localhost').searchParams.get(
        'view',
    );
    const viewing = viewParam && PUBLIC_ID.test(viewParam) ? viewParam : null;

    /**
     * Opens or closes the drawer by changing the URL only — no request, so the
     * list does not reload. Every other query parameter is kept as it is.
     */
    /*
     * The search box is also the scanner: a barcode scanner types the code off
     * an invoice or a shipping label and presses Enter. A code that names
     * exactly one order (its reference, the shop's order number, the parcel's
     * tracking or consignment id) opens it beside the list, and the box is
     * cleared for the next scan. Anything else stays a search.
     */
    const scanned = async (code: string, clear: () => void) => {
        try {
            const response = await fetch(lookup.url({ query: { code } }), {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                return;
            }

            const answer = (await response.json()) as {
                order: { id: string; reference: string } | null;
            };

            if (answer.order) {
                clear();
                setViewing(answer.order.id);
            }
        } catch {
            // Unreachable: the search as typed still stands.
        }
    };

    const setViewing = (id: string | null) => {
        const url = new URL(window.location.href);

        if (id) {
            url.searchParams.set('view', id);
        } else {
            url.searchParams.delete('view');
        }

        router.replace({
            url: `${url.pathname}${url.search}`,
            preserveState: true,
            preserveScroll: true,
        });
    };

    const status = (row: OrderRow) => {
        const stage = t(`orders.stages.${row.stage}`);
        const days =
            row.stuck_days === null
                ? null
                : row.stuck_days === 1
                  ? t('orders.stuck.one_day')
                  : t('orders.stuck.days', { count: row.stuck_days });

        return (
            <div className="min-w-0 space-y-1">
                <StatusPill tone={row.stage_tone} label={stage} />
                {row.needs_attention && (
                    <div className="text-warning text-xs font-medium whitespace-nowrap">
                        {t('orders.admin.needs_attention')}
                    </div>
                )}
                {days !== null && (
                    <div
                        className="text-warning flex items-center gap-1 text-xs font-medium whitespace-nowrap"
                        title={t('orders.stuck.in_stage', { days })}
                        data-test="order-stuck"
                    >
                        <TimerOff className="size-3.5" aria-hidden="true" />
                        {t('orders.stuck.badge')} · {days}
                    </div>
                )}
            </div>
        );
    };

    const payment = (row: OrderRow) =>
        row.payment ? (
            <PaymentCell
                tone={PAYMENT_TONES[row.payment] ?? 'neutral'}
                label={t(`orders.payment_states.${row.payment}`)}
                method={row.payment_method}
            />
        ) : (
            <span className="text-muted-foreground text-sm">—</span>
        );

    // One way in: View shows the order beside the list, its customer's
    // courier record and history included.
    const actions = (row: OrderRow) => (
        <Button
            type="button"
            size="sm"
            variant="outline"
            className="whitespace-nowrap"
            onClick={() => setViewing(row.id)}
            aria-label={t('orders.admin.quick_view.open', {
                reference: row.reference,
            })}
            data-test="order-quick-view-open"
        >
            <Eye className="size-4" aria-hidden="true" />
            {/* Beside the rail the eye alone, so the total beside it stays
                in view; its name is the button's label either way. */}
            <span className="md:max-2xl:sr-only">
                {t('orders.admin.quick_view.view')}
            </span>
        </Button>
    );

    const columns: Column<OrderRow>[] = [
        {
            key: 'reference',
            header: t('orders.admin.columns.reference'),
            sortable: true,
            cell: (row) => (
                <Link
                    href={show(row.id)}
                    className="font-mono text-sm font-medium whitespace-nowrap underline-offset-4 hover:underline"
                >
                    {row.reference}
                </Link>
            ),
        },
        {
            key: 'customer',
            header: t('orders.customer_card.title'),
            cell: (row) => (
                <div className="max-w-[13rem] min-w-0">
                    <div className="truncate text-sm">
                        {row.customer ?? '—'}
                    </div>
                    {row.customer_phone && (
                        <div className="text-muted-foreground truncate font-mono text-xs">
                            {row.customer_phone}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'account',
            header: t('orders.admin.columns.account'),
            priority: 'tertiary',
            cell: (row) => (
                <div className="max-w-32 min-w-0 2xl:max-w-[12rem]">
                    <div className="truncate text-sm">{row.account}</div>
                    <div className="text-muted-foreground truncate text-xs">
                        {t(`orders.admin.sources.${row.source}`)}
                        {row.website ? ` · ${row.website}` : ''}
                    </div>
                    {row.storefront_reference && (
                        <div className="text-muted-foreground truncate font-mono text-xs">
                            {row.storefront_reference}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'status',
            header: t('orders.admin.columns.status'),
            cell: status,
        },
        {
            key: 'payment',
            header: t('orders.admin.columns_extra.payment'),
            priority: 'secondary',
            cell: payment,
        },
        {
            key: 'success_rate',
            header: t('orders.admin.columns_extra.success_rate'),
            priority: 'tertiary',
            cell: (row) => (
                <SuccessRateCell
                    rate={row.success_rate}
                    checkable={row.source === 'website'}
                />
            ),
        },
        {
            key: 'courier',
            header: t('orders.admin.columns_extra.courier'),
            priority: 'secondary',
            hiddenByDefault: true,
            cell: (row) =>
                row.courier ? (
                    <div className="min-w-0">
                        <CourierLogo
                            name={row.courier}
                            logo={row.courier_logo}
                            className="text-sm"
                        />
                        {row.tracking && (
                            <div className="text-muted-foreground truncate font-mono text-xs">
                                {row.tracking}
                            </div>
                        )}
                    </div>
                ) : (
                    <span className="text-muted-foreground text-sm">—</span>
                ),
        },
        {
            key: 'district',
            header: t('orders.admin.columns_extra.district'),
            priority: 'secondary',
            hiddenByDefault: true,
            cell: (row) => (
                <span className="text-sm">{row.district ?? '—'}</span>
            ),
        },
        {
            key: 'total',
            header: t('orders.admin.columns.total'),
            align: 'end',
            sortable: true,
            cell: (row) => (
                <span className="whitespace-nowrap">
                    <MoneyAmount amount={row.total} />
                </span>
            ),
        },
        {
            key: 'placed',
            header: t('orders.admin.columns.placed'),
            priority: 'secondary',
            sortable: true,
            cell: (row) => {
                const placed = new Date(row.placed_at);

                // Date over time, so the column stays narrow.
                return (
                    <div className="text-sm whitespace-nowrap">
                        <div>{placed.toLocaleDateString(locale)}</div>
                        <div className="text-muted-foreground text-xs">
                            {placed.toLocaleTimeString(locale, {
                                hour: 'numeric',
                                minute: '2-digit',
                            })}
                        </div>
                    </div>
                );
            },
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: actions,
        },
    ];

    // Each list has its own address. The other filters come along; a
    // section's sources are its own, so leaving it leaves the source, and a
    // wholesale order has no Partner storefront to narrow by.
    const openSection = (section: Section | null) => {
        const kept = new URLSearchParams(window.location.search);
        ['section', 'source', 'page'].forEach((key) => kept.delete(key));
        if (section === 'wholesale') {
            kept.delete('partner');
            kept.delete('website');
        }
        const target =
            section === 'store'
                ? storefrontList
                : section === 'wholesale'
                  ? wholesaleList
                  : allOrders;

        router.get(
            target.url({ query: Object.fromEntries(kept) }),
            {},
            { preserveScroll: true },
        );
    };

    // One row on a phone, scrolling sideways inside its own rounded ground
    // rather than breaking onto a second line.
    const sectionStrip = (
        <div
            ref={sectionRef}
            role="tablist"
            aria-label={t('orders.admin.list_sections.label')}
            className="bg-muted inline-flex w-fit max-w-full snap-x scroll-px-1 gap-1 overflow-x-auto rounded-lg p-1 max-lg:scrollbar-none"
        >
            {SECTIONS.map((section) => {
                const key = section ?? 'all';
                const selected = (filters.section ?? null) === section;

                return (
                    <button
                        key={key}
                        type="button"
                        role="tab"
                        aria-selected={selected}
                        data-test={`order-section-${key}`}
                        data-section-key={key}
                        onClick={() => openSection(section)}
                        className={cn(
                            'focus-visible:ring-ring flex shrink-0 snap-start items-center gap-2 rounded-md px-3 py-1.5 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                            selected
                                ? 'bg-background text-foreground font-medium shadow-sm'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {t(`orders.admin.list_sections.${key}`)}
                        <span className="bg-muted-foreground/10 rounded-full px-1.5 text-xs tabular-nums">
                            {section_counts[key].toLocaleString(locale)}
                        </span>
                    </button>
                );
            })}
        </div>
    );

    const tabStrip = (
        <div
            ref={tabsRef}
            role="tablist"
            aria-label={t('orders.admin.tabs.label')}
            className="max-sm:edge-fade-x -mx-4 flex snap-x scroll-px-4 gap-1 overflow-x-auto border-b px-4 max-lg:scrollbar-none sm:mx-0 sm:scroll-px-0 sm:px-0"
        >
            {tabs.map((tab, index) => {
                const selected = filters.tab === tab.value;
                // The exceptions sit apart from the steps.
                const firstException =
                    tab.kind === 'exception' &&
                    tabs[index - 1]?.kind !== 'exception';

                return (
                    <Fragment key={tab.value}>
                        {/* The exceptions sit apart from the steps: a divider of its own, never part of a tab. */}
                        {firstException && (
                            <span
                                aria-hidden="true"
                                className="bg-border mx-1 my-2 w-px shrink-0 self-stretch"
                                data-test="order-tabs-divider"
                            />
                        )}
                        <button
                            type="button"
                            role="tab"
                            aria-selected={selected}
                            data-test={`order-tab-${tab.value}`}
                            data-tab-key={tab.value}
                            onClick={() =>
                                // A tab is a stage: leaving it leaves the detailed status too.
                                setFilters({
                                    tab:
                                        tab.value === 'all'
                                            ? undefined
                                            : tab.value,
                                    status: undefined,
                                })
                            }
                            className={cn(
                                'focus-visible:ring-ring -mb-px flex shrink-0 snap-start items-center gap-2 border-b-2 px-3 py-2 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                                selected
                                    ? 'border-primary text-foreground font-medium'
                                    : 'text-muted-foreground hover:text-foreground border-transparent',
                            )}
                        >
                            {t(`orders.admin.tabs.${tab.value}`)}
                            <span className="bg-muted rounded-full px-1.5 text-xs tabular-nums">
                                {(counts[tab.value] ?? 0).toLocaleString(
                                    locale,
                                )}
                            </span>
                        </button>
                    </Fragment>
                );
            })}
        </div>
    );

    const select = (
        key: Exclude<keyof Filters, 'stuck'>,
        label: string,
        anyLabel: string,
        options: Option[],
    ) => (
        <NativeSelect
            size="sm"
            aria-label={label}
            value={filters[key] ?? ''}
            onChange={(event) =>
                setFilter(key, event.target.value || undefined)
            }
        >
            <option value="">{anyLabel}</option>
            {options.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </NativeSelect>
    );

    const advancedPanel = showAdvanced && (
        <div
            id="order-advanced-filters"
            className={cn(
                'bg-muted/40 grid gap-3 rounded-lg border p-3 sm:grid-cols-2 lg:grid-cols-4',
                // On the page (a tablet or a computer) only: a phone shows it in the filter sheet.
                cards !== true && 'max-md:hidden',
            )}
        >
            <Field label={t('orders.admin.filters.payment')}>
                {select(
                    'payment',
                    t('orders.admin.filters.payment'),
                    t('orders.admin.filters.any_payment'),
                    payment_states.map((value) => ({
                        value,
                        label: t(`orders.payment_states.${value}`),
                    })),
                )}
            </Field>
            <Field label={t('orders.admin.filters.method')}>
                {select(
                    'method',
                    t('orders.admin.filters.method'),
                    t('orders.admin.filters.any_method'),
                    payment_methods.map((value) => ({
                        value,
                        label: t(`orders.admin.payment_methods.${value}`),
                    })),
                )}
            </Field>
            <Field label={t('orders.admin.filters.courier')}>
                {select(
                    'courier',
                    t('orders.admin.filters.courier'),
                    t('orders.admin.filters.any_courier'),
                    couriers,
                )}
            </Field>
            <Field label={t('orders.admin.filters.tracking')}>
                <TextFilter
                    value={filters.tracking}
                    label={t('orders.admin.filters.tracking')}
                    onApply={(value) => setFilter('tracking', value)}
                />
            </Field>
            <Field label={t('orders.admin.filters.product')}>
                <TextFilter
                    value={filters.product}
                    label={t('orders.admin.filters.product')}
                    onApply={(value) => setFilter('product', value)}
                />
            </Field>
            <Field label={t('orders.admin.filters.district')}>
                {select(
                    'district',
                    t('orders.admin.filters.district'),
                    t('orders.admin.filters.any_district'),
                    districts,
                )}
            </Field>
            <Field label={t('orders.admin.filters.area')}>
                {select(
                    'area',
                    t('orders.admin.filters.area'),
                    t('orders.admin.filters.any_area'),
                    areas,
                )}
            </Field>
            <Field label={t('orders.admin.printing.filter')}>
                {select(
                    'printing',
                    t('orders.admin.printing.filter'),
                    t('orders.admin.printing.any'),
                    printing_options.map((value) => ({
                        value,
                        label: t(`orders.admin.printing.${value}`),
                    })),
                )}
            </Field>
            <div className="grid grid-cols-2 gap-2">
                <Field label={t('orders.admin.filters.from')}>
                    <Input
                        type="date"
                        className="h-8 text-sm"
                        value={filters.from ?? ''}
                        max={filters.to ?? undefined}
                        onChange={(event) =>
                            setFilter('from', event.target.value || undefined)
                        }
                    />
                </Field>
                <Field label={t('orders.admin.filters.to')}>
                    <Input
                        type="date"
                        className="h-8 text-sm"
                        value={filters.to ?? ''}
                        min={filters.from ?? undefined}
                        onChange={(event) =>
                            setFilter('to', event.target.value || undefined)
                        }
                    />
                </Field>
            </div>
            {advancedOn > 0 && (
                <div className="sm:col-span-2 lg:col-span-4">
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() =>
                            setFilters(
                                Object.fromEntries(
                                    ADVANCED.map((key) => [key, undefined]),
                                ),
                            )
                        }
                    >
                        {t('orders.admin.filters.clear')}
                    </Button>
                </div>
            )}
        </div>
    );

    return (
        <>
            <Head title={t('orders.admin.title')} />

            <PageContainer>
                <PageHeader
                    title={
                        filters.section
                            ? t(`orders.admin.list_sections.${filters.section}`)
                            : t('orders.admin.title')
                    }
                />

                {sectionStrip}

                {tabStrip}

                {cards !== true && advancedPanel}

                {result && (
                    <BulkResultPanel
                        result={result}
                        onDismiss={() => setResult(null)}
                    />
                )}

                <DataTable
                    columns={columns}
                    paginator={orders}
                    rowKey={(row) => row.id}
                    caption={t('orders.admin.caption')}
                    searchPlaceholder={t('orders.admin.search')}
                    onSearchEnter={scanned}
                    onlyReload={[
                        'orders',
                        'filters',
                        'counts',
                        'section_counts',
                    ]}
                    stickyHeader
                    selection={{ selected, onChange: setSelected }}
                    bulkActions={(ids) => (
                        <OrderBulkActions
                            ids={[...ids].map(String)}
                            canStep={can_bulk.step}
                            canLabels={can_bulk.labels}
                            delivery={
                                can_bulk.step && shippedSelected
                                    ? bulk_delivery
                                    : undefined
                            }
                            bookedIds={bookedIds}
                            nextSteps={nextSteps}
                            selectedOrders={orders.data
                                .filter((row) => selected.has(row.id))
                                .map((row) => ({
                                    id: row.id,
                                    reference: row.reference,
                                    total: row.total,
                                }))}
                            onClear={() => setSelected(new Set())}
                            onDone={(done) => {
                                // A label job that printed everything needs no report.
                                setResult(
                                    done.kind === 'labels' &&
                                        done.refused.length === 0
                                        ? null
                                        : done,
                                );

                                if (
                                    done.kind === 'steps' ||
                                    done.kind === 'delivery'
                                ) {
                                    setSelected(new Set());
                                }
                            }}
                        />
                    )}
                    filters={
                        <>
                            <NativeSelect
                                size="sm"
                                aria-label={t('orders.admin.filter_status')}
                                value={filters.status ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'status',
                                        event.target.value || undefined,
                                    )
                                }
                            >
                                <option value="">
                                    {t('orders.admin.all_statuses')}
                                </option>
                                {statuses.map((value) => (
                                    <option key={value} value={value}>
                                        {t(`orders.statuses.${value}`)}
                                    </option>
                                ))}
                            </NativeSelect>
                            {filters.section !== 'store' &&
                                select(
                                    'source',
                                    t('orders.admin.filter_source'),
                                    t('orders.admin.all_sources'),
                                    sectionSources.map((value) => ({
                                        value,
                                        label: t(
                                            `orders.admin.sources.${value}`,
                                        ),
                                    })),
                                )}
                            {storefrontOrders && (
                                <>
                                    {select(
                                        'partner',
                                        t('orders.admin.filter_partner'),
                                        t('orders.admin.all_partners'),
                                        partners,
                                    )}
                                    {select(
                                        'website',
                                        t('orders.admin.filter_storefront'),
                                        t('orders.admin.all_storefronts'),
                                        storefronts,
                                    )}
                                </>
                            )}
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    filters.stuck ? 'secondary' : 'outline'
                                }
                                // Keeps its height in the phone's filter sheet when it scrolls.
                                className="shrink-0"
                                aria-pressed={filters.stuck}
                                data-test="orders-stuck-filter"
                                onClick={() =>
                                    setFilter(
                                        'stuck',
                                        filters.stuck ? undefined : 1,
                                    )
                                }
                            >
                                <TimerOff
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t('orders.stuck.filter')}
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant={showAdvanced ? 'secondary' : 'outline'}
                                className="shrink-0"
                                aria-expanded={showAdvanced}
                                aria-controls="order-advanced-filters"
                                onClick={() => setShowAdvanced((open) => !open)}
                            >
                                <SlidersHorizontal
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t('orders.admin.filters.more')}
                                {advancedOn > 0 && (
                                    <span className="bg-background rounded-full px-1.5 text-xs tabular-nums">
                                        {t('orders.admin.filters.active', {
                                            count: String(advancedOn),
                                        })}
                                    </span>
                                )}
                            </Button>
                            {cards === true && advancedPanel}
                        </>
                    }
                    activeFilters={activeFilters}
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <Link
                                        href={show(row.id)}
                                        className="block truncate font-mono text-sm font-medium underline-offset-4 hover:underline"
                                    >
                                        {row.reference}
                                    </Link>
                                    <div className="text-muted-foreground truncate text-xs">
                                        {row.customer
                                            ? `${row.customer}${row.customer_phone ? ` · ${row.customer_phone}` : ''}`
                                            : row.account}
                                    </div>
                                </div>
                                <MoneyAmount amount={row.total} />
                            </div>
                            <div className="flex flex-wrap items-end justify-between gap-2">
                                {status(row)}
                                {actions(row)}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={ClipboardList}
                            title={t(
                                filtered
                                    ? 'orders.admin.no_matches'
                                    : 'orders.admin.empty',
                            )}
                            description={t(
                                filtered
                                    ? 'orders.admin.no_matches_help'
                                    : 'orders.admin.empty_help',
                            )}
                        />
                    }
                />
            </PageContainer>

            <OrderQuickView
                orderId={viewing}
                onClose={() => setViewing(null)}
            />
        </>
    );
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <label className="grid gap-1 text-xs font-medium">
            <span className="text-muted-foreground">{label}</span>
            {children}
        </label>
    );
}

/**
 * A typed filter, sent when the person presses Enter or leaves the box — not
 * on every keystroke, since a tracking number or SKU is only useful whole.
 */
function TextFilter({
    value,
    label,
    onApply,
}: {
    value: string | null;
    label: string;
    onApply: (value: string | undefined) => void;
}) {
    const [draft, setDraft] = useState(value ?? '');
    const apply = () => {
        if (draft.trim() !== (value ?? '')) {
            onApply(draft.trim() || undefined);
        }
    };

    return (
        <Input
            type="search"
            className="h-8 text-sm"
            aria-label={label}
            value={draft}
            onChange={(event) => setDraft(event.target.value)}
            onBlur={apply}
            onKeyDown={(event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    apply();
                }
            }}
        />
    );
}

AdminOrders.layout = {
    breadcrumbs: [
        {
            title: 'nav.orders',
            href: index(),
        },
    ],
};

/**
 * What the last bulk action did: how many moved, and each order it could not
 * move with the reason — so nothing is refused silently.
 */
function BulkResultPanel({
    result,
    onDismiss,
}: {
    result: BulkResult;
    onDismiss: () => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-2" data-test="bulk-result">
            {result.refused.length > 0 && (
                <AlertError
                    title={t(
                        result.kind === 'labels'
                            ? 'orders.admin.bulk.labels_refused_title'
                            : result.kind === 'booking'
                              ? 'orders.admin.bulk.book_refused_title'
                              : 'orders.admin.bulk.result_title',
                    )}
                    errors={result.refused.map((refusal) =>
                        refusal.reference
                            ? `${refusal.reference} — ${refusal.reason}`
                            : refusal.reason,
                    )}
                />
            )}
            {result.kind === 'booking' && (
                <p className="text-sm" role="status">
                    {t('orders.admin.bulk.book_counts', {
                        booked: String(result.changed),
                        unchanged: String(result.unchanged),
                        failed: String(result.refused.length),
                    })}
                </p>
            )}
            {(result.kind === 'steps' || result.kind === 'delivery') && (
                <p className="text-sm" role="status">
                    {t('orders.scan.counts', {
                        moved: String(result.changed),
                        unchanged: String(result.unchanged),
                        failed: String(result.refused.length),
                    })}
                </p>
            )}
            <Button variant="ghost" size="sm" onClick={onDismiss}>
                {t('orders.admin.bulk.dismiss')}
            </Button>
        </div>
    );
}
