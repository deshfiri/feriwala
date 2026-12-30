import { Link } from '@inertiajs/react';
import {
    CircleAlert,
    CircleCheck,
    Coins,
    Receipt,
    Undo2,
} from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import DateField from '@/components/forms/date-field';
import MoneyAmount from '@/components/money-amount';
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
import type {
    PartnerPayableFilters,
    PartnerPayableRow,
    PartnerPayableTotals,
} from '@/components/partner-payables/types';
import type { Column, Paginator } from '@/types';

const ALL = 'all';
const RELOAD = ['payables', 'totals', 'filters'];

/**
 * What Partners owe, as a list: for sales below their wholesale price and dues
 * Banij added by hand. One table for staff, who see every Partner, and for a
 * Partner, who sees their own.
 */
export default function PayablesTable({
    payables,
    totals,
    filters,
    statuses,
    caption,
    detailUrl,
    staff = false,
}: {
    payables: Paginator<PartnerPayableRow>;
    totals: PartnerPayableTotals;
    filters: PartnerPayableFilters;
    statuses: { value: string; label: string }[];
    caption: string;
    detailUrl: (row: PartnerPayableRow) => string;
    /** Staff read every Partner's: the Partner is a column and can be searched. */
    staff?: boolean;
}) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: RELOAD });
    const when = (value: string) => new Date(value).toLocaleDateString(locale);
    const product = (row: PartnerPayableRow) =>
        row.product === null
            ? null
            : row.more_products === 0
              ? row.product
              : `${row.product}, ${t('payables.more_products', { count: row.more_products })}`;

    const columns: Column<PartnerPayableRow>[] = [
        {
            key: 'reference',
            header: t('payables.fields.reference'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={detailUrl(row)}
                        className="text-sm font-medium whitespace-nowrap underline-offset-4 hover:underline"
                    >
                        {row.reference}
                    </Link>
                    <div className="text-muted-foreground text-xs">
                        {when(row.created_at)}
                    </div>
                </div>
            ),
        },
        ...(staff
            ? [
                  {
                      key: 'partner',
                      header: t('payables.fields.partner'),
                      cell: (row: PartnerPayableRow) =>
                          row.partner && (
                              <div className="text-sm">
                                  <Link
                                      href={row.partner.url}
                                      className="underline-offset-4 hover:underline"
                                  >
                                      {row.partner.name}
                                  </Link>
                                  {row.partner.number && (
                                      <div className="text-muted-foreground text-xs">
                                          {row.partner.number}
                                      </div>
                                  )}
                              </div>
                          ),
                  },
              ]
            : []),
        {
            key: 'for',
            header: t('payables.fields.for'),
            cell: (row) =>
                row.order === null ? (
                    <div className="min-w-0 text-sm">
                        <span className="whitespace-nowrap">
                            {t('payables.manual.label')}
                        </span>
                        <div className="text-muted-foreground max-w-56 truncate text-xs">
                            {row.reason}
                        </div>
                    </div>
                ) : (
                    <div className="min-w-0 text-sm">
                        <Link
                            href={row.order.url}
                            className="whitespace-nowrap underline-offset-4 hover:underline"
                        >
                            {row.order.reference}
                        </Link>
                        <div className="text-muted-foreground max-w-56 truncate text-xs">
                            {product(row)}
                        </div>
                    </div>
                ),
        },
        {
            key: 'amount',
            header: t('payables.fields.amount'),
            align: 'end',
            priority: 'secondary',
            cell: (row) => <MoneyAmount amount={row.amount} />,
        },
        {
            key: 'recovered',
            header: t('payables.fields.recovered'),
            align: 'end',
            priority: 'secondary',
            cell: (row) => <MoneyAmount amount={row.recovered} />,
        },
        {
            key: 'remaining',
            header: t('payables.fields.remaining'),
            align: 'end',
            cell: (row) => (
                <MoneyAmount amount={row.remaining} className="font-medium" />
            ),
        },
        {
            key: 'status',
            header: t('payables.fields.status'),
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
                    <Link href={detailUrl(row)}>{t('payables.view')}</Link>
                </Button>
            ),
        },
    ];

    const filtered = Object.values(filters).some((value) => value !== null);

    return (
        <>
            <StatCardGrid>
                <StatCard
                    label={t('payables.totals.original')}
                    icon={Receipt}
                    tone="info"
                    value={
                        <MoneyAmount amount={totals.original} size="inherit" />
                    }
                />
                <StatCard
                    label={t('payables.totals.recovered')}
                    icon={CircleCheck}
                    tone="success"
                    value={
                        <MoneyAmount amount={totals.recovered} size="inherit" />
                    }
                />
                <StatCard
                    label={t('payables.totals.outstanding')}
                    icon={CircleAlert}
                    tone="danger"
                    value={
                        <MoneyAmount
                            amount={totals.outstanding}
                            size="inherit"
                        />
                    }
                />
                <StatCard
                    label={t('payables.totals.reversed')}
                    icon={Undo2}
                    value={
                        <MoneyAmount amount={totals.reversed} size="inherit" />
                    }
                />
            </StatCardGrid>

            <DataTable
                columns={columns}
                paginator={payables}
                rowKey={(row) => row.id}
                caption={caption}
                searchPlaceholder={t('common.search.payables')}
                searchHelp={t(
                    staff ? 'payables.search_staff' : 'payables.search_partner',
                )}
                onlyReload={RELOAD}
                activeFilters={
                    [filters.status, filters.from, filters.to].filter(Boolean)
                        .length
                }
                filters={
                    <div className="flex flex-wrap items-center gap-2">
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
                                className="w-full md:w-44"
                                aria-label={t('payables.fields.status')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('payables.all_statuses')}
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
                        {(['from', 'to'] as const).map((key) => (
                            <label
                                key={key}
                                className="grid w-full gap-1.5 text-sm md:flex md:w-auto md:items-center md:gap-1"
                            >
                                <span className="text-muted-foreground">
                                    {t(`payables.fields.${key}`)}
                                </span>
                                <DateField
                                    size="sm"
                                    className="w-full md:w-40"
                                    value={filters[key] ?? ''}
                                    onChange={(value) =>
                                        setFilter(key, value || undefined)
                                    }
                                />
                            </label>
                        ))}
                    </div>
                }
                renderCard={(row) => (
                    <div className="space-y-2">
                        <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                                <Link
                                    href={detailUrl(row)}
                                    className="block truncate text-sm font-medium"
                                >
                                    {row.reference}
                                </Link>
                                <div className="text-muted-foreground truncate text-xs">
                                    {[
                                        row.partner?.name,
                                        row.order?.reference ??
                                            t('payables.manual.label'),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </div>
                            </div>
                            <StatusPill
                                tone={row.status_tone}
                                label={row.status_label}
                            />
                        </div>
                        <dl className="grid grid-cols-3 gap-2 text-xs">
                            {(
                                ['amount', 'recovered', 'remaining'] as const
                            ).map((key) => (
                                <div key={key}>
                                    <dt className="text-muted-foreground">
                                        {t(`payables.fields.${key}`)}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={row[key]}
                                            size="small"
                                        />
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        <div className="text-muted-foreground text-xs">
                            {when(row.created_at)}
                        </div>
                    </div>
                )}
                emptyState={
                    <EmptyState
                        icon={Coins}
                        title={
                            filtered
                                ? t('payables.empty_filtered')
                                : t('payables.empty')
                        }
                        description={
                            filtered ? undefined : t('payables.empty_body')
                        }
                    />
                }
            />
        </>
    );
}
