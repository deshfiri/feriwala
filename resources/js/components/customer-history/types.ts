import type { RestrictionPanelData } from '@/components/restrictions/restrictions-panel';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';

/** One courier's answer about a number: `App\Domain\Risk\Courier\CourierRecord`. */
export type CourierHistoryRecord = {
    courier: string;
    label: string;
    total: number | null;
    delivered: number | null;
    returned: number | null;
    success_rate: number | null;
    rating: string | null;
    rating_label: string | null;
    reports: number | null;
};

/** A feature Banij stopped for a customer's number (D137); never why. */
export type CustomerRestriction = {
    feature: string;
    label: string;
    ends_at: string | null;
};

/** What `App\Domain\Risk\Queries\CustomerHistory` answers. */
export type CustomerHistory = {
    customer: {
        name: string | null;
        phone: string | null;
        has_number: boolean;
    };
    /** Staff see every shop; a Partner only their own. */
    scope: 'banij' | 'own';
    verification: {
        status: string;
        label: string;
        tone: StatusTone;
        times: number;
    };
    risk: {
        score: number;
        level: 'low' | 'medium' | 'high';
        level_label: string;
        tone: StatusTone;
        is_whitelisted: boolean;
        signals: { label: string; good: boolean; points: number | null }[];
    } | null;
    stats: {
        total: number;
        delivered: number;
        returned: number;
        cancelled: number;
        incomplete: number;
        success_rate: number | null;
    };
    orders: {
        number: string;
        shop: string | null;
        partner: string | null;
        status_label: string;
        status_tone: StatusTone;
        total: Money;
        placed_at: string;
        current: boolean;
        href: string | null;
    }[];
    couriers: {
        available: boolean;
        can_check: boolean;
        ask_now: boolean;
        checked_at: string | null;
        summary: {
            total: number | null;
            delivered: number | null;
            returned: number | null;
            success_rate: number | null;
            reports: number | null;
        } | null;
        records: CourierHistoryRecord[];
        /** How the summary's rate reads against the shop's own limit. */
        summary_tone: StatusTone;
    };
    list: { state: 'block' | 'allow' | null; reason: string | null };
    /** In force on every Banij website for this number. */
    restrictions: CustomerRestriction[];
    /** Staff only: the number's whole restrictions panel. */
    restriction_panel?: RestrictionPanelData | null;
    origin: {
        ip: string | null;
        browser: string | null;
        device: string | null;
    } | null;
    hold: {
        state: 'held' | 'released' | 'rejected';
        held_at: string | null;
        reviewed_by: string | null;
        note: string | null;
    } | null;
    /** What could not be asked, in words. */
    problems: Record<string, string> | string[];
    /** Where each thing is posted; null where this person may not do it. */
    urls: {
        check: string | null;
        list: string | null;
        hold: string | null;
        release: string | null;
        reject: string | null;
        /** Staff who may restrict customers; `update` holds `__restriction__`. */
        restrictions?: {
            store: string;
            update: string;
            remove: string;
        } | null;
    };
};
