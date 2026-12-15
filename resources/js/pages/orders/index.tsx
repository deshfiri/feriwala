import { Head, Link, router } from '@inertiajs/react';
import { Download, Eye, PackageOpen, Plus, ShoppingBag } from 'lucide-react';
import { useRef, useState } from 'react';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import PartnerOrderQuickView from '@/components/orders/partner-order-quick-view';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { useKeepInView } from '@/components/section-tabs';
import EmptyState from '@/components/states/empty-state';
import PaymentCell from '@/components/orders/payment-cell';
import SuccessRateCell from '@/components/orders/success-rate-cell';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import {
    exportMethod as ordersExport,
    index,
    storefront as storefrontOrders,
    wholesale as wholesaleOrders,
} from '@/routes/orders';
import { show as showCustomerHistory } from '@/routes/orders/customer-history';
import type { Column, Paginator } from '@/types';
import type { BusinessOrderRow } from '@/types/stores';

type Option = { value: string; label: string };

type Filters = {
    search: string | null;
    source: string | null;
    store: string | null;
    status: string | null;
    payment: string | null;
    from: string | null;
    to: string | null;
    sort: string;
    direction: string;
    /** Storefront orders or wholesale orders; null shows all orders. */
    section: Section | null;
};

type Section = 'store' | 'wholesale';

const SECTIONS: (Section | null)[] = [null, 'store', 'wholesale'];

/** The kinds each section holds, as the server groups them. */
const SECTION_SOURCES: Record<Section, string[]> = {
    store: ['website', 'external'],
    wholesale: ['wholesale'],
};

type Props = {
    orders: Paginator<BusinessOrderRow>;
    filters: Filters;
    /** How many orders each tab would show under the other filters. */
    section_counts: { all: number; store: number; wholesale: number };
    options: {
        sources: Option[];
        stores: Option[];
        statuses: Option[];
        payments: Option[];
    };
    /** The storefronts this person may take an order on; empty makes the New order page say why there is none. */
    creatable_storefronts: Option[];
    /** `wholesale` is null when the business may not buy wholesale. */
    create_urls: { create: string; wholesale: string | null };
};

/**
 * The business's orders (D29): all of them, or one of its two lists (D68) —
 * storefront orders (its websites and connected stores) or its own wholesale
 * orders, each with its own way of adding one.
 *
 * Filtered, searched, sorted and paged on the server, and only ever this
 * business's own orders. Each row opens on the detail screen of its own kind.
 */
export default function OrdersIndex({
    orders,
    filters,
    section_counts,
    options,
    create_urls,
}: Props) {
    const { t, locale } = useTranslation();
    // The order open in the "View" drawer beside the list.
    const [viewing, setViewing] = useState<{
        kind: BusinessOrderRow['kind'];
        id: string;
    } | null>(null);
    const { setFilter } = useTableQuery({
        only: ['orders', 'filters', 'section_counts'],
    });
    const wholesale = filters.section === 'wholesale';
    // Each list has its own address. The other filters come along; a
    // section's sources are its own, so leaving it leaves the source.
    const openSection = (section: Section | null) => {
        const kept = Object.fromEntries(
            Object.entries(filters).filter(
                ([key, value]) =>
                    value !== null &&
                    value !== '' &&
                    !['section', 'source'].includes(key) &&
                    !(key === 'store' && section === 'wholesale'),
            ),
        ) as Record<string, string>;
        const target =
            section === 'store'
                ? storefrontOrders
                : section === 'wholesale'
                  ? wholesaleOrders
                  : index;

        router.get(target.url({ query: kept }), {}, { preserveScroll: true });
    };
    const sectionSources = filters.section
        ? options.sources.filter((source) =>
              SECTION_SOURCES[filters.section as Section].includes(
                  source.value,
              ),
          )
        : options.sources;
    const title = filters.section
        ? t(`orders.unified.list_sections.${filters.section}`)
        : t('orders.unified.title');

    const sectionRow = useRef<HTMLDivElement>(null);
    useKeepInView(sectionRow, `[data-section="${filters.section ?? 'all'}"]`);

    const when = (value: string) => new Date(value).toLocaleString(locale);
    const filtered = [
        filters.search,
        filters.source,
        filters.store,
        filters.status,
        filters.payment,
        filters.from,
        filters.to,
    ].some((value) => value !== null);
    // The filters tucked into the phone's filter sheet that are in force.
    const activeFilters = [
        filters.source,
        filters.store,
        filters.status,
        filters.payment,
        filters.from,
        filters.to,
    ].filter((value) => value !== null && value !== '').length;

    const exportQuery = Object.fromEntries(
        Object.entries(filters).filter(
            ([, value]) => value !== null && value !== '',
        ),
    ) as Record<string, string>;

    const select = (
        key: keyof Filters,
        label: string,
        all: string,
        choices: Option[],
    ) => (
        <NativeSelect
            size="sm"
            aria-label={label}
            value={filters[key] ?? ''}
            onChange={(event) =>
                setFilter(key, event.target.value || undefined)
            }
            className="w-44"
        >
            <option value="">{all}</option>
            {choices.map((choice) => (
                <option key={choice.value} value={choice.value}>
                    {choice.label}
                </option>
            ))}
        </NativeSelect>
    );

    // A wholesale order is this business's own: there is no customer to look up.
    const history = (row: BusinessOrderRow) =>
        row.kind !== 'wholesale' && (
            <CustomerHistoryButton
                url={showCustomerHistory.url([row.kind, row.id])}
                compact
            />
        );

    // A wholesale order is this business's own purchase: no store, but the
    // person its parcel goes to, and that number's success rate.
    const storeOnly = ['source'];
    const allColumns: Column<BusinessOrderRow>[] = [
        {
            key: 'number',
            header: t('orders.unified.columns.number'),
            priority: 'primary',
            sortable: true,
            cell: (row) => (
                <div className="text-sm whitespace-nowrap">
                    <Link
                        href={row.href}
                        className="font-medium underline-offset-4 hover:underline"
                    >
                        {row.number}
                    </Link>
                    {row.secondary_number && (
                        <div className="text-muted-foreground font-mono text-xs">
                            {row.secondary_number}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'source',
            header: t('orders.unified.columns.source'),
            cell: (row) => (
                <div className="text-sm">
                    <div>{row.kind_label}</div>
                    {row.store && (
                        <div className="text-muted-foreground text-xs">
                            {row.store}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'customer',
            header: t('orders.unified.columns.customer'),
            cell: (row) => (
                <div className="text-sm">
                    <div>{row.customer ?? '—'}</div>
                    {row.customer_phone && (
                        <div className="text-muted-foreground text-xs">
                            {row.customer_phone}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'total',
            header: t('orders.unified.columns.total'),
            align: 'end',
            sortable: true,
            cell: (row) => (
                <MoneyAmount amount={row.total} direction="neutral" />
            ),
        },
        {
            key: 'status',
            header: t('orders.unified.columns.status'),
            priority: 'primary',
            cell: (row) => (
                <StatusPill tone={row.status_tone} label={row.status_label} />
            ),
        },
        {
            key: 'payment',
            header: t('orders.unified.columns.payment'),
            cell: (row) =>
                row.payment_label ? (
                    <PaymentCell
                        tone={row.payment_tone}
                        label={row.payment_label}
                        method={row.payment_method ?? null}
                    />
                ) : (
                    <span className="text-muted-foreground text-sm">—</span>
                ),
        },
        {
            key: 'fulfillment',
            header: t('orders.unified.columns.fulfillment'),
            hiddenByDefault: true,
            cell: (row) =>
                row.fulfillment ? (
                    <StatusPill
                        tone={row.fulfillment.tone}
                        label={row.fulfillment.label}
                    />
                ) : (
                    <span className="text-muted-foreground text-sm">—</span>
                ),
        },
        {
            key: 'success_rate',
            header: t('orders.admin.columns_extra.success_rate'),
            cell: (row) => (
                <SuccessRateCell
                    rate={row.success_rate}
                    checkable={row.kind !== 'external'}
                />
            ),
        },
        {
            key: 'placed_at',
            header: t('orders.unified.columns.placed_at'),
            sortable: true,
            // Date over time, as in the admin list, so the column stays narrow.
            cell: (row) => {
                const placed = new Date(row.placed_at);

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
            cell: (row) => (
                <div className="flex justify-end gap-1">
                    {/* Customer history is inside the View drawer, as in the admin panel. */}
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="whitespace-nowrap"
                        onClick={() =>
                            setViewing({ kind: row.kind, id: row.id })
                        }
                        aria-label={t('orders.partner_view.open', {
                            reference: row.number,
                        })}
                        data-test="order-quick-view-open"
                    >
                        <Eye className="size-4" aria-hidden="true" />
                        {t('orders.partner_view.view')}
                    </Button>
                </div>
            ),
        },
    ];
    const columns = wholesale
        ? allColumns.filter((column) => !storeOnly.includes(column.key))
        : allColumns;

    return (
        <>
            <Head title={title} />

            <PageContainer>
                <PageHeader
                    title={title}
                    actions={
                        <>
                            {!wholesale && (
                                <Button asChild size="sm">
                                    <Link
                                        href={create_urls.create}
                                        data-test="new-store-order"
                                    >
                                        <Plus aria-hidden="true" />
                                        {t('store_orders.create.button')}
                                    </Link>
                                </Button>
                            )}
                            {filters.section !== 'store' &&
                                create_urls.wholesale && (
                                    <Button
                                        asChild
                                        size="sm"
                                        variant={
                                            wholesale ? 'default' : 'outline'
                                        }
                                    >
                                        <Link
                                            href={create_urls.wholesale}
                                            data-test="buy-wholesale"
                                        >
                                            <PackageOpen aria-hidden="true" />
                                            {t('orders.unified.buy_wholesale')}
                                        </Link>
                                    </Button>
                                )}
                            {/* A phone has room for the two ways of adding an
                                order and the export as an icon beside them. */}
                            <Button
                                variant="outline"
                                size="icon"
                                asChild
                                className="sm:hidden"
                            >
                                <a
                                    href={
                                        ordersExport({ query: exportQuery }).url
                                    }
                                    aria-label={t('orders.unified.export')}
                                >
                                    <Download aria-hidden="true" />
                                </a>
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                asChild
                                className="max-sm:hidden"
                            >
                                <a
                                    href={
                                        ordersExport({ query: exportQuery }).url
                                    }
                                >
                                    <Download aria-hidden="true" />
                                    {t('orders.unified.export')}
                                </a>
                            </Button>
                        </>
                    }
                />

                {/* One row that scrolls sideways on a phone rather than
                    breaking into two, the open list kept in view. */}
                <div
                    ref={sectionRow}
                    role="tablist"
                    aria-label={t('orders.unified.list_sections.label')}
                    className="bg-muted inline-flex w-fit max-w-full snap-x gap-1 overflow-x-auto rounded-lg p-1 max-lg:scrollbar-none"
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
                                data-section={key}
                                onClick={() => openSection(section)}
                                className={cn(
                                    'focus-visible:ring-ring flex shrink-0 snap-start items-center gap-2 rounded-md px-3 py-1.5 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                                    selected
                                        ? 'bg-background text-foreground font-medium shadow-sm'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {t(`orders.unified.list_sections.${key}`)}
                                <span className="bg-muted-foreground/10 rounded-full px-1.5 text-xs tabular-nums">
                                    {section_counts[key].toLocaleString(locale)}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <DataTable
                    columns={columns}
                    paginator={orders}
                    rowKey={(row) => `${row.kind}-${row.id}`}
                    caption={title}
                    searchPlaceholder={
                        wholesale
                            ? t('orders.unified.search_wholesale')
                            : t('orders.unified.search')
                    }
                    onlyReload={['orders', 'filters', 'section_counts']}
                    activeFilters={activeFilters}
                    filters={
                        <div className="flex flex-wrap items-center gap-2">
                            {sectionSources.length > 1 &&
                                select(
                                    'source',
                                    t('orders.unified.columns.source'),
                                    t('orders.unified.all_sources'),
                                    sectionSources,
                                )}
                            {options.stores.length > 0 &&
                                !wholesale &&
                                select(
                                    'store',
                                    t('orders.unified.columns.store'),
                                    t('orders.unified.all_stores'),
                                    options.stores,
                                )}
                            {select(
                                'status',
                                t('orders.unified.columns.status'),
                                t('orders.unified.all_statuses'),
                                options.statuses,
                            )}
                            {options.payments.length > 0 &&
                                select(
                                    'payment',
                                    t('orders.unified.columns.payment'),
                                    t('orders.unified.all_payments'),
                                    options.payments,
                                )}
                            <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                <span className="text-muted-foreground">
                                    {t('orders.unified.from')}
                                </span>
                                <Input
                                    type="date"
                                    className="h-8 w-full md:w-40"
                                    value={filters.from ?? ''}
                                    onChange={(event) =>
                                        setFilter(
                                            'from',
                                            event.target.value || undefined,
                                        )
                                    }
                                />
                            </label>
                            <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                <span className="text-muted-foreground">
                                    {t('orders.unified.to')}
                                </span>
                                <Input
                                    type="date"
                                    className="h-8 w-full md:w-40"
                                    value={filters.to ?? ''}
                                    onChange={(event) =>
                                        setFilter(
                                            'to',
                                            event.target.value || undefined,
                                        )
                                    }
                                />
                            </label>
                        </div>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0 space-y-0.5">
                                    <Link
                                        href={row.href}
                                        className="block truncate text-sm font-medium underline-offset-4 hover:underline"
                                    >
                                        {row.number}
                                    </Link>
                                    {!wholesale && (
                                        <div className="text-muted-foreground truncate text-xs">
                                            {row.kind_label}
                                            {row.store && ` · ${row.store}`}
                                        </div>
                                    )}
                                    <div className="truncate text-xs">
                                        {row.customer ?? '—'}
                                    </div>
                                </div>
                                <MoneyAmount
                                    amount={row.total}
                                    direction="neutral"
                                    className="shrink-0"
                                />
                            </div>
                            <div className="flex flex-wrap items-center gap-1.5">
                                <StatusPill
                                    tone={row.status_tone}
                                    label={row.status_label}
                                />
                                {row.payment_label && (
                                    <StatusPill
                                        tone={row.payment_tone}
                                        label={row.payment_label}
                                    />
                                )}
                            </div>
                            {/* The date, and the customer's history at the
                                card's end, on a line of their own. */}
                            <div className="flex min-h-8 items-center justify-between gap-3">
                                <span className="text-muted-foreground text-xs">
                                    {when(row.placed_at)}
                                </span>
                                <span className="-my-1 -mr-2.5 shrink-0">
                                    {history(row)}
                                </span>
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={ShoppingBag}
                            title={
                                filtered
                                    ? t('orders.unified.empty_filtered')
                                    : wholesale
                                      ? t('orders.unified.empty_wholesale')
                                      : t('orders.unified.empty')
                            }
                            description={
                                filtered
                                    ? undefined
                                    : wholesale
                                      ? t('orders.unified.empty_wholesale_help')
                                      : t('orders.unified.empty_help')
                            }
                        />
                    }
                />
            </PageContainer>

            <PartnerOrderQuickView
                order={viewing}
                onClose={() => setViewing(null)}
            />
        </>
    );
}

OrdersIndex.layout = {
    breadcrumbs: [{ title: 'nav.orders', href: index() }],
};
