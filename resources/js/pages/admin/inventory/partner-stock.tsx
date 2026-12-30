import { Head, Link } from '@inertiajs/react';
import {
    Boxes,
    CircleAlert,
    Container,
    Lock,
    PackageCheck,
    Warehouse,
} from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { index, show } from '@/routes/admin/inventory/partner-stock';
import type { Column, Paginator } from '@/types';
import {
    PARTNER_STOCK_BUCKETS,
    type PartnerStockFilters,
    type PartnerStockRow,
    type PartnerStockSummary,
    type WarehouseOption,
} from '@/types/inventory';
import {
    PartnerStockCheckPill,
    PartnerStockPlaces,
} from './partner-stock-parts';

type Props = {
    items: Paginator<PartnerStockRow>;
    filters: PartnerStockFilters;
    warehouses: WarehouseOption[];
    summary: PartnerStockSummary;
};

/**
 * Partners' stored units, by Banij warehouse, with the stock check (My
 * Products plan, step 6). Staff only: the Partner sees their totals in My
 * Products and never a warehouse.
 *
 * Every figure, and every disagreement, is the server's: nothing here adds a
 * column up or decides that a row is wrong.
 */
export default function AdminPartnerStock({
    items,
    filters,
    warehouses,
    summary,
}: Props) {
    const { t } = useTranslation();
    const { setFilter } = useTableQuery({ only: ['items', 'filters'] });

    const filtered = Boolean(
        filters.search || filters.warehouse || filters.check,
    );

    const columns: Column<PartnerStockRow>[] = [
        {
            key: 'business',
            header: t('inventory.partner_stock.columns.business'),
            cell: (row) => (
                <span className="text-sm font-medium">{row.business.name}</span>
            ),
        },
        {
            key: 'sku',
            header: t('inventory.partner_stock.columns.product'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={show(row.id)}
                        className="block truncate font-mono text-sm font-medium underline-offset-4 hover:underline"
                    >
                        {row.sku}
                    </Link>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.product.name}
                    </div>
                </div>
            ),
        },
        {
            key: 'by_warehouse',
            header: t('inventory.partner_stock.columns.by_warehouse'),
            cell: (row) => <PartnerStockPlaces row={row} />,
        },
        ...PARTNER_STOCK_BUCKETS.map((bucket): Column<PartnerStockRow> => ({
            key: bucket,
            header: t(`inventory.buckets.${bucket}`),
            align: 'end',
            priority: 'secondary',
            hiddenByDefault:
                bucket === 'sold' ||
                bucket === 'returned' ||
                bucket === 'damaged',
            cell: (row) => (
                <span className="tabular-nums">{row.buckets[bucket]}</span>
            ),
        })),
        {
            key: 'check',
            header: t('inventory.partner_stock.columns.check'),
            cell: (row) => <PartnerStockCheckPill row={row} />,
        },
    ];

    return (
        <>
            <Head title={t('inventory.partner_stock.title')} />

            <PageContainer>
                <PageHeader
                    title={t('inventory.partner_stock.title')}
                    description={t('inventory.partner_stock.description')}
                />

                <StatCardGrid className="lg:grid-cols-5">
                    <StatCard
                        icon={Boxes}
                        tone="brand"
                        label={t('inventory.partner_stock.summary.rows')}
                        value={summary.rows}
                    />
                    <StatCard
                        icon={PackageCheck}
                        tone="success"
                        label={t('inventory.partner_stock.summary.free_units')}
                        value={summary.free_units}
                    />
                    <StatCard
                        icon={Lock}
                        tone="info"
                        label={t('inventory.partner_stock.summary.held_units')}
                        value={summary.held_units}
                    />
                    <StatCard
                        icon={Warehouse}
                        tone={
                            summary.unknown_warehouse_units > 0
                                ? 'warning'
                                : 'neutral'
                        }
                        label={t(
                            'inventory.partner_stock.summary.unknown_warehouse_units',
                        )}
                        value={summary.unknown_warehouse_units}
                    />
                    <StatCard
                        icon={CircleAlert}
                        tone={
                            summary.needing_attention > 0
                                ? 'warning'
                                : 'neutral'
                        }
                        label={t(
                            'inventory.partner_stock.summary.needing_attention',
                        )}
                        value={summary.needing_attention}
                    />
                </StatCardGrid>

                <DataTable
                    columns={columns}
                    paginator={items}
                    rowKey={(row) => row.id}
                    caption={t('inventory.partner_stock.caption')}
                    searchPlaceholder={t('common.search.stock')}
                    searchHelp={t('inventory.partner_stock.search')}
                    onlyReload={['items', 'filters']}
                    filters={
                        <>
                            <NativeSelect
                                size="sm"
                                aria-label={t(
                                    'inventory.partner_stock.filter_warehouse',
                                )}
                                value={filters.warehouse ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'warehouse',
                                        event.target.value || undefined,
                                    )
                                }
                            >
                                <option value="">
                                    {t(
                                        'inventory.partner_stock.all_warehouses',
                                    )}
                                </option>
                                {warehouses.map((warehouse) => (
                                    <option
                                        key={warehouse.id}
                                        value={warehouse.id}
                                    >
                                        {warehouse.name} ({warehouse.code})
                                    </option>
                                ))}
                            </NativeSelect>

                            <NativeSelect
                                size="sm"
                                aria-label={t(
                                    'inventory.partner_stock.filter_check',
                                )}
                                value={filters.check ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'check',
                                        event.target.value || undefined,
                                    )
                                }
                            >
                                <option value="">
                                    {t('inventory.partner_stock.all_rows')}
                                </option>
                                <option value="attention">
                                    {t(
                                        'inventory.partner_stock.attention_only',
                                    )}
                                </option>
                            </NativeSelect>
                        </>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <Link
                                        href={show(row.id)}
                                        className="block truncate font-mono text-sm font-medium underline-offset-4 hover:underline"
                                    >
                                        {row.sku}
                                    </Link>
                                    <div className="text-muted-foreground truncate text-xs">
                                        {row.business.name} · {row.product.name}
                                    </div>
                                </div>
                                <PartnerStockCheckPill row={row} />
                            </div>
                            <PartnerStockPlaces row={row} />
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={Container}
                            title={t(
                                filtered
                                    ? 'inventory.partner_stock.no_matches'
                                    : 'inventory.partner_stock.empty',
                            )}
                            description={t(
                                filtered
                                    ? 'inventory.partner_stock.no_matches_help'
                                    : 'inventory.partner_stock.empty_help',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminPartnerStock.layout = {
    breadcrumbs: [
        {
            title: 'nav.partner_stock',
            href: index(),
        },
    ],
};
