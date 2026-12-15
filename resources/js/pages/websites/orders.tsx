import { Head, Link } from '@inertiajs/react';
import { Eye, ShoppingBag } from 'lucide-react';
import { useState } from 'react';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import DataTable from '@/components/data-table/data-table';
import MoneyAmount from '@/components/money-amount';
import PartnerOrderQuickView from '@/components/orders/partner-order-quick-view';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { show as showCustomerHistory } from '@/routes/orders/customer-history';
import { orderPaymentTone } from '@/lib/website-order';
import { go as manageWebsiteGo } from '@/routes/websites';
import { show as orderShow } from '@/routes/websites/orders';
import type { Column, Paginator } from '@/types';
import type { WebsiteOrderRow } from '@/types/website-order';

type Props = {
    website: {
        id: string;
        name: string;
        host?: string;
        status?: string;
        status_label?: string;
        unread_messages?: number;
    };
    orders: Paginator<WebsiteOrderRow>;
    filters: { search: string | null; status: string | null };
    statuses: { value: string; label: string }[];
};

/**
 * The orders one partner website took (§16.3, §18.4, P5-13, P6-8).
 *
 * This shop's own, and nobody else's: the list is scoped to the website on the
 * server, and an order of another partner's is not found at all.
 */
export default function WebsiteOrders({
    website,
    orders,
    filters,
    statuses,
}: Props) {
    const { t, locale } = useTranslation();
    // The order open in the "View" drawer beside the list.
    const [viewing, setViewing] = useState<string | null>(null);
    const { setFilter } = useTableQuery({ only: ['orders', 'filters'] });

    const when = (value: string) => new Date(value).toLocaleString(locale);

    const columns: Column<WebsiteOrderRow>[] = [
        {
            key: 'placed_at',
            header: t('website.orders.placed'),
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {when(row.placed_at)}
                </span>
            ),
        },
        {
            key: 'reference',
            header: t('website.orders.reference'),
            cell: (row) => (
                <div className="text-sm">
                    <Link
                        href={orderShow([website.id, row.id])}
                        className="font-medium underline-offset-4 hover:underline"
                    >
                        {row.reference}
                    </Link>
                    {row.storefront_reference && (
                        <div className="text-muted-foreground font-mono text-xs">
                            {row.storefront_reference}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'customer',
            header: t('website.orders.customer'),
            cell: (row) => <span className="text-sm">{row.customer}</span>,
        },
        {
            key: 'status',
            header: t('website.orders.status'),
            cell: (row) => (
                <div className="min-w-0 space-y-1 whitespace-nowrap">
                    <StatusPill tone={row.stage_tone} label={row.stage_label} />
                    {/* The exact status behind the stage, as Banij staff see it. */}
                    <div
                        className="text-muted-foreground text-xs"
                        data-test="order-detail-status"
                    >
                        {t(`orders.statuses.${row.status}`)}
                    </div>
                </div>
            ),
        },
        {
            key: 'payment',
            header: t('website.orders.payment'),
            cell: (row) => (
                <div className="space-y-1">
                    {row.payment_state === null ? (
                        <span className="text-muted-foreground text-sm">—</span>
                    ) : (
                        <StatusPill
                            tone={orderPaymentTone(row.payment_state)}
                            label={t(
                                `website.orders.payment_states.${row.payment_state}`,
                            )}
                        />
                    )}
                    <div className="text-muted-foreground text-xs">
                        {t(
                            `website.orders.payment_methods.${row.payment_method}`,
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'total',
            header: t('website.orders.total'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.total} />,
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <div className="flex justify-end gap-1">
                    <CustomerHistoryButton
                        url={showCustomerHistory.url(['website', row.id])}
                        compact
                    />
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
                </div>
            ),
        },
    ];

    return (
        <>
            <Head title={t('website.orders.title')} />

            <WebsiteWorkspace website={website} current="orders">
                <PageHeader
                    title={t('website.orders.title')}
                    description={t('website.orders.description', {
                        website: website.name,
                    })}
                />

                <DataTable
                    columns={columns}
                    paginator={orders}
                    rowKey={(row) => row.id}
                    caption={t('website.orders.title')}
                    searchPlaceholder={t('website.orders.search')}
                    onlyReload={['orders', 'filters']}
                    activeFilters={filters.status ? 1 : 0}
                    filters={
                        <select
                            aria-label={t('website.orders.status')}
                            value={filters.status ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'status',
                                    event.target.value || undefined,
                                )
                            }
                            className="border-input bg-background focus-visible:ring-ring h-9 w-44 rounded-lg border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none"
                        >
                            <option value="">
                                {t('website.orders.all_statuses')}
                            </option>
                            {statuses.map((status) => (
                                <option key={status.value} value={status.value}>
                                    {status.label}
                                </option>
                            ))}
                        </select>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <Link
                                        href={orderShow([website.id, row.id])}
                                        className="block truncate text-sm font-medium underline-offset-4 hover:underline"
                                    >
                                        {row.reference}
                                    </Link>
                                    <div className="text-muted-foreground truncate text-xs">
                                        {row.customer}
                                    </div>
                                </div>
                                <MoneyAmount
                                    amount={row.total}
                                    className="shrink-0"
                                />
                            </div>
                            {/* The state and when on the left, the customer's
                                history at the end of the same line. */}
                            <div className="flex items-center justify-between gap-2">
                                <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                    <StatusPill
                                        tone={row.status_tone}
                                        label={t(
                                            `orders.statuses.${row.status}`,
                                        )}
                                    />
                                    <span className="text-muted-foreground text-xs">
                                        {when(row.placed_at)}
                                    </span>
                                </div>
                                <CustomerHistoryButton
                                    url={showCustomerHistory.url([
                                        'website',
                                        row.id,
                                    ])}
                                    compact
                                />
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={ShoppingBag}
                            title={t('website.orders.empty')}
                            description={t('website.orders.empty_help')}
                        />
                    }
                />
            </WebsiteWorkspace>

            <PartnerOrderQuickView
                order={
                    viewing === null ? null : { kind: 'website', id: viewing }
                }
                onClose={() => setViewing(null)}
            />
        </>
    );
}

WebsiteOrders.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
