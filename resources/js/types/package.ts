import type { StatusTone } from '@/lib/status';

import type { Money } from '@/lib/money';

/** A charge attached to a package (§8.1, §16.2). */
export type PackageChargeRow = {
    charge_type: string;
    amount: Money;
    frequency: string;
};

/**
 * What stands in the way of retiring a package (§8.1).
 *
 * Sent with the row rather than discovered on submit: a guard an administrator
 * only meets when they press the button is one they meet after writing a change
 * they now have to undo.
 */
export type PackageBlockers = {
    kyc_requirements?: string[];
    subscriptions?: string[];
};

/** What comes off a package in one kind of purchase (D156), as typed and in words. */
export type PackageDiscountRow = {
    type: 'percentage' | 'fixed';
    value: string;
    /** "50% off", "৳5,000.00 off". */
    label: string;
    /** What a new partner pays with it; null for an upgrade, which depends on the package held. */
    price: Money | null;
    percent_off: number | null;
};

/** A package's offer, for staff (D156). Null on a package that never had one. */
export type PackageOfferRow = {
    status: 'scheduled' | 'active' | 'expired' | 'disabled';
    status_label: string;
    status_tone: StatusTone;
    /** Running, or set to start. */
    is_live: boolean;
    /** Null when it is not for new registrations, or not for upgrades. */
    registration: PackageDiscountRow | null;
    upgrade: PackageDiscountRow | null;
    /** As the date box holds them, in Banij's timezone. */
    starts_at: string | null;
    ends_at: string | null;
    starts_label: string | null;
    ends_label: string | null;
    /** The offer as it is stored, sent back so a stale form cannot undo a newer change. */
    version: string;
};

/** A package's offer price in force, for partners (D156). */
export type PackageOffer = {
    price: Money;
    percent_off: number;
    ends_at: string | null;
    /** Its last day, a date with no time. */
    ends_label: string | null;
};

/** One package in the admin catalogue (§8.1). */
export type PackageRow = {
    /** The slug. §34.2 keeps database ids out of the client. */
    id: string;
    name: string;
    short_description: string | null;
    short_description_bn: string | null;
    description: string | null;

    /** What the card says (D136). */
    badge: string | null;
    badge_bn: string | null;
    card_lines: PackageCardLine[];
    /** The slug of the package this card says it includes. */
    builds_on: string | null;
    builds_on_name: string | null;

    /** The regular price. Formatted server-side, and the form's own default value. */
    fee: Money;
    offer: PackageOfferRow | null;
    registration_fee: Money | null;
    renewal_fee: Money | null;
    /** The least it may be sold for; no coupon goes below it (D124). */
    minimum_price: Money | null;
    required_deposit: Money;
    minimum_balance: Money;
    currency_code: string;

    validity_days: number | null;
    renewal_frequency: string | null;
    grace_period_days: number | null;

    available_from: string | null;
    available_until: string | null;

    is_active: boolean;
    is_public: boolean;
    is_archived: boolean;
    sort_order: number;

    subscriptions_count: number;

    /**
     * What the package grants, keyed by PackageFeature, for the settings the
     * editor offers: a limit of null is unlimited (D136).
     */
    features: Record<string, boolean | number | string | null>;
    charges: PackageChargeRow[];
    blockers: PackageBlockers;

    can: { update: boolean; archive: boolean };
};

/** One entitlement a package may set. */
export type PackageFeatureDefinition = {
    key: string;
    label: string;
    type: 'boolean' | 'limit' | 'text';
};

/**
 * An account's own subscription (§8.2, §8.4).
 *
 * Built from the terms captured at purchase, not the package as it stands
 * today — a limit shown here is the limit this account is actually held to.
 */
export type AccountSubscriptionRow = {
    id: string;
    /** The package name as it was sold, not as it may since have been renamed. */
    package: string | null;

    status: string;
    status_label: string;
    status_tone: StatusTone;
    /** Whether this state still grants the package's features (§8.4). */
    entitles: boolean;

    source: string;
    source_label: string;

    started_at: string | null;
    expires_at: string | null;
    grace_ends_at: string | null;
    cancelled_at: string | null;

    /** Whole days until the term ends; negative once it has. */
    days_remaining: number | null;
    in_grace_period: boolean;

    paid: Money | null;
    renewal_fee: Money | null;
    renewal_frequency: string | null;

    /** Only on the current term — the history rows omit it. */
    features?: {
        key: string;
        label: string;
        type: 'boolean' | 'limit' | 'text';
        /** Null on a limit means unlimited; zero means none at all (§8.1). */
        value: boolean | number | string | null;
    }[];

    /** Current term only: what it includes, as its card says it (D136). */
    card?: {
        name: string;
        badge: string | null;
        /** The package this one builds on: "Everything in …, plus:". */
        builds_on: string | null;
        lines: string[];
        is_lifetime: boolean;
    };
    /** Current term only: what it includes, in the comparison's groups (D136). */
    includes?: {
        key: string;
        group: string;
        group_label: string;
        label: string;
        kind: 'yes' | 'unlimited' | 'value';
        text: string;
    }[];
    /** Current term only: the package's price, as it was sold. */
    price?: Money | null;
    /** Current term only: a paid package is never cancelled or moved down. */
    is_paid_package?: boolean;
    /** Current term only: whether a bigger package is on sale. */
    can_upgrade?: boolean;
};

/** One line a package's card carries, in English and Bangla (D136). */
export type PackageCardLine = { en: string; bn: string | null };

/** What a package's card says to a partner, in their language (D136). */
export type PackageCardFace = {
    badge: string | null;
    short_description: string | null;
    builds_on: string | null;
    lines: string[];
    is_lifetime: boolean;
    validity_days: number | null;
};
