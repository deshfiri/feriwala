import { Link } from '@inertiajs/react';
import { Eye, Store } from 'lucide-react';
import { useState } from 'react';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import DataTable from '@/components/data-table/data-table';
import MoneyAmount from '@/components/money-amount';
import PartnerOrderQuickView from '@/components/orders/partner-order-quick-view';
import EmptyState from '@/components/states/empty-state';
import PaymentCell from '@/components/orders/payment-cell';
import SuccessRateCell from '@/components/orders/success-rate-cell';
import type { SuccessRate } from '@/components/orders/success-rate-cell';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { show as showStaffHistory } from '@/routes/admin/orders/customer-history';
import { show as showCustomerHistory } from '@/routes/orders/customer-history';
import type { Column, Paginator } from '@/types';

export type StoreOrderRow = {
    id: string;
    reference: string;
    storefront_reference: string | null;
    storefront: { id: string | null; name: string | null };
    partner: { id: string; name: string } | null;
    customer: string | null;
    step: string | null;
    step_label: string;
    status: string;
    fulfilment: string;
    courier: string;
    delivery: string;
    /** The one status a Partner reads: the order's step, then the courier's progress to the door. */
    progress: { value: string; label: string; tone: StatusTone };
    payment: string | null;
    /** `cod`, `online` or `partner_gateway`; null before a payment exists. */
    payment_method?: string | null;
    /** The customer's courier record (D47); absent while customer history is off for Partners. */
    success_rate?: SuccessRate;
    total: Money;
    placed_at: string;
};

/** How each payment status reads at a glance, in the colours the rest of Banij uses. */
const PAYMENT_TONES: Record<string, StatusTone> = {
    draft: 'neutral',
    initiated: 'info',
    pending: 'info',
    paid: 'success',
    failed: 'danger',
    cancelled: 'neutral',
    refunded: 'info',
    partially_refunded: 'info',
    reconciliation_required: 'warning',
    awaiting: 'warning',
    cod_pending: 'warning',
};

export type StoreOrderFilters = {
    partner?: string | null;
    storefront?: string | null;
    step?: string | null;
    payment?: string | null;
    from?: string | null;
    to?: string | null;
    search?: string | null;
};

type Option = { value: string; label: string };

type Props = {
    orders: Paginator<StoreOrderRow>;
    filters: StoreOrderFilters;
    steps: Option[];
    storefronts: Option[];
    partners?: Option[];
    payments?: string[];
    /** Staff see four separate badges; a Partner a simpler list. */
    forStaff: boolean;
    showUrl: (id: string) => string;
};

const selectClass =
    'border-input bg-background focus-visible:ring-ring h-9 rounded-lg border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * The Store Orders table, for staff (every Partner, four status badges) and for a
 * Partner (their own storefronts only). One component so the two lists cannot
 * drift apart; what each may see is decided by the server's query, not here.
 */
export default function StoreOrderList({
    orders,
    filters,
    steps,
    storefronts,
    partners,
    payments,
    forStaff,
    showUrl,
}: Props) {
    const { t, locale } = useTranslation();
    // The order open in the Partner's "View" drawer.
    const [viewing, setViewing] = useState<string | null>(null);
    const { setFilter } = useTableQuery({ only: ['orders', 'filters'] });
    const filtered = Object.values(filters).some(Boolean);
    // The filters tucked into the phone's filter sheet that are in force.
    const activeFilters = Object.entries(filters).filter(
        ([key, value]) => key !== 'search' && Boolean(value),
    ).length;

    const select = (
        key: keyof StoreOrderFilters,
        label: string,
        options: Option[],
    ) => (
        <select
            aria-label={label}
            value={filters[key] ?? ''}
            onChange={(event) =>
                setFilter(key as string, event.target.value || undefined)
            }
            className={selectClass}
        >
            <option value="">{label}</option>
            {options.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </select>
    );

    const badges = (row: StoreOrderRow) => (
        <div className="flex flex-wrap gap-1">
            {forStaff ? (
                <StatusPill
                    tone={
                        row.step === 'delivered' || row.step === 'completed'
                            ? 'success'
                            : row.step
                              ? 'info'
                              : 'danger'
                    }
                    label={row.step_label}
                />
            ) : (
                <StatusPill
                    tone={row.progress.tone}
                    label={row.progress.label}
                />
            )}
            {forStaff && (
                <>
                    <StatusPill
                        tone="neutral"
                        label={`${t('store_orders.fulfilment')}: ${t(`store_orders.axes.${row.fulfilment}`)}`}
                    />
                    <StatusPill
                        tone="neutral"
                        label={`${t('store_orders.courier_label')}: ${t(`store_orders.axes.${row.courier}`)}`}
                    />
                </>
            )}
        </div>
    );

    const history = (row: StoreOrderRow) => (
        <CustomerHistoryButton
            url={
                forStaff
                    ? showStaffHistory.url(row.id)
                    : showCustomerHistory.url(['website', row.id])
            }
            compact
        />
    );

    const columns: Column<StoreOrderRow>[] = [
        {
            key: 'reference',
            header: t('store_orders.columns.order'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={showUrl(row.id)}
                        className="font-mono text-sm font-medium underline-offset-4 hover:underline"
                    >
                        {row.reference}
                    </Link>
                    {row.storefront_reference && (
                        <div className="text-muted-foreground truncate font-mono text-xs">
                            {row.storefront_reference}
                        </div>
                    )}
                </div>
            ),
        },
        ...(forStaff
            ? [
                  {
                      key: 'partner',
                      header: t('store_orders.columns.partner'),
                      cell: (row: StoreOrderRow) => (
                          <span className="text-sm">{row.partner?.name}</span>
                      ),
                  },
              ]
            : []),
        {
            key: 'storefront',
            header: t('store_orders.columns.storefront'),
            cell: (row) => (
                <span className="text-sm">{row.storefront.name}</span>
            ),
        },
        {
            key: 'status',
            header: t('store_orders.columns.status'),
            cell: badges,
        },
        {
            key: 'payment',
            header: t('store_orders.payment'),
            cell: (row) =>
                row.payment ? (
                    <PaymentCell
                        tone={PAYMENT_TONES[row.payment] ?? 'neutral'}
                        label={t(
                            `orders.admin.payment_statuses.${row.payment}`,
                        )}
                        method={row.payment_method ?? null}
                    />
                ) : (
                    <span className="text-muted-foreground text-sm">—</span>
                ),
        },
        ...(forStaff
            ? []
            : [
                  {
                      key: 'success_rate',
                      header: t('orders.admin.columns_extra.success_rate'),
                      cell: (row: StoreOrderRow) => (
                          <SuccessRateCell rate={row.success_rate} />
                      ),
                  },
              ]),
        {
            key: 'total',
            header: t('store_orders.columns.total'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.total} />,
        },
        {
            key: 'placed',
            header: t('store_orders.columns.placed'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-sm">
                    {new Date(row.placed_at).toLocaleString(locale)}
                </span>
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <div className="flex justify-end gap-1">
                    {/* A Partner reads customer history inside the View drawer; staff have no drawer here. */}
                    {forStaff && history(row)}
                    {/* The Partner's "View" drawer; staff have their own order screens. */}
                    {!forStaff && (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            className="whitespace-nowrap"
                            onClick={() => setViewing(row.id)}
                            aria-label={t('orders.partner_view.open', {
                                reference: row.reference,
                            })}
                        >
                            <Eye className="size-4" aria-hidden="true" />
                            {t('orders.partner_view.view')}
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    return (
        <>
            <DataTable
                columns={columns}
                paginator={orders}
                rowKey={(row) => row.id}
                caption={t('store_orders.title')}
                searchPlaceholder={t('store_orders.search')}
                onlyReload={['orders', 'filters']}
                activeFilters={activeFilters}
                filters={
                    <>
                        {forStaff &&
                            partners &&
                            select(
                                'partner',
                                t('store_orders.filters.partner'),
                                partners,
                            )}
                        {select(
                            'storefront',
                            t('store_orders.filters.storefront'),
                            storefronts,
                        )}
                        {select(
                            'step',
                            t('store_orders.filters.status'),
                            steps,
                        )}
                        {forStaff &&
                            payments &&
                            select(
                                'payment',
                                t('store_orders.filters.payment'),
                                payments.map((value) => ({
                                    value,
                                    label: t(
                                        `orders.admin.payment_statuses.${value}`,
                                    ),
                                })),
                            )}
                        <input
                            type="date"
                            aria-label={t('store_orders.filters.from')}
                            value={filters.from ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'from',
                                    event.target.value || undefined,
                                )
                            }
                            className={selectClass}
                        />
                        <input
                            type="date"
                            aria-label={t('store_orders.filters.to')}
                            value={filters.to ?? ''}
                            onChange={(event) =>
                                setFilter('to', event.target.value || undefined)
                            }
                            className={selectClass}
                        />
                    </>
                }
                renderCard={(row) => (
                    <div className="space-y-2">
                        <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0">
                                <Link
                                    href={showUrl(row.id)}
                                    className="block truncate font-mono text-sm font-medium underline-offset-4 hover:underline"
                                >
                                    {row.reference}
                                </Link>
                                <div className="text-muted-foreground truncate text-xs">
                                    {forStaff ? `${row.partner?.name} · ` : ''}
                                    {row.storefront.name}
                                </div>
                            </div>
                            <MoneyAmount
                                amount={row.total}
                                className="shrink-0"
                            />
                        </div>
                        {/* The status, and the customer's history at the
                            card's end. */}
                        <div className="flex items-center justify-between gap-3">
                            <div className="min-w-0">{badges(row)}</div>
                            <span className="-my-1 -mr-2.5 shrink-0">
                                {history(row)}
                            </span>
                        </div>
                    </div>
                )}
                emptyState={
                    <EmptyState
                        icon={Store}
                        title={t(
                            filtered
                                ? 'store_orders.no_matches'
                                : 'store_orders.empty',
                        )}
                        description={t(
                            filtered
                                ? 'store_orders.no_matches_help'
                                : 'store_orders.empty_help',
                        )}
                    />
                }
            />

            {!forStaff && (
                <PartnerOrderQuickView
                    order={
                        viewing === null
                            ? null
                            : { kind: 'website', id: viewing }
                    }
                    onClose={() => setViewing(null)}
                />
            )}
        </>
    );
}
