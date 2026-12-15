import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { PartnerStockPlace, PartnerStockRow } from '@/types/inventory';

/**
 * The stock check's verdict on one row, in words (§33.9): the server decides
 * what disagrees; this only says whether anything did.
 */
export function PartnerStockCheckPill({ row }: { row: PartnerStockRow }) {
    const { t } = useTranslation();

    return row.issues.length === 0 ? (
        <StatusPill
            tone="success"
            label={t('inventory.partner_stock.check_ok')}
        />
    ) : (
        <StatusPill
            tone="warning"
            label={t('inventory.partner_stock.check_attention')}
        />
    );
}

/** A warehouse's name and code, or "Warehouse not known". */
export function PartnerStockPlaceName({ place }: { place: PartnerStockPlace }) {
    const { t } = useTranslation();

    if (place.warehouse === null) {
        return (
            <span className="text-warning">
                {t('inventory.partner_stock.unknown_warehouse')}
            </span>
        );
    }

    return (
        <>
            {place.warehouse.name}{' '}
            <span className="text-muted-foreground font-mono text-xs">
                {place.warehouse.code}
            </span>
        </>
    );
}

/** Where a row's units are, one line per warehouse, as the server counted them. */
export function PartnerStockPlaces({ row }: { row: PartnerStockRow }) {
    const { t } = useTranslation();

    if (row.warehouses.length === 0) {
        return (
            <span className="text-muted-foreground text-sm">
                {t('inventory.partner_stock.nothing_stored')}
            </span>
        );
    }

    return (
        <ul className="space-y-1 text-sm">
            {row.warehouses.map((place) => (
                <li key={place.warehouse?.id ?? 'unknown'} className="min-w-0">
                    <span className="truncate">
                        <PartnerStockPlaceName place={place} />
                    </span>
                    <span className="text-muted-foreground tabular-nums">
                        {' · '}
                        {t('inventory.partner_stock.free', {
                            count: place.free,
                        })}
                        {place.held > 0 &&
                            ` · ${t('inventory.partner_stock.held', {
                                count: place.held,
                            })}`}
                    </span>
                </li>
            ))}
        </ul>
    );
}
