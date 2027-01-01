import { Head, Link } from '@inertiajs/react';
import { PackageX } from '@/components/icons';
import ListBoard, { BoardTiles } from '@/components/list-board';
import OrderController from '@/actions/App/Http/Controllers/Admin/OrderController';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { index as ordersIndex } from '@/routes/admin/orders';
import { index } from '@/routes/admin/orders/undelivered';
import type { Column, Paginator } from '@/types';

type State = 'open' | 'awaiting' | 'resent' | 'refund_requested' | 'refunded';

type UndeliveredRow = {
    id: string;
    reference: string;
    account: string | null;
    online: boolean;
    total: Money;
    delivery_status: { value: string; label: string };
    state: Exclude<State, 'open'>;
    attempt: number;
    limit: number;
    limit_reached: boolean;
    waiting_since: string | null;
    waiting_label: string | null;
    refund: { status_label: string; tone: StatusTone } | null;
};

const STATES: State[] = [
    'open',
    'awaiting',
    'resent',
    'refund_requested',
    'refunded',
];

const STATE_TONE: Record<Exclude<State, 'open'>, StatusTone> = {
    awaiting: 'warning',
    resent: 'info',
    refund_requested: 'warning',
    refunded: 'neutral',
};

/**
 * Every order that did not reach its customer (D56), longest waiting first.
 *
 * The list only says where each one stands; the decision — send it again, or
 * refund the customer who asked — is taken on the order itself.
 */
export default function UndeliveredOrders({
    orders,
    counts,
    filters,
    options,
}: {
    orders: Paginator<UndeliveredRow>;
    counts: Record<State, number>;
    filters: {
        state: State;
        partner: string | null;
        store: string | null;
        payment: 'online' | 'cod' | null;
    };
    /** The partners and stores that have an undelivered order. */
    options: {
        partners: { id: string; name: string }[];
        stores: { id: string; name: string }[];
    };
}) {
    const { t } = useTranslation();
    const { setFilter } = useTableQuery({
        only: ['orders', 'counts', 'filters'],
    });

    const select = (
        key: 'partner' | 'store' | 'payment',
        label: string,
        any: string,
        choices: { id: string; name: string }[],
    ) => (
        <NativeSelect
            size="sm"
            aria-label={label}
            value={filters[key] ?? ''}
            onChange={(event) =>
                setFilter(key, event.target.value || undefined)
            }
        >
            <option value="">{any}</option>
            {choices.map((choice) => (
                <option key={choice.id} value={choice.id}>
                    {choice.name}
                </option>
            ))}
        </NativeSelect>
    );

    const activeFilters = [
        filters.partner,
        filters.store,
        filters.payment,
    ].filter(Boolean).length;

    const columns: Column<UndeliveredRow>[] = [
        {
            key: 'order',
            header: t('undelivered.queue.columns.order'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={OrderController.show(row.id)}
                        className="block truncate font-mono text-sm font-medium underline-offset-4 hover:underline"
                    >
                        {row.reference}
                    </Link>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.account ?? '—'}
                    </div>
                </div>
            ),
        },
        {
            key: 'payment',
            header: t('undelivered.queue.columns.payment'),
            align: 'end',
            cell: (row) => (
                <div className="space-y-0.5 text-right">
                    <MoneyAmount amount={row.total} direction="neutral" />
                    <div className="text-muted-foreground text-xs">
                        {t(
                            row.online
                                ? 'undelivered.queue.online'
                                : 'undelivered.queue.cod',
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'delivery',
            header: t('undelivered.queue.columns.delivery'),
            priority: 'secondary',
            cell: (row) => row.delivery_status.label,
        },
        {
            key: 'attempt',
            header: t('undelivered.queue.columns.attempt'),
            cell: (row) => (
                <div className="space-y-0.5">
                    <div className="tabular-nums">
                        {t('undelivered.queue.attempt', {
                            attempt: String(row.attempt),
                            limit: String(row.limit),
                        })}
                    </div>
                    {row.limit_reached && (
                        <div className="text-danger text-xs">
                            {t('undelivered.queue.limit_reached')}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'waiting',
            header: t('undelivered.queue.columns.waiting'),
            priority: 'secondary',
            cell: (row) => row.waiting_label ?? '—',
        },
        {
            key: 'state',
            header: t('undelivered.queue.columns.state'),
            cell: (row) => (
                <div className="space-y-1">
                    <StatusPill
                        tone={STATE_TONE[row.state]}
                        label={t(`undelivered.queue.states.${row.state}`)}
                    />
                    {row.refund && row.state !== 'refunded' && (
                        <div className="text-muted-foreground text-xs">
                            {row.refund.status_label}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <Button variant="ghost" size="sm" asChild>
                    <Link href={OrderController.show(row.id)}>
                        {t('undelivered.queue.open')}
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title={t('undelivered.queue.title')} />

            <PageContainer>
                <PageHeader title={t('undelivered.queue.title')} />

                <DataTable
                    board={
                        <ListBoard>
                            <BoardTiles
                                label={t('undelivered.queue.title')}
                                items={STATES.map((state) => ({
                                    key: state,
                                    label: t(
                                        `undelivered.queue.states.${state}`,
                                    ),
                                    count: counts[state] ?? 0,
                                    active: filters.state === state,
                                    onSelect: () =>
                                        setFilter(
                                            'state',
                                            state === 'open'
                                                ? undefined
                                                : state,
                                        ),
                                    test: `undelivered-tab-${state}`,
                                }))}
                            />
                        </ListBoard>
                    }
                    columns={columns}
                    paginator={orders}
                    rowKey={(row) => row.id}
                    caption={t('undelivered.queue.caption')}
                    searchPlaceholder={t('common.search.orders')}
                    searchHelp={t('undelivered.queue.search_placeholder')}
                    onlyReload={['orders', 'counts', 'filters']}
                    activeFilters={activeFilters}
                    filters={
                        <>
                            {select(
                                'partner',
                                t('cases.filters.partner'),
                                t('cases.filters.all_partners'),
                                options.partners,
                            )}
                            {select(
                                'store',
                                t('cases.filters.store'),
                                t('cases.filters.all_stores'),
                                options.stores,
                            )}
                            {select(
                                'payment',
                                t('undelivered.queue.columns.payment'),
                                t('undelivered.queue.any_payment'),
                                (['online', 'cod'] as const).map((payment) => ({
                                    id: payment,
                                    name: t(`undelivered.queue.${payment}`),
                                })),
                            )}
                        </>
                    }
                    emptyState={
                        <ListEmptyState
                            icon={PackageX}
                            title={t(
                                activeFilters > 0
                                    ? 'common.table.no_results'
                                    : 'undelivered.queue.empty_title',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

UndeliveredOrders.layout = {
    breadcrumbs: [
        { title: 'nav.orders', href: ordersIndex() },
        { title: 'nav.undelivered_orders', href: index() },
    ],
};
