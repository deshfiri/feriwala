import { Link, router } from '@inertiajs/react';
import { ShieldCheck } from '@/components/icons';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/fraud-protection';
import { show as showOrder } from '@/routes/admin/orders';
import { show as showHistory } from '@/routes/admin/orders/customer-history';
import type { Column, Paginator } from '@/types';
import type { FraudProtectionProps, RiskOrder } from './types';

/** Orders waiting for somebody to decide, and every order that was checked. */
export default function OrdersToCheck({
    orders,
    view,
}: {
    orders: Paginator<RiskOrder>;
    view: FraudProtectionProps['view'];
}) {
    const { t, locale } = useTranslation();

    const risk = (row: RiskOrder) => (
        <StatusPill
            tone={row.tone}
            label={`${row.score} · ${row.level_label}`}
        />
    );
    const status = (row: RiskOrder) => (
        <div className="space-y-1">
            <StatusPill
                tone={row.held ? 'warning' : row.status_tone}
                label={row.held ? t('fraud.hold.held') : row.status_label}
            />
            {row.reviewed && (
                <div className="text-muted-foreground text-xs">
                    {row.reviewed.by
                        ? t('fraud.orders.reviewed_by', {
                              label: row.reviewed.label,
                              name: row.reviewed.by,
                          })
                        : row.reviewed.label}
                </div>
            )}
        </div>
    );
    const order = (row: RiskOrder) => (
        <>
            <Link
                href={showOrder(row.id)}
                className="font-mono text-sm font-medium underline-offset-4 hover:underline"
            >
                {row.reference}
            </Link>
            <div className="text-muted-foreground text-xs">
                {new Date(row.placed_at).toLocaleString(locale)}
            </div>
        </>
    );

    const columns: Column<RiskOrder>[] = [
        {
            key: 'order',
            header: t('fraud.orders.columns.order'),
            cell: order,
        },
        {
            key: 'customer',
            header: t('fraud.orders.columns.customer'),
            cell: (row) => (
                <div className="text-sm">
                    <div>{row.customer ?? '—'}</div>
                    <div className="text-muted-foreground font-mono text-xs">
                        {row.phone}
                    </div>
                </div>
            ),
        },
        {
            key: 'shop',
            header: t('fraud.orders.columns.shop'),
            cell: (row) => (
                <div className="text-sm">
                    <div>{row.shop ?? '—'}</div>
                    <div className="text-muted-foreground text-xs">
                        {row.partner}
                    </div>
                </div>
            ),
        },
        {
            key: 'risk',
            header: t('fraud.orders.columns.risk'),
            cell: risk,
        },
        {
            key: 'reasons',
            header: t('fraud.orders.columns.reasons'),
            cell: (row) => (
                <span className="text-muted-foreground block max-w-64 text-xs whitespace-normal">
                    {row.reasons.join(', ') || '—'}
                </span>
            ),
        },
        {
            key: 'total',
            header: t('fraud.orders.columns.total'),
            align: 'end',
            cell: (row) => <MoneyAmount amount={row.total} />,
        },
        {
            key: 'status',
            header: t('fraud.orders.columns.status'),
            cell: status,
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <CustomerHistoryButton url={showHistory.url(row.id)} compact />
            ),
        },
    ];

    return (
        <DataTable
            columns={columns}
            paginator={orders}
            rowKey={(row) => row.id}
            caption={t('fraud.tabs.orders')}
            searchable={false}
            onlyReload={['orders']}
            filters={
                <NativeSelect
                    size="sm"
                    aria-label={t('fraud.tabs.orders')}
                    value={view}
                    onChange={(event) =>
                        router.get(
                            index({
                                query: {
                                    tab: 'orders',
                                    view: event.target.value,
                                },
                            }),
                            {},
                            { preserveScroll: true },
                        )
                    }
                    className="w-56"
                >
                    {(['held', 'risky', 'all'] as const).map((value) => (
                        <option key={value} value={value}>
                            {t(`fraud.orders.${value}`)}
                        </option>
                    ))}
                </NativeSelect>
            }
            renderCard={(row) => (
                <div className="space-y-2">
                    <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                            {order(row)}
                            <div className="text-muted-foreground truncate text-xs">
                                {[row.customer, row.phone]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </div>
                        </div>
                        <MoneyAmount amount={row.total} />
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {risk(row)}
                        {status(row)}
                    </div>
                    {row.reasons.length > 0 && (
                        <p className="text-muted-foreground text-xs">
                            {row.reasons.join(', ')}
                        </p>
                    )}
                    <CustomerHistoryButton
                        url={showHistory.url(row.id)}
                        compact
                    />
                </div>
            )}
            emptyState={
                <EmptyState
                    icon={ShieldCheck}
                    title={t(
                        view === 'held'
                            ? 'fraud.orders.empty_held'
                            : 'fraud.orders.empty',
                    )}
                />
            }
        />
    );
}
