import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    Check,
    MessageCircle,
    MessageSquareText,
    MoreHorizontal,
    Phone,
    PhoneCall,
    ShoppingCart,
    Settings,
    ClipboardList,
    Wallet,
    X,
} from '@/components/icons';
import UnfinishedOrderController from '@/actions/App/Http/Controllers/Erp/UnfinishedOrderController';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { ProductThumb } from '@/components/product-search-select';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import {
    NewOrderLink,
    NewOrderPopup,
} from '@/components/store-order-form/new-order-popup';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useConfirm } from '@/hooks/use-confirm';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { isZero, type Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import {
    create as createOrder,
    show as showOrder,
} from '@/routes/store-orders';
import type { Column, Paginator } from '@/types';
import UnfinishedSettings, {
    type UnfinishedStorefront,
} from './unfinished-settings';

export type UnfinishedRow = {
    id: string;
    name: string | null;
    mobile: string;
    email: string | null;
    address: string | null;
    website: { id: string; name: string };
    items: {
        sku: string;
        label: string;
        quantity: number;
        image: string | null;
    }[];
    goods_total: Money;
    status: 'waiting' | 'contacted' | 'ordered' | 'dismissed';
    status_label: string;
    status_tone: StatusTone;
    last_seen_at: string;
    sms: {
        count: number;
        sent_at: string | null;
        by_itself: boolean;
        possible: boolean;
    };
    whatsapp_url: string;
    order: { id: string; reference: string } | null;
    can_create_order: boolean;
};

type Props = {
    orders: Paginator<UnfinishedRow>;
    figures: {
        waiting: number;
        contacted: number;
        ordered: number;
        ordered_total: Money;
    };
    filters: { show: string; storefront: string | null };
    kept_days: number;
    sms: { price: Money; on: boolean };
    storefronts: UnfinishedStorefront[];
};

const SHOWS = ['open', 'ordered', 'dismissed', 'all'] as const;

const sayRefusal = (errors: Record<string, string>) => {
    const message = Object.values(errors)[0];

    if (message) {
        toast.error(message);
    }
};

/**
 * Orders shoppers began at the partner's checkouts and did not place (D99): who
 * they are, what they wanted, and the ways to win them back — call, WhatsApp,
 * an SMS with their basket's link, or taking the order for them.
 */
export default function UnfinishedOrders({
    orders,
    figures,
    filters,
    kept_days,
    sms,
    storefronts,
}: Props) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const { search, setFilter } = useTableQuery({
        only: ['orders', 'filters'],
    });
    const [settling, setSettling] = useState(false);

    const who = (row: UnfinishedRow) => row.name ?? row.mobile;

    const follow = (row: UnfinishedRow, status: 'contacted' | 'dismissed') =>
        router.patch(
            UnfinishedOrderController.follow.url(row.id),
            { status },
            { preserveScroll: true, onError: sayRefusal },
        );

    const dismiss = async (row: UnfinishedRow) => {
        if (
            await confirm({
                description: t('unfinished_orders.confirm_dismiss'),
                confirmLabel: t('unfinished_orders.actions.dismiss'),
            })
        ) {
            follow(row, 'dismissed');
        }
    };

    const remind = async (row: UnfinishedRow) => {
        if (
            await confirm({
                title: t('unfinished_orders.confirm_sms.title', {
                    mobile: row.mobile,
                }),
                description: isZero(sms.price)
                    ? t('unfinished_orders.confirm_sms.free')
                    : t('unfinished_orders.confirm_sms.body', {
                          price: sms.price.formatted,
                      }),
                confirmLabel: t('unfinished_orders.confirm_sms.send'),
                destructive: false,
            })
        ) {
            router.post(
                UnfinishedOrderController.remind.url(row.id),
                {},
                { preserveScroll: true, onError: sayRefusal },
            );
        }
    };

    const customer = (row: UnfinishedRow) => (
        <div className="min-w-0">
            <p className="truncate font-medium">
                {row.name ?? t('unfinished_orders.no_name')}
            </p>
            <p className="text-muted-foreground tabular text-sm">
                {row.mobile}
            </p>
        </div>
    );

    const products = (row: UnfinishedRow) => {
        const [first, ...others] = row.items;

        return (
            <div className="flex min-w-0 items-center gap-2.5">
                <ProductThumb
                    src={first.image}
                    label={first.label}
                    className="size-10 shrink-0 rounded-lg"
                />
                <div className="min-w-0 text-sm">
                    <p className="line-clamp-2">{first.label}</p>
                    <p className="text-muted-foreground text-xs">
                        {t('unfinished_orders.quantity', {
                            count: first.quantity,
                        })}
                        {others.length > 0 &&
                            ` · ${t('unfinished_orders.more_products', { count: others.length })}`}
                    </p>
                </div>
            </div>
        );
    };

    const status = (row: UnfinishedRow) => (
        <div className="space-y-1">
            <StatusPill tone={row.status_tone} label={row.status_label} />
            {row.order ? (
                <Link
                    href={showOrder(row.order.id)}
                    className="block font-mono text-xs underline-offset-4 hover:underline"
                >
                    {row.order.reference}
                </Link>
            ) : (
                row.sms.count > 0 && (
                    <p className="text-muted-foreground text-xs">
                        {t('unfinished_orders.sms_sent', {
                            count: row.sms.count,
                        })}
                    </p>
                )
            )}
        </div>
    );

    const left = (row: UnfinishedRow) => (
        <span className="text-sm">
            {new Date(row.last_seen_at).toLocaleString(locale, {
                dateStyle: 'medium',
                timeStyle: 'short',
            })}
        </span>
    );

    const actions = (row: UnfinishedRow) =>
        row.status !== 'ordered' && (
            <div className="flex flex-wrap items-center justify-end gap-1.5">
                <Button
                    variant="outline"
                    size="icon"
                    className="size-8"
                    asChild
                >
                    <a
                        href={`tel:${row.mobile}`}
                        aria-label={t('unfinished_orders.actions.call', {
                            name: who(row),
                        })}
                    >
                        <Phone className="size-4" aria-hidden="true" />
                    </a>
                </Button>
                <Button
                    variant="outline"
                    size="icon"
                    className="size-8"
                    asChild
                >
                    <a
                        href={row.whatsapp_url}
                        target="_blank"
                        rel="noreferrer"
                        aria-label={t('unfinished_orders.actions.whatsapp', {
                            name: who(row),
                        })}
                    >
                        <MessageCircle className="size-4" aria-hidden="true" />
                    </a>
                </Button>
                {sms.on && row.sms.possible && (
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        className="size-8"
                        onClick={() => void remind(row)}
                        aria-label={t('unfinished_orders.actions.sms', {
                            name: who(row),
                        })}
                    >
                        <MessageSquareText
                            className="size-4"
                            aria-hidden="true"
                        />
                    </Button>
                )}
                {row.can_create_order && (
                    <Button size="sm" asChild>
                        <NewOrderLink
                            href={
                                createOrder({
                                    query: { unfinished: row.id },
                                }).url
                            }
                        >
                            {t('unfinished_orders.actions.create')}
                        </NewOrderLink>
                    </Button>
                )}
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="size-8"
                            aria-label={t('unfinished_orders.actions.more', {
                                name: who(row),
                            })}
                        >
                            <MoreHorizontal
                                className="size-4"
                                aria-hidden="true"
                            />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        {row.status !== 'contacted' && (
                            <DropdownMenuItem
                                onSelect={() => follow(row, 'contacted')}
                            >
                                <Check aria-hidden="true" />
                                {t('unfinished_orders.actions.contacted')}
                            </DropdownMenuItem>
                        )}
                        {row.status !== 'dismissed' && (
                            <DropdownMenuItem
                                onSelect={() => void dismiss(row)}
                            >
                                <X aria-hidden="true" />
                                {t('unfinished_orders.actions.dismiss')}
                            </DropdownMenuItem>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        );

    const columns: Column<UnfinishedRow>[] = [
        {
            key: 'customer',
            header: t('unfinished_orders.columns.customer'),
            cell: customer,
        },
        {
            key: 'products',
            header: t('unfinished_orders.columns.products'),
            cell: products,
        },
        {
            key: 'total',
            header: t('unfinished_orders.columns.total'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.goods_total} />,
        },
        ...(storefronts.length > 1
            ? [
                  {
                      key: 'storefront',
                      header: t('unfinished_orders.columns.storefront'),
                      cell: (row: UnfinishedRow) => (
                          <span className="text-sm">{row.website.name}</span>
                      ),
                  },
              ]
            : []),
        {
            key: 'left',
            header: t('unfinished_orders.columns.left'),
            priority: 'secondary',
            cell: left,
        },
        {
            key: 'status',
            header: t('unfinished_orders.columns.status'),
            cell: status,
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: actions,
        },
    ];

    const filtered =
        search !== '' || filters.show !== 'open' || filters.storefront !== null;

    return (
        <NewOrderPopup>
            <Head title={t('unfinished_orders.title')} />

            <PageContainer>
                <PageHeader
                    title={t('unfinished_orders.title')}
                    description={t('unfinished_orders.description', {
                        days: kept_days,
                    })}
                    actions={
                        storefronts.length > 0 ? (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setSettling(true)}
                            >
                                <Settings
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t('unfinished_orders.actions.settings')}
                            </Button>
                        ) : undefined
                    }
                />

                <StatCardGrid>
                    <StatCard
                        label={t('unfinished_orders.figures.waiting')}
                        value={figures.waiting}
                        icon={ShoppingCart}
                        tone="warning"
                    />
                    <StatCard
                        label={t('unfinished_orders.figures.contacted')}
                        value={figures.contacted}
                        icon={PhoneCall}
                        tone="info"
                    />
                    <StatCard
                        label={t('unfinished_orders.figures.ordered')}
                        value={figures.ordered}
                        icon={ClipboardList}
                        tone="success"
                    />
                    <StatCard
                        label={t('unfinished_orders.figures.ordered_total')}
                        value={
                            <MoneyAmount
                                amount={figures.ordered_total}
                                size="inherit"
                            />
                        }
                        icon={Wallet}
                        tone="brand"
                    />
                </StatCardGrid>

                {orders.total === 0 && !filtered && (
                    <Notice tone="info">
                        {t('unfinished_orders.needs_update')}
                    </Notice>
                )}

                <DataTable
                    columns={columns}
                    paginator={orders}
                    rowKey={(row) => row.id}
                    caption={t('unfinished_orders.caption')}
                    searchPlaceholder={t('common.search.orders')}
                    searchHelp={t('unfinished_orders.search')}
                    onlyReload={['orders', 'filters']}
                    activeFilters={
                        [filters.show !== 'open', filters.storefront].filter(
                            Boolean,
                        ).length
                    }
                    filters={
                        <>
                            <NativeSelect
                                size="sm"
                                aria-label={t('unfinished_orders.filters.show')}
                                value={filters.show}
                                onChange={(event) =>
                                    setFilter(
                                        'show',
                                        event.target.value === 'open'
                                            ? undefined
                                            : event.target.value,
                                    )
                                }
                            >
                                {SHOWS.map((show) => (
                                    <option key={show} value={show}>
                                        {t(`unfinished_orders.filters.${show}`)}
                                    </option>
                                ))}
                            </NativeSelect>
                            {storefronts.length > 1 && (
                                <NativeSelect
                                    size="sm"
                                    aria-label={t(
                                        'unfinished_orders.filters.storefront',
                                    )}
                                    value={filters.storefront ?? ''}
                                    onChange={(event) =>
                                        setFilter(
                                            'storefront',
                                            event.target.value || undefined,
                                        )
                                    }
                                >
                                    <option value="">
                                        {t(
                                            'unfinished_orders.filters.all_storefronts',
                                        )}
                                    </option>
                                    {storefronts.map((one) => (
                                        <option
                                            key={one.value}
                                            value={one.value}
                                        >
                                            {one.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </>
                    }
                    renderCard={(row) => (
                        <div className="space-y-3">
                            <div className="flex items-start justify-between gap-3">
                                {customer(row)}
                                {status(row)}
                            </div>
                            {products(row)}
                            <div className="flex items-center justify-between gap-3">
                                <span className="text-muted-foreground">
                                    {left(row)}
                                </span>
                                <MoneyAmount
                                    amount={row.goods_total}
                                    className="font-medium"
                                />
                            </div>
                            {actions(row)}
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={ShoppingCart}
                            title={t(
                                filtered
                                    ? 'unfinished_orders.no_matches'
                                    : 'unfinished_orders.empty',
                            )}
                            description={t(
                                filtered
                                    ? 'unfinished_orders.no_matches_help'
                                    : 'unfinished_orders.empty_help',
                            )}
                        />
                    }
                />
            </PageContainer>

            <UnfinishedSettings
                open={settling}
                onClose={() => setSettling(false)}
                storefronts={storefronts}
                price={sms.price}
            />
        </NewOrderPopup>
    );
}
