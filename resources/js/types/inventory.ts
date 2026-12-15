import type { StatusTone } from '@/lib/status';

/**
 * Central stock, as the inventory screens receive it (§19).
 *
 * Counts only — no price ever travels with these rows.
 */
export const STOCK_BUCKETS = [
    'available',
    'reserved',
    'processing',
    'sold',
    'returned',
    'damaged',
    'allocated',
] as const;

export type StockBucket = (typeof STOCK_BUCKETS)[number];

export type StockBuckets = Record<StockBucket, number>;

export type WarehouseOption = {
    id: string;
    code: string;
    name: string;
    is_active: boolean;
};

export type WarehouseRow = WarehouseOption & {
    address: string | null;
    priority: number;
    is_default: boolean;
    /** What a shipping label prints as the sender and return address. */
    courier_contact_name: string | null;
    courier_phone: string | null;
    return_address_line: string | null;
    return_area: string | null;
    return_district: string | null;
    return_postcode: string | null;
    usable_for_courier_labels: boolean;
    /** Approved, active and complete: labels may name this warehouse. */
    ready_for_courier_labels: boolean;
    stock_items_count: number;
};

export type StockRow = {
    id: string;
    sku: string;
    product: { id: string | null; name: string; deleted: boolean };
    variant_id: string | null;
    warehouse: WarehouseOption;
    buckets: StockBuckets;
    low_stock_threshold: number | null;
    is_low: boolean;
    updated_at: string;
};

/** One movement of stock, with every bucket's figure before and after. */
export type StockMovementRow = {
    id: string;
    type: string;
    type_label: string;
    from: StockBucket | null;
    to: StockBucket | null;
    quantity: number;
    before: StockBuckets;
    after: StockBuckets;
    reason: string | null;
    actor: string | null;
    occurred_at: string;
};

/** Units set aside for an order, and how that ended if it has. */
export type StockReservationRow = {
    id: string;
    reference: string;
    kind: 'online_payment' | 'cod';
    kind_label: string;
    status: 'active' | 'committed' | 'released' | 'expired';
    status_label: string;
    status_tone: StatusTone;
    quantity: number;
    expires_at: string;
    ended_at: string | null;
    release_reason: string | null;
};

/** A change a person may make by hand, and the buckets it moves between. */
export type AdjustmentKindOption = {
    value: string;
    label: string;
    from: StockBucket | null;
    to: StockBucket | null;
};

/** Stock set aside for one business account on one stock item (P3-30). */
export type StockAllocationRow = {
    id: string;
    account: { id: string; name: string; can_trade: boolean };
    quantity: number;
    updated_at: string;
};

/** An allocation in the list across every stock item. */
export type StockAllocationListRow = StockAllocationRow & {
    sku: string;
    product: string;
    item_id: string;
    warehouse: { code: string; name: string; is_active: boolean };
};

/** A business account that can trade, offered in the allocate dialog. */
export type AccountOption = { id: string; name: string };

/** One SKU allocated to the reader's own business, without warehouse detail. */
export type OwnAllocationRow = {
    sku: string;
    product: string;
    quantity: number;
    updated_at: string;
};

/** A stockable unit found for the hold dialog: a product, or one variation. */
export type StockUnit = {
    product: string;
    variant: string | null;
    sku: string;
    name: string;
};

export type StockFilters = {
    search: string | null;
    warehouse: string | null;
    state: string | null;
    sort: string | null;
    direction: 'asc' | 'desc';
};

/** The six figures a Partner's own stock row keeps; no `allocated`. */
export const PARTNER_STOCK_BUCKETS = [
    'available',
    'reserved',
    'processing',
    'sold',
    'returned',
    'damaged',
] as const;

export type PartnerStockBucket = (typeof PARTNER_STOCK_BUCKETS)[number];

/** A Partner's units in one Banij warehouse, or in no known one (`null`). */
export type PartnerStockPlace = {
    warehouse: WarehouseOption | null;
    free: number;
    held: number;
};

/** Something the stock check found that does not add up, said in words. */
export type PartnerStockIssue = {
    code: 'free_units' | 'unknown_warehouse' | 'held_units';
    message: string;
};

/** One Partner's units of one BPC, for staff: never shown to the Partner. */
export type PartnerStockRow = {
    id: string;
    business: { id: string; name: string };
    sku: string;
    product: { name: string; deleted: boolean };
    buckets: Record<PartnerStockBucket, number>;
    warehouses: PartnerStockPlace[];
    issues: PartnerStockIssue[];
    updated_at: string;
};

export type PartnerStockFilters = {
    search: string | null;
    warehouse: string | null;
    check: 'attention' | null;
};

export type PartnerStockSummary = {
    rows: number;
    needing_attention: number;
    free_units: number;
    held_units: number;
    unknown_warehouse_units: number;
};

/** A batch of a Partner's free units in one warehouse, oldest first. */
export type PartnerStockLotRow = {
    id: string;
    warehouse: WarehouseOption | null;
    provenance: 'purchase' | 'opening' | 'adjustment' | 'transfer';
    provenance_label: string;
    order: string | null;
    purchased_at: string;
    remaining: number;
    quantity: number;
};

/** One move of a Partner's units between Banij warehouses. */
export type PartnerStockTransferRow = {
    id: string;
    from: WarehouseOption | null;
    to: WarehouseOption | null;
    quantity: number;
    reason: string;
    actor: string | null;
    created_at: string;
};
