import { Head, Link, router } from '@inertiajs/react';
import {
    Download,
    Eye,
    PackageOpen,
    Plus,
    ClipboardList,
} from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import MoreFilters from '@/components/data-table/more-filters';
import { TOOLBAR_SELECT } from '@/components/data-table/toolbar-select';
import DateField from '@/components/forms/date-field';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import OrderStageBoard, {
    type OrderStageTab,
} from '@/components/orders/order-stage-board';
import PartnerOrderQuickView from '@/components/orders/partner-order-quick-view';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import PaymentCell from '@/components/orders/payment-cell';
import SuccessRateCell from '@/components/orders/success-rate-cell';
import StatusPill from '@/components/status-pill';
import {
    NewOrderLink,
    NewOrderPopup,
} from '@/components/store-order-form/new-order-popup';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { useUrlView } from '@/hooks/use-url-view';
import {
    exportMethod as ordersExport,
    index,
    storefront as storefrontOrders,
    wholesale as wholesaleOrders,
} from '@/routes/orders';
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

/** On the narrowest phones (320px) the header's buttons drop their icons, so all three fit one row. */
const NARROW_WORDS_ONLY = 'max-[359px]:[&_svg]:hidden';

const SECTIONS: (Section | null)[] = [null, 'store', 'wholesale'];

/** `?view=` names the order open in the drawer by its kind and id. */
const ORDER_VIEW = /^(website|wholesale|external)\.[0-9A-Za-z]{26}$/;

/** The kinds each section holds, as the server groups them. */
const SECTION_SOURCES: Record<Section, string[]> = {
    store: ['website', 'external'],
    wholesale: ['wholesale'],
};

type Props = {
    orders: Paginator<BusinessOrderRow>;
    filters: Filters;
    /** False for a business that only buys at wholesale: the wholesale list is all it has. */
    sells_to_customers: boolean;
    /** How many orders each tab would show under the other filters. */
    section_counts: { all: number; store: number; wholesale: number };
    /** One tile per stage, and how many orders each would show. */
    tabs: OrderStageTab[];
    counts: Record<string, number>;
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
    sells_to_customers,
    section_counts,
    tabs,
    counts,
    options,
    create_urls,
}: Props) {
    const { t, locale } = useTranslation();
    // The order open in the "View" drawer beside the list, kept for Back.
    const [drawer, setDrawer] = useUrlView(ORDER_VIEW);
    const [drawerKind, drawerId] = drawer?.split('.') ?? [];
    const viewing = drawer
        ? { kind: drawerKind as BusinessOrderRow['kind'], id: drawerId }
        : null;
    const { setFilter } = useTableQuery({
        only: ['orders', 'filters', 'section_counts', 'counts'],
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
    // Named as its menu item and its tab: "All orders", or the section open.
    const title = t(`orders.unified.list_sections.${filters.section ?? 'all'}`);

    // The board has every stage of Banij's; what is left for a menu are the
    // connected stores' own statuses, when an order has one.
    const storeStatuses = options.statuses.filter(
        ({ value }) => !tabs.some((tab) => tab.value === value),
    );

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
        storeStatuses.some(({ value }) => value === filters.status)
            ? filters.status
            : null,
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
            className={TOOLBAR_SELECT}
        >
            <option value="">{all}</option>
            {choices.map((choice) => (
                <option key={choice.value} value={choice.value}>
                    {choice.label}
                </option>
            ))}
        </NativeSelect>
    );

    // One way in, on the table and on a phone's card alike: View opens the
    // order beside the list, the customer's history inside it.
    const view = (row: BusinessOrderRow) => (
        <Button
            type="button"
            size="sm"
            variant="outline"
            className="whitespace-nowrap"
            onClick={() => setDrawer(`${row.kind}.${row.id}`)}
            aria-label={t('orders.partner_view.open', {
                reference: row.number,
            })}
            data-test="order-quick-view-open"
        >
            <Eye className="size-4" aria-hidden="true" />
            {/* Beside the rail the eye alone, so every column fits the
                table; its name is the button's label either way. */}
            <span className="md:max-2xl:sr-only">
                {t('orders.partner_view.view')}
            </span>
        </Button>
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
                <div className="flex justify-end gap-1">{view(row)}</div>
            ),
        },
    ];
    const columns = wholesale
        ? allColumns.filter((column) => !storeOnly.includes(column.key))
        : allColumns;

    return (
        <NewOrderPopup>
            <Head title={title} />

            <PageContainer>
                <PageHeader
                    title={title}
                    actions={
                        <>
                            {!wholesale && (
                                <Button
                                    asChild
                                    size="sm"
                                    className={NARROW_WORDS_ONLY}
                                >
                                    <NewOrderLink
                                        href={create_urls.create}
                                        data-test="new-store-order"
                                    >
                                        <Plus aria-hidden="true" />
                                        {t('store_orders.create.button')}
                                    </NewOrderLink>
                                </Button>
                            )}
                            {filters.section !== 'store' &&
                                create_urls.wholesale && (
                                    <Button
                                        asChild
                                        size="sm"
                                        className={NARROW_WORDS_ONLY}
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
                                order and the export as an icon beside them, their
                                height (`size-8`: 36px on a phone too). */}
                            <Button
                                variant="outline"
                                size="icon"
                                asChild
                                className="size-8 sm:hidden"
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

                <DataTable
                    board={
                        <OrderStageBoard
                            sectionsLabel={t(
                                'orders.unified.list_sections.label',
                            )}
                            // One kind of order needs no switch between kinds.
                            sections={(sells_to_customers ? SECTIONS : []).map(
                                (section) => {
                                    const key = section ?? 'all';

                                    return {
                                        key,
                                        label: t(
                                            `orders.unified.list_sections.short.${key}`,
                                        ),
                                        count: section_counts[key],
                                        active:
                                            (filters.section ?? null) ===
                                            section,
                                        onSelect: () => openSection(section),
                                        test: `order-section-${key}`,
                                    };
                                },
                            )}
                            stages={tabs}
                            counts={counts}
                            active={filters.status ?? 'all'}
                            onOpen={(stage) =>
                                setFilter(
                                    'status',
                                    stage === 'all' ? undefined : stage,
                                )
                            }
                        />
                    }
                    columns={columns}
                    paginator={orders}
                    rowKey={(row) => `${row.kind}-${row.id}`}
                    caption={title}
                    searchPlaceholder={t('common.search.orders')}
                    searchHelp={
                        wholesale
                            ? t('orders.unified.search_wholesale')
                            : t('orders.unified.search')
                    }
                    onlyReload={[
                        'orders',
                        'filters',
                        'section_counts',
                        'counts',
                    ]}
                    activeFilters={activeFilters}
                    inlineFilters
                    filters={
                        <>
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
                            {storeStatuses.length > 0 &&
                                select(
                                    'status',
                                    t('orders.unified.columns.status'),
                                    t('orders.unified.all_statuses'),
                                    storeStatuses,
                                )}
                            {options.payments.length > 0 &&
                                select(
                                    'payment',
                                    t('orders.unified.columns.payment'),
                                    t('orders.unified.all_payments'),
                                    options.payments,
                                )}
                            <MoreFilters
                                active={
                                    [filters.from, filters.to].filter(Boolean)
                                        .length
                                }
                            >
                                <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                    <span className="text-muted-foreground">
                                        {t('orders.unified.from')}
                                    </span>
                                    <DateField
                                        size="sm"
                                        className="w-full md:w-40"
                                        value={filters.from ?? ''}
                                        onChange={(value) =>
                                            setFilter(
                                                'from',
                                                value || undefined,
                                            )
                                        }
                                    />
                                </label>
                                <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                    <span className="text-muted-foreground">
                                        {t('orders.unified.to')}
                                    </span>
                                    <DateField
                                        size="sm"
                                        className="w-full md:w-40"
                                        value={filters.to ?? ''}
                                        onChange={(value) =>
                                            setFilter('to', value || undefined)
                                        }
                                    />
                                </label>
                            </MoreFilters>
                        </>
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
                            {/* The date, and View at the card's end, on a
                                line of their own. */}
                            <div className="flex min-h-8 items-center justify-between gap-3">
                                <span className="text-muted-foreground text-xs">
                                    {when(row.placed_at)}
                                </span>
                                <span className="shrink-0">{view(row)}</span>
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={ClipboardList}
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
                onClose={() => setDrawer(null)}
            />
        </NewOrderPopup>
    );
}

OrdersIndex.layout = {
    breadcrumbs: [{ title: 'nav.orders', href: index() }],
};
