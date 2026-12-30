import { Head } from '@inertiajs/react';
import {
    CircleCheck,
    Hourglass,
    Percent,
    Undo2,
    Wallet,
} from '@/components/icons';
import PeriodPicker from '@/components/admin-dashboard/period-picker';
import ScopePicker from '@/components/admin-dashboard/scope-picker';
import DataTable from '@/components/data-table/data-table';
import DataTableFilters from '@/components/data-table/data-table-filters';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import MaybeLink from '@/components/refunds/maybe-link';
import SectionCard from '@/components/section-card';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import { index } from '@/routes/admin/platform-fees';
import type { Column, Paginator } from '@/types';
import type {
    DashboardFilterState,
    DashboardOption,
} from '@/types/admin-dashboard';

type Figures = Record<'collected' | 'refunded' | 'net' | 'pending', Money>;

type FeeRecord = {
    id: string;
    type: 'collected' | 'refunded' | 'pending';
    type_label: string;
    type_tone: StatusTone;
    at: string;
    /** The order, or what Banij owes a vendor. */
    on: { reference: string | null; url: string | null };
    charged: { name: string | null; url: string | null };
    category_label: string;
    cause: string | null;
    products: Money;
    percent: string;
    amount: Money;
    given_back: boolean;
    transaction: { reference: string; url: string | null } | null;
};

type Props = {
    filters: DashboardFilterState & {
        vendor: DashboardOption | null;
        category: string | null;
        method: string | null;
        stage: string | null;
        type: string | null;
        search: string | null;
    };
    figures: {
        total: Figures;
        categories: (Figures & { category: string; label: string })[];
    };
    records: Paginator<FeeRecord>;
    choices: Record<
        'partners' | 'vendors' | 'categories' | 'methods' | 'stages',
        DashboardOption[]
    >;
};

const FIGURES = ['collected', 'refunded', 'net', 'pending'] as const;
const TYPES = ['collected', 'refunded', 'pending'] as const;

/** What the filters at the top change, and what the list's own do. */
const RELOAD = ['figures', 'records', 'filters'];
const RELOAD_LIST = ['records', 'filters'];

/**
 * What the Platform fee brought in (D140), with `report.view`: collected, given
 * back, the two together and what is still to come, over any days, for each
 * category and record by record. The filters at the top narrow the whole page;
 * the search and the kind of record, only the list.
 */
export default function PlatformFees({
    filters,
    figures,
    records,
    choices,
}: Props) {
    const { t, locale } = useTranslation();
    const { setFilter, setFilters } = useTableQuery({ only: RELOAD });
    const list = useTableQuery({ only: RELOAD_LIST });
    const word = (key: string) => t(`platform_fee.report.${key}`);
    const when = (value: string) => new Date(value).toLocaleDateString(locale);

    // One picker for whoever paid: a partner or a vendor, never both.
    const charged = filters.vendor
        ? `vendor:${filters.vendor.value}`
        : filters.partner
          ? `partner:${filters.partner.value}`
          : '';
    const chargeable = [
        ...choices.partners.map((one) => ({
            value: `partner:${one.value}`,
            label: one.label,
            note: word('filters.partner'),
        })),
        ...choices.vendors.map((one) => ({
            value: `vendor:${one.value}`,
            label: one.label,
            note: word('filters.vendor'),
        })),
    ];
    const chooseCharged = (value: string) => {
        const [kind, id] = value.split(':');

        setFilters({
            partner: kind === 'partner' ? id : undefined,
            vendor: kind === 'vendor' ? id : undefined,
        });
    };

    const selects = [
        ['category', 'category', 'categories'],
        ['method', 'filters.method', 'methods'],
        ['stage', 'filters.stage', 'stages'],
    ] as const;
    const narrowed = [
        charged,
        filters.category,
        filters.method,
        filters.stage,
    ].filter(Boolean).length;

    // In a row from `md` up, one under another in the sheet of a phone.
    const narrowing = (place: 'row' | 'sheet') => (
        <>
            <ScopePicker
                id={`platform-fees-charged-${place}`}
                label={word('filters.charged')}
                placeholder={word('filters.everyone')}
                options={chargeable}
                value={charged}
                clearLabel={word('filters.clear')}
                onSelect={chooseCharged}
                onClear={() => chooseCharged('')}
                className="col-span-1 sm:w-auto"
            />
            {selects.map(([key, label, all]) => (
                <NativeSelect
                    key={key}
                    aria-label={word(label)}
                    value={filters[key] ?? ''}
                    onChange={(event) =>
                        setFilter(key, event.target.value || undefined)
                    }
                >
                    <option value="">{word(`filters.${all}`)}</option>
                    {choices[all].map((choice) => (
                        <option key={choice.value} value={choice.value}>
                            {choice.label}
                        </option>
                    ))}
                </NativeSelect>
            ))}
        </>
    );

    const amount = (row: FeeRecord) => (
        <MoneyAmount
            amount={row.amount}
            direction={row.given_back ? 'debit' : 'neutral'}
            showSign={row.given_back}
            className="font-medium"
        />
    );
    const pill = (row: FeeRecord) => (
        <StatusPill tone={row.type_tone} label={row.type_label} />
    );

    const columns: Column<FeeRecord>[] = [
        {
            key: 'on',
            header: word('columns.on'),
            cell: (row) => (
                <div className="min-w-0">
                    <span className="text-sm font-medium whitespace-nowrap">
                        <MaybeLink href={row.on.url}>
                            {row.on.reference}
                        </MaybeLink>
                    </span>
                    <div className="text-muted-foreground text-xs">
                        {when(row.at)}
                    </div>
                </div>
            ),
        },
        {
            key: 'charged',
            header: word('columns.charged'),
            cell: (row) => (
                <div className="min-w-0 text-sm">
                    <MaybeLink href={row.charged.url}>
                        {row.charged.name}
                    </MaybeLink>
                    <div className="text-muted-foreground text-xs">
                        {row.category_label}
                    </div>
                </div>
            ),
        },
        {
            key: 'products',
            header: word('columns.products'),
            align: 'end',
            priority: 'secondary',
            cell: (row) => <MoneyAmount amount={row.products} />,
        },
        {
            key: 'percent',
            header: word('columns.percent'),
            align: 'end',
            priority: 'secondary',
            cell: (row) => `${row.percent}%`,
        },
        {
            key: 'amount',
            header: word('columns.amount'),
            align: 'end',
            cell: amount,
        },
        {
            key: 'type',
            header: word('columns.type'),
            cell: (row) => (
                <div className="min-w-0">
                    {pill(row)}
                    {row.cause && (
                        <div className="text-muted-foreground mt-1 text-xs">
                            {row.cause}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'transaction',
            header: word('columns.transaction'),
            priority: 'tertiary',
            cell: (row) =>
                row.transaction && (
                    <span className="text-sm whitespace-nowrap">
                        <MaybeLink href={row.transaction.url}>
                            {row.transaction.reference}
                        </MaybeLink>
                    </span>
                ),
        },
    ];

    const filtered =
        narrowed > 0 ||
        filters.period !== 'all_time' ||
        filters.type !== null ||
        filters.search !== null;

    return (
        <>
            <Head title={word('title')} />

            <PageContainer>
                <div className="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
                    <PageHeader
                        title={word('title')}
                        description={word('description')}
                    />
                    {/* The period's panel opens under these, at their right. */}
                    <div className="relative grid min-w-0 shrink-0 grid-cols-[minmax(0,1fr)_auto] gap-2 md:block [&>button]:h-10!">
                        <PeriodPicker
                            filters={filters}
                            onApply={(choice) =>
                                setFilters({
                                    period:
                                        choice.period === 'all_time'
                                            ? undefined
                                            : choice.period,
                                    from: choice.from,
                                    to: choice.to,
                                })
                            }
                        />
                        <DataTableFilters
                            filters={narrowing('sheet')}
                            activeCount={narrowed}
                        />
                    </div>
                </div>

                <div
                    role="group"
                    aria-label={word('filters.title')}
                    className="hidden items-center gap-4 md:grid md:grid-cols-2 lg:grid-cols-4"
                    data-test="platform-fee-filters"
                >
                    {narrowing('row')}
                </div>

                <StatCardGrid>
                    <StatCard
                        label={word('collected')}
                        icon={CircleCheck}
                        tone="success"
                        value={
                            <MoneyAmount
                                amount={figures.total.collected}
                                size="inherit"
                            />
                        }
                    />
                    <StatCard
                        label={word('refunded')}
                        icon={Undo2}
                        value={
                            <MoneyAmount
                                amount={figures.total.refunded}
                                size="inherit"
                            />
                        }
                    />
                    <StatCard
                        label={word('net')}
                        icon={Wallet}
                        tone="brand"
                        value={
                            <MoneyAmount
                                amount={figures.total.net}
                                size="inherit"
                            />
                        }
                    />
                    <StatCard
                        label={word('pending')}
                        icon={Hourglass}
                        tone="info"
                        value={
                            <MoneyAmount
                                amount={figures.total.pending}
                                size="inherit"
                            />
                        }
                    />
                </StatCardGrid>

                {/* One category says no more than the cards already do. */}
                {figures.categories.length > 1 && (
                    <CategoryTable figures={figures} />
                )}

                <DataTable
                    columns={columns}
                    paginator={records}
                    rowKey={(row) => row.id}
                    caption={word('records')}
                    searchPlaceholder={t('common.search.records')}
                    searchHelp={word('search')}
                    onlyReload={RELOAD_LIST}
                    actions={
                        <NativeSelect
                            size="sm"
                            aria-label={word('columns.type')}
                            value={filters.type ?? ''}
                            onChange={(event) =>
                                list.setFilter(
                                    'type',
                                    event.target.value || undefined,
                                )
                            }
                        >
                            <option value="">{word('filters.types')}</option>
                            {TYPES.map((type) => (
                                <option key={type} value={type}>
                                    {word(`types.${type}`)}
                                </option>
                            ))}
                        </NativeSelect>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <div className="truncate text-sm font-medium">
                                        <MaybeLink href={row.on.url}>
                                            {row.on.reference}
                                        </MaybeLink>
                                    </div>
                                    <div className="text-muted-foreground text-xs">
                                        {row.charged.name}
                                    </div>
                                    <div className="text-muted-foreground text-xs">
                                        {row.category_label}
                                    </div>
                                </div>
                                {pill(row)}
                            </div>
                            <dl className="grid grid-cols-3 gap-2 text-xs">
                                <div>
                                    <dt className="text-muted-foreground">
                                        {word('columns.products')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={row.products}
                                            size="small"
                                        />
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        {word('columns.percent')}
                                    </dt>
                                    <dd className="tabular-nums">
                                        {row.percent}%
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        {word('columns.amount')}
                                    </dt>
                                    <dd>{amount(row)}</dd>
                                </div>
                            </dl>
                            <div className="text-muted-foreground text-xs">
                                {[when(row.at), row.cause]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={Percent}
                            title={word(filtered ? 'empty_filtered' : 'empty')}
                            description={
                                filtered ? undefined : word('empty_body')
                            }
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

/**
 * Each category's figures and all of them together: a table, whose rows are
 * blocks of their own on a phone.
 */
function CategoryTable({ figures }: Pick<Props, 'figures'>) {
    const { t } = useTranslation();
    const word = (key: string) => t(`platform_fee.report.${key}`);
    const rows = [
        ...figures.categories,
        { ...figures.total, category: 'total', label: word('total') },
    ];

    return (
        <SectionCard title={word('by_category')} contentClassName="p-0">
            <table className="w-full table-fixed text-sm max-sm:block">
                <thead className="max-sm:hidden">
                    <tr className="text-muted-foreground text-2xs bg-surface-subtle border-b tracking-wider uppercase">
                        <th
                            scope="col"
                            className="h-10 w-[36%] pr-3 pl-5 text-left font-semibold"
                        >
                            {word('category')}
                        </th>
                        {FIGURES.map((figure) => (
                            <th
                                key={figure}
                                scope="col"
                                className="h-10 px-3 text-right font-semibold last:pr-5"
                            >
                                {word(figure)}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y max-sm:block">
                    {rows.map((row) => (
                        <tr
                            key={row.category}
                            className={cn(
                                'max-sm:grid max-sm:grid-cols-2 max-sm:gap-x-4 max-sm:gap-y-2 max-sm:px-4 max-sm:py-3',
                                row.category === 'total' &&
                                    'bg-surface-subtle font-semibold',
                            )}
                        >
                            <th
                                scope="row"
                                className={cn(
                                    'text-left max-sm:col-span-2 sm:h-11 sm:pr-3 sm:pl-5',
                                    row.category !== 'total' && 'font-medium',
                                )}
                            >
                                {row.label}
                            </th>
                            {FIGURES.map((figure) => (
                                <td
                                    key={figure}
                                    className="sm:px-3 sm:text-right sm:last:pr-5"
                                >
                                    <span className="text-muted-foreground block text-xs font-normal sm:hidden">
                                        {word(figure)}
                                    </span>
                                    <MoneyAmount amount={row[figure]} />
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </SectionCard>
    );
}

PlatformFees.layout = {
    breadcrumbs: [{ title: 'platform_fee.report.title', href: index() }],
};
