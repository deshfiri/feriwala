import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';

/**
 * What a Partner owes: for one sale (D72), or a due Banij added by hand (D122)
 * (App\Domain\Order\Queries\PartnerPayableBook).
 */
export type PartnerPayableRow = {
    id: string;
    reference: string;
    /** A sale's payable names its order; a manual due names why it is owed. */
    kind: 'order' | 'manual';
    status: 'pending' | 'partially_paid' | 'paid' | 'reversed' | 'cancelled';
    status_label: string;
    status_tone: StatusTone;
    order: { reference: string; url: string } | null;
    reason: string | null;
    staff_reference: string | null;
    /** Staff only: a Partner reads their own records. */
    partner: { name: string; number: string | null; url: string } | null;
    product: string | null;
    more_products: number;
    original: Money;
    /** Raised by staff since (D126). */
    increased: Money;
    /** What it stands at now. */
    amount: Money;
    /** Staff adjusted it at some point (D126). */
    adjusted: boolean;
    recovered: Money;
    reversed: Money;
    remaining: Money;
    created_at: string;
    settled_at: string | null;
    reversed_at: string | null;
};

export type PartnerPayableLine = {
    product: string;
    variant: string | null;
    sku: string | null;
    quantity: number;
    selling_unit_price: Money | null;
    wholesale_unit_price: Money | null;
    wholesale_unit_price_when_sold: Money | null;
    sold_for: Money | null;
    wholesale_total: Money | null;
    shortfall: Money | null;
};

export type PartnerPayableEntryRow = {
    id: string;
    type: 'recovered' | 'returned' | 'reversed' | 'increased';
    type_label: string;
    amount: Money;
    reason: string | null;
    by: string | null;
    transaction: { reference: string; url: string } | null;
    at: string;
};

export type PartnerPayableDetail = PartnerPayableRow & {
    /** A manual due: the member of staff for staff, "Banij" for the Partner. */
    raised_by: string | null;
    lines: PartnerPayableLine[];
    breakdown: {
        below_wholesale: Money | null;
        fees: Money | null;
        earned_on_other_products: Money | null;
    };
    entries: PartnerPayableEntryRow[];
};

/** Summed on the server, over the records the filters leave. */
export type PartnerPayableTotals = {
    original: Money;
    outstanding: Money;
    recovered: Money;
    reversed: Money;
    open: number;
};

export type PartnerPayableFilters = {
    search: string | null;
    status: string | null;
    from: string | null;
    to: string | null;
};

/** How what is owed can be paid now; worked out on the server. */
export type SettlePayable = {
    url: string;
    due: Money;
    /** What paying from the wallet would take; null when it holds nothing to spend. */
    from_wallet: Money | null;
    top_up: Money | null;
};

/** What the wallet pages say about it (App\Domain\Order\Queries\PartnerOwed). */
export type WalletOwed = {
    payables: Money;
    total: Money;
    top_up: Money;
    has_other_charges: boolean;
    url: string;
};

/** A Partner a due can be added for (staff only). */
export type DuePartnerOption = {
    id: string;
    label: string;
    note: string | null;
    words: string[];
};

/** What an adjustment would do, worked out on the server (D126). */
export type PayableAdjustmentPreview = {
    amount_before: Money;
    amount_after: Money;
    paid_before: Money;
    outstanding_before: Money;
    increase: Money;
    let_go: Money;
    refund: Money;
    paid_after: Money;
    outstanding_after: Money;
    status_after: PartnerPayableRow['status'];
    status_after_label: string;
    status_after_tone: StatusTone;
};
