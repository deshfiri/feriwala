import type { DiallingCode } from '@/components/forms/phone-field';
import type { Money } from '@/lib/money';
import type { IntendedResaleChannel, PlatformFeeLine } from '@/types/orders';
import type { AddressCard } from '@/components/address-book/address-choice';
import type { PaymentMethodChoice } from '@/components/payment-method-option';

/**
 * The ERP wholesale cart, exactly as the server prices it (§14).
 *
 * Nothing here is worked out in the browser: every price, total, stock figure and
 * quantity rule comes back from the server on every request.
 */
export type CartProblem =
    | 'unavailable'
    | 'choose_variation'
    | 'variation_unavailable'
    | 'below_minimum'
    | 'above_maximum'
    | 'insufficient_stock';

export type CartLine = {
    id: string;
    product: {
        slug: string;
        name: string;
        sku: string;
        image: { url: string; alt: string | null } | null;
    };
    variant: { sku: string; label: string } | null;
    quantity: number;
    min_order_quantity: number;
    max_order_quantity: number | null;
    available: number;
    unit_price: Money | null;
    base_price: Money | null;
    line_total: Money | null;
    unit_price_seen: Money | null;
    price_changed: boolean;
    problems: CartProblem[];
    purchasable: boolean;
};

export type CartSummary = {
    lines: CartLine[];
    subtotal: Money;
    /** On the subtotal, before any coupon (D140); null when there is none. */
    platform_fee?: PlatformFeeLine | null;
    /** The subtotal and the Platform fee; delivery, tax and coupons come at checkout. */
    total_so_far?: Money;
    line_count: number;
    has_problems: boolean;
    has_price_changes: boolean;
    ready_for_checkout: boolean;
    /** The wholesale minimum order rules, each met or not (D116); null for an empty cart. */
    requirements?: WholesaleRequirements | null;
};

/** Where a cart stands against the wholesale minimum order rules (D116). A rule switched off is null. */
export type WholesaleRequirements = {
    enabled: boolean;
    met: boolean;
    logic: 'or' | 'and';
    per_product: { minimum: number; met: boolean; lines_short: number } | null;
    order_amount: {
        required: Money;
        current: Money;
        met: boolean;
        /** Worked out by the server, 0 to 100. */
        percent: number;
    } | null;
    order_quantity: {
        required: number;
        current: number;
        met: boolean;
        percent: number;
    } | null;
    /** What is missing, in words; one "met" sentence when nothing is. */
    messages: string[];
};

/** One line on the checkout summary, priced by the server on this request. */
export type CheckoutLine = {
    id: string;
    name: string;
    sku: string;
    variant: string | null;
    quantity: number;
    /** The variation's photo, else the product's first; null without one. */
    image?: string | null;
    unit_price: Money;
    line_total: Money;
};

/** The code somebody entered, and whether it applies today and why not. */
export type CheckoutCoupon = {
    entered: string;
    accepted: boolean;
    code: string | null;
    name: string | null;
    discount: Money | null;
    reason: string | null;
    /** Banij applied it without a code (D124). */
    automatic?: boolean;
    /** A delivery coupon: it comes off delivery, not the goods. */
    delivery?: boolean;
};

/** Tax at one rate on this checkout, as the server's tax engine charged it. */
export type CheckoutTaxLine = {
    code: string;
    label: string;
    rate_basis_points: number;
    mode: 'exclusive' | 'inclusive';
    net: Money;
    tax: Money;
    gross: Money;
};

/** An address as the order would keep it. No identifier is ever sent. */
export type CheckoutAddress = {
    contact_name: string | null;
    contact_mobile: string | null;
    line_1: string | null;
    line_2: string | null;
    area: string | null;
    city: string | null;
    district: string | null;
    postcode: string | null;
    country: string | null;
};

export type CheckoutAddressType = 'billing' | 'shipping';

/** One of the Partner's saved addresses, as the checkout offers it. */
export type CheckoutAddressBookEntry = AddressCard;

export type CheckoutPaymentMethod = PaymentMethodChoice;

/**
 * A confirmation on the cart. `stale` means the checkout priced now is no longer
 * the one confirmed, or its payment method can no longer take the payment.
 */
export type CheckoutConfirmation = {
    status: 'confirmed' | 'stale';
    payment_method: CheckoutPaymentMethod;
    confirmed_at: string;
    total: Money;
    /** Part from the wallet, the rest through `payment_method` (D138). */
    pay_part_from_wallet?: boolean;
};

/**
 * The wallet cannot cover the order but has something to spend: it pays that,
 * and a gateway the rest (D138). Every figure is the server's.
 */
export type CheckoutWalletPart = {
    /** What the wallet can spend now. */
    balance: Money | null;
    /** What it pays of this order. */
    wallet: Money;
    /** What is left to pay online. */
    online: Money;
};

export type WholesaleDestination = 'warehouse' | 'address';

export type CheckoutSummary = {
    fingerprint: string;
    payment_methods: CheckoutPaymentMethod[];
    confirmation: CheckoutConfirmation | null;
    /** Null when the wallet covers the order, or has nothing to spend. */
    wallet_part?: CheckoutWalletPart | null;
    lines: CheckoutLine[];
    subtotal: Money;
    coupon: CheckoutCoupon | null;
    /** Coupon codes Banij gave this partner (D124). */
    given_coupons?: { code: string; name: string }[];
    discount: Money;
    /** What is paid for delivery, after any delivery coupon. */
    delivery: Money;
    /** False until there is an address delivery can be priced for (D160): the total is without it. */
    delivery_priced: boolean;
    /** The delivery zone's name; null when nothing is delivered or it is not priced. */
    delivery_area: string | null;
    delivery_free: boolean;
    /** What a heavy order adds, already in the charge. */
    delivery_weight: { grams: number; extra_kg: number; charge: Money } | null;
    /** Why delivery to the chosen address cannot be priced, in words. */
    delivery_problem: string | null;
    /** Delivery before its coupon. */
    delivery_charge?: Money;
    delivery_discount?: Money | null;
    tax: CheckoutTaxLine[];
    tax_added: Money;
    /** On the products after their discount, never on delivery or tax (D140). */
    platform_fee?: PlatformFeeLine | null;
    total: Money;
    addresses: Record<CheckoutAddressType, CheckoutAddress | null>;
    address_book: CheckoutAddressBookEntry[];
    selected_address_id: string | null;
    /** Adding an address without leaving checkout, with the address book's own form. */
    new_address?: {
        can_create: boolean;
        types: string[];
        dialling_codes: DiallingCode[];
    };
    ready_to_confirm: boolean;
    /** Store at Banij Warehouse or deliver to my address; null until chosen. */
    destination: WholesaleDestination | null;
    destinations: {
        value: WholesaleDestination;
        label: string;
        hint: string;
    }[];
    /** An order from this cart already waiting for payment (P4-9). */
    pending_order: { id: string; reference: string } | null;
    resale_channels: IntendedResaleChannel[];
};
