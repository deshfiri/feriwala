import { Head, Link } from '@inertiajs/react';
import { Hourglass, Send, Undo2 } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import MaybeLink from '@/components/refunds/maybe-link';
import type {
    RefundFilters,
    RefundRow,
    RefundTotals,
} from '@/components/refunds/types';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { index, show } from '@/routes/admin/refunds';
import type { Column, Paginator } from '@/types';

const ALL = 'all';
const RELOAD = ['refunds', 'totals', 'filters'];

/**
 * Every refund asked for, with `payment.view` (D75): what waits for a decision,
 * what waits to be given back, and what became of the rest.
 */
export default function AdminRefunds({
    refunds,
    totals,
    filters,
    statuses,
}: {
    refunds: Paginator<RefundRow>;
    totals: RefundTotals;
    filters: RefundFilters;
    statuses: { value: string; label: string }[];
}) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: RELOAD });
    const when = (value: string | null) =>
        value === null ? '' : new Date(value).toLocaleDateString(locale);
    const about = (row: RefundRow) =>
        [row.order?.reference, row.case?.reference].filter(Boolean).join(' · ');

    const columns: Column<RefundRow>[] = [
        {
            key: 'reference',
            header: t('refunds.fields.refund'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={show(row.id)}
                        className="text-sm font-medium whitespace-nowrap underline-offset-4 hover:underline"
                    >
                        {row.reference}
                    </Link>
                    <div className="text-muted-foreground text-xs">
                        {when(row.requested_at)}
                    </div>
                </div>
            ),
        },
        {
            key: 'for',
            header: t('refunds.fields.for'),
            cell: (row) => (
                <div className="min-w-0 text-sm">
                    {row.kind_label}
                    <div className="text-muted-foreground text-xs whitespace-nowrap">
                        {row.order && (
                            <MaybeLink href={row.order.url}>
                                {row.order.reference}
                            </MaybeLink>
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'business',
            header: t('refunds.fields.business'),
            cell: (row) => (
                <span className="text-sm">
                    <MaybeLink href={row.business.url}>
                        {row.business.name}
                    </MaybeLink>
                </span>
            ),
        },
        {
            key: 'method',
            header: t('refunds.fields.method'),
            priority: 'secondary',
            cell: (row) => <span className="text-sm">{row.method}</span>,
        },
        {
            key: 'amount',
            header: t('refunds.fields.amount'),
            align: 'end',
            cell: (row) => (
                <MoneyAmount amount={row.amount} className="font-medium" />
            ),
        },
        {
            key: 'status',
            header: t('refunds.fields.status'),
            cell: (row) => (
                <StatusPill tone={row.status_tone} label={row.status_label} />
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <Button variant="ghost" size="sm" asChild>
                    <Link href={show(row.id)}>{t('refunds.view')}</Link>
                </Button>
            ),
        },
    ];

    const filtered = Object.values(filters).some((value) => value !== null);

    return (
        <>
            <Head title={t('refunds.title')} />

            <PageContainer>
                <PageHeader
                    title={t('refunds.title')}
                    description={t('refunds.description')}
                />

                <StatCardGrid>
                    {(['requested', 'to_send'] as const).map((key) => (
                        <StatCard
                            key={key}
                            icon={key === 'requested' ? Hourglass : Send}
                            tone={key === 'requested' ? 'warning' : 'info'}
                            label={t(`refunds.totals.${key}`)}
                            value={
                                <MoneyAmount
                                    amount={totals[key].amount}
                                    size="inherit"
                                />
                            }
                            hint={t('refunds.totals.count', {
                                count: totals[key].count.toLocaleString(locale),
                            })}
                        />
                    ))}
                </StatCardGrid>

                <DataTable
                    columns={columns}
                    paginator={refunds}
                    rowKey={(row) => row.id}
                    caption={t('refunds.title')}
                    searchPlaceholder={t('common.search.refunds')}
                    searchHelp={t('refunds.search')}
                    onlyReload={RELOAD}
                    activeFilters={filters.status === null ? 0 : 1}
                    filters={
                        <Select
                            value={filters.status ?? ALL}
                            onValueChange={(value) =>
                                setFilter(
                                    'status',
                                    value === ALL ? undefined : value,
                                )
                            }
                        >
                            <SelectTrigger
                                size="sm"
                                className="w-full md:w-48"
                                aria-label={t('refunds.fields.status')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('refunds.all')}
                                </SelectItem>
                                {statuses.map((status) => (
                                    <SelectItem
                                        key={status.value}
                                        value={status.value}
                                    >
                                        {status.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <Link
                                        href={show(row.id)}
                                        className="block truncate text-sm font-medium"
                                    >
                                        {row.reference}
                                    </Link>
                                    <div className="text-muted-foreground truncate text-xs">
                                        {[row.kind_label, about(row)]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </div>
                                </div>
                                <StatusPill
                                    tone={row.status_tone}
                                    label={row.status_label}
                                />
                            </div>
                            <div className="flex items-end justify-between gap-2">
                                <div className="text-muted-foreground min-w-0 truncate text-xs">
                                    {row.business.name} ·{' '}
                                    {when(row.requested_at)}
                                </div>
                                <MoneyAmount
                                    amount={row.amount}
                                    className="font-medium"
                                />
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={Undo2}
                            title={t(
                                filtered
                                    ? 'refunds.empty_filtered'
                                    : 'refunds.empty',
                            )}
                            description={
                                filtered ? undefined : t('refunds.empty_body')
                            }
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminRefunds.layout = {
    breadcrumbs: [{ title: 'refunds.title', href: index() }],
};
