import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import type { CheckoutAddress } from '@/types/wholesale';

/**
 * A wholesale order as its own account sees it (§10.2, P4-12).
 *
 * Every figure, status and state comes from the server. The page shows what the
 * order recorded and never works a total, a payment state or a stock state out
 * for itself.
 */
export type OrderStatusValue =
    | 'draft'
    | 'new'
    | 'pending_confirmation'
    | 'customer_verification_pending'
    | 'confirmed'
    | 'payment_pending'
    | 'paid'
    | 'processing'
    | 'stock_reserved'
    | 'ready_for_fulfillment'
    | 'picking'
    | 'packing'
    | 'ready_for_pickup'
    | 'courier_assigned'
    | 'shipped'
    | 'in_transit'
    | 'delivered'
    | 'completed'
    | 'delivery_failed'
    | 'on_hold'
    | 'cancelled'
    | 'return_requested'
    | 'return_approved'
    | 'returning'
    | 'returned'
    | 'refund_pending'
    | 'partially_refunded'
    | 'refunded';

export type OrderPaymentState =
    | 'awaiting'
    | 'confirming'
    | 'paid'
    | 'nothing_to_pay'
    | 'failed'
    | 'cancelled'
    | 'reconciliation'
    | 'refunded';

export type OrderStockState = 'held' | 'committed' | 'released' | 'attention';

/** Reporting only (D21, P4-14): never read by pricing, stock or eligibility. */
export type IntendedResaleChannel =
    | 'own_website'
    | 'social_media'
    | 'marketplace'
    | 'physical_shop'
    | 'wholesale'
    | 'other';

/**
 * The Platform fee on a wholesale order's products, part of its total (D140), and
 * the rate it was worked out at. Null wherever there is none: no empty line.
 */
export type PlatformFeeLine = { percent: string; amount: Money };

/** What the signed-in person may do to this order now, decided by the server. */
export type WholesaleOrderAbilities = {
    pay: boolean;
    cancel: boolean;
    /** A paid order Banij has not started processing: cancelling refunds it to the wallet. */
    cancel_refunds?: boolean;
};

export type WholesaleOrderSummary = {
    id: string;
    reference: string;
    status: OrderStatusValue;
    status_tone: StatusTone;
    payment_state: OrderPaymentState | null;
    placed_at: string;
    total: Money;
    item_count: number;
};

export type WholesaleOrderLine = {
    id: string;
    name: string;
    sku: string;
    variant: string | null;
    quantity: number;
    /** The variation's photo, else the product's first; null without one. */
    image?: string | null;
    unit_price: Money;
    subtotal: Money;
    discount: Money;
    tax: Money;
    total: Money;
    /** A Non-Conditional account's declared resale/COD amount (D-new). */
    resale_amount: Money | null;
};

export type WholesaleOrderDetail = WholesaleOrderSummary & {
    paid_at: string | null;
    cancelled_at: string | null;
    /** Its money arrived once it was cancelled, and went back. */
    paid_too_late?: boolean;
    placed_by: string | null;
    account_type: 'conditional' | 'non_conditional';
    /** "Send my stock to me": the Partner's own units, delivery charge only. */
    ships_partner_stock?: boolean;
    /** Held by staff. Once its time to pay is over, new time comes when it goes on. */
    on_hold?: boolean;
    lines: WholesaleOrderLine[];
    totals: {
        subtotal: Money;
        discount: Money;
        delivery: Money;
        /** The zone it was priced for (D160); null where nothing was delivered, and on older orders. */
        delivery_area?: string | null;
        /** One additional charge, by the name Banij gave it (D71). */
        extra_charge?: { amount: Money; label: string } | null;
        tax: Money;
        tax_included: Money;
        platform_fee?: PlatformFeeLine | null;
        total: Money;
    };
    coupon_code: string | null;
    customer_note: string | null;
    intended_resale_channel: IntendedResaleChannel | null;
    addresses: {
        billing: CheckoutAddress | null;
        shipping: CheckoutAddress | null;
    };
    payment: {
        reference: string;
        gateway: string | null;
        expires_at: string | null;
        window_open: boolean;
        /** Set only when paid part from the wallet and the rest online (D138). */
        online_amount?: Money | null;
        wallet_amount?: Money | null;
        /** Both parts paid; until then the wallet's is only set aside. */
        parts_paid?: boolean;
    } | null;
    stock: { state: OrderStockState; held_until: string | null };
    timeline: { status: OrderStatusValue; at: string; note: string | null }[];
    invoice: { id: string; number: string } | null;
    /** The wallet part's own invoice (D138). */
    wallet_invoice?: { id: string; number: string } | null;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
};
