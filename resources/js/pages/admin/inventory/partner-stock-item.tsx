import { Head } from '@inertiajs/react';
import { useState } from 'react';
import {
    ArrowLeft,
    ArrowRightLeft,
    Container,
    History,
    Layers,
} from '@/components/icons';
import BackLink from '@/components/back-link';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/inventory/partner-stock';
import {
    PARTNER_STOCK_BUCKETS,
    type PartnerStockLotRow,
    type PartnerStockPlace,
    type PartnerStockRow,
    type PartnerStockTransferRow,
    type WarehouseOption,
} from '@/types/inventory';
import {
    PartnerStockCheckPill,
    PartnerStockPlaceName,
} from './partner-stock-parts';
import TransferPartnerStockDialog from './transfer-partner-stock-dialog';

type Props = {
    item: PartnerStockRow;
    lots: PartnerStockLotRow[];
    transfers: PartnerStockTransferRow[];
    destinations: WarehouseOption[];
    can: { transfer: boolean };
};

const tableClass = 'w-full text-sm';
const headClass =
    'text-muted-foreground px-5 py-2 text-left text-xs font-medium';
const cellClass = 'px-5 py-3 align-top';

/**
 * One Partner's units of one BPC: where they are, the lots behind them, and
 * every move between Banij warehouses (My Products plan, step 6).
 *
 * The Partner's own figures sit at the top, unchanged by anything below: a move
 * only changes which warehouse holds the units.
 */
export default function AdminPartnerStockItem({
    item,
    lots,
    transfers,
    destinations,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const [moving, setMoving] = useState(false);

    const sources = item.warehouses.filter(
        (place): place is PartnerStockPlace & { warehouse: WarehouseOption } =>
            place.warehouse !== null && place.free > 0,
    );
    // Something to move, and somewhere else to move it to.
    const canMove =
        can.transfer &&
        sources.some((place) =>
            destinations.some(
                (warehouse) => warehouse.id !== place.warehouse.id,
            ),
        );

    const date = (value: string) => new Date(value).toLocaleDateString(locale);
    const dateTime = (value: string) => new Date(value).toLocaleString(locale);

    const warehouseName = (warehouse: WarehouseOption | null) => (
        <PartnerStockPlaceName place={{ warehouse, free: 0, held: 0 }} />
    );

    return (
        <>
            <Head title={item.sku} />

            <PageContainer>
                <PageHeader
                    title={item.sku}
                    description={`${item.business.name} · ${item.product.name}`}
                    actions={
                        <>
                            <Button variant="outline" asChild>
                                <BackLink href={index()}>
                                    <ArrowLeft
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('nav.partner_stock')}
                                </BackLink>
                            </Button>
                            {canMove && (
                                <Button onClick={() => setMoving(true)}>
                                    <ArrowRightLeft
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('inventory.partner_stock.transfer.open')}
                                </Button>
                            )}
                        </>
                    }
                />

                <SectionCard
                    title={t('inventory.partner_stock.item.figures')}
                    description={t(
                        'inventory.partner_stock.item.figures_description',
                    )}
                >
                    <dl className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                        {PARTNER_STOCK_BUCKETS.map((bucket) => (
                            <div key={bucket}>
                                <dt className="text-muted-foreground text-xs">
                                    {t(`inventory.buckets.${bucket}`)}
                                </dt>
                                <dd className="text-lg font-semibold tabular-nums">
                                    {item.buckets[bucket]}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </SectionCard>

                <SectionCard
                    title={t('inventory.partner_stock.item.check')}
                    actions={<PartnerStockCheckPill row={item} />}
                >
                    {item.issues.length === 0 ? (
                        <p className="text-sm">
                            {t('inventory.partner_stock.item.check_ok')}
                        </p>
                    ) : (
                        <Notice tone="warning" inset>
                            <ul className="list-disc space-y-1 ps-4">
                                {item.issues.map((issue) => (
                                    <li key={issue.code}>{issue.message}</li>
                                ))}
                            </ul>
                        </Notice>
                    )}
                </SectionCard>

                <SectionCard
                    title={t('inventory.partner_stock.item.warehouses')}
                    description={t(
                        'inventory.partner_stock.item.warehouses_description',
                    )}
                    contentClassName={
                        item.warehouses.length > 0 ? 'p-0' : undefined
                    }
                >
                    {item.warehouses.length === 0 ? (
                        <EmptyState
                            icon={Container}
                            title={t(
                                'inventory.partner_stock.item.warehouses_empty',
                            )}
                            description={t(
                                'inventory.partner_stock.item.warehouses_empty_help',
                            )}
                        />
                    ) : (
                        <table className={tableClass}>
                            <thead>
                                <tr>
                                    <th scope="col" className={headClass}>
                                        {t(
                                            'inventory.partner_stock.item.columns.warehouse',
                                        )}
                                    </th>
                                    <th
                                        scope="col"
                                        className={`${headClass} text-end`}
                                    >
                                        {t(
                                            'inventory.partner_stock.item.columns.free',
                                        )}
                                    </th>
                                    <th
                                        scope="col"
                                        className={`${headClass} text-end`}
                                    >
                                        {t(
                                            'inventory.partner_stock.item.columns.held',
                                        )}
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-border divide-y">
                                {item.warehouses.map((place) => (
                                    <tr key={place.warehouse?.id ?? 'unknown'}>
                                        <td className={cellClass}>
                                            <PartnerStockPlaceName
                                                place={place}
                                            />
                                        </td>
                                        <td
                                            className={`${cellClass} text-end tabular-nums`}
                                        >
                                            {place.free}
                                        </td>
                                        <td
                                            className={`${cellClass} text-end tabular-nums`}
                                        >
                                            {place.held}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </SectionCard>

                <SectionCard
                    title={t('inventory.partner_stock.item.lots')}
                    description={t(
                        'inventory.partner_stock.item.lots_description',
                    )}
                    contentClassName={lots.length > 0 ? 'p-0' : undefined}
                >
                    {lots.length === 0 ? (
                        <EmptyState
                            icon={Layers}
                            title={t('inventory.partner_stock.item.lots_empty')}
                            description={t(
                                'inventory.partner_stock.item.lots_empty_help',
                            )}
                        />
                    ) : (
                        <PagedList items={lots} pageKey="lots_page">
                            {(rows) => (
                                <div className="overflow-x-auto">
                                    <table className={tableClass}>
                                        <thead>
                                            <tr>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.warehouse',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.source',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.order',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.bought',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={`${headClass} text-end`}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.units',
                                                    )}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-border divide-y">
                                            {rows.map((lot) => (
                                                <tr key={lot.id}>
                                                    <td className={cellClass}>
                                                        {warehouseName(
                                                            lot.warehouse,
                                                        )}
                                                    </td>
                                                    <td className={cellClass}>
                                                        {lot.provenance_label}
                                                    </td>
                                                    <td
                                                        className={`${cellClass} font-mono text-xs`}
                                                    >
                                                        {lot.order ?? '—'}
                                                    </td>
                                                    <td
                                                        className={`${cellClass} whitespace-nowrap`}
                                                    >
                                                        {date(lot.purchased_at)}
                                                    </td>
                                                    <td
                                                        className={`${cellClass} text-end tabular-nums`}
                                                    >
                                                        {t(
                                                            'inventory.partner_stock.item.units_of',
                                                            {
                                                                remaining:
                                                                    lot.remaining,
                                                                quantity:
                                                                    lot.quantity,
                                                            },
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </PagedList>
                    )}
                </SectionCard>

                <SectionCard
                    title={t('inventory.partner_stock.item.transfers')}
                    description={t(
                        'inventory.partner_stock.item.transfers_description',
                    )}
                    contentClassName={transfers.length > 0 ? 'p-0' : undefined}
                >
                    {transfers.length === 0 ? (
                        <EmptyState
                            icon={History}
                            title={t(
                                'inventory.partner_stock.item.transfers_empty',
                            )}
                            description={t(
                                'inventory.partner_stock.item.transfers_empty_help',
                            )}
                        />
                    ) : (
                        <PagedList items={transfers} pageKey="transfers_page">
                            {(rows) => (
                                <div className="overflow-x-auto">
                                    <table className={tableClass}>
                                        <thead>
                                            <tr>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.when',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.from',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.to',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={`${headClass} text-end`}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.quantity',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.reason',
                                                    )}
                                                </th>
                                                <th
                                                    scope="col"
                                                    className={headClass}
                                                >
                                                    {t(
                                                        'inventory.partner_stock.item.columns.by',
                                                    )}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-border divide-y">
                                            {rows.map((transfer) => (
                                                <tr key={transfer.id}>
                                                    <td
                                                        className={`${cellClass} whitespace-nowrap`}
                                                    >
                                                        {dateTime(
                                                            transfer.created_at,
                                                        )}
                                                    </td>
                                                    <td className={cellClass}>
                                                        {warehouseName(
                                                            transfer.from,
                                                        )}
                                                    </td>
                                                    <td className={cellClass}>
                                                        {warehouseName(
                                                            transfer.to,
                                                        )}
                                                    </td>
                                                    <td
                                                        className={`${cellClass} text-end tabular-nums`}
                                                    >
                                                        {transfer.quantity}
                                                    </td>
                                                    <td
                                                        className={`${cellClass} text-muted-foreground`}
                                                    >
                                                        {transfer.reason}
                                                    </td>
                                                    <td className={cellClass}>
                                                        {transfer.actor ?? '—'}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </PagedList>
                    )}
                </SectionCard>
            </PageContainer>

            {canMove && (
                <TransferPartnerStockDialog
                    itemId={item.id}
                    sources={sources}
                    destinations={destinations}
                    open={moving}
                    onClose={() => setMoving(false)}
                />
            )}
        </>
    );
}

AdminPartnerStockItem.layout = {
    breadcrumbs: [
        {
            title: 'nav.partner_stock',
            href: index(),
        },
    ],
};
