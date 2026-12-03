import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import type { Paginator } from '@/types';

export type RiskOrder = {
    id: string;
    reference: string;
    customer: string | null;
    phone: string | null;
    shop: string | null;
    partner: string;
    total: Money;
    placed_at: string;
    status_label: string;
    status_tone: StatusTone;
    score: number;
    level_label: string;
    tone: StatusTone;
    held: boolean;
    reasons: string[];
    reviewed: { label: string; by: string | null } | null;
};

export type ListEntry = {
    id: string;
    kind: 'mobile' | 'ip' | 'device';
    kind_label: string;
    effect: 'block' | 'allow';
    label: string;
    /** The Partner whose shops it covers; null for every shop. */
    partner: string | null;
    reason: string | null;
    by: string | null;
    added_at: string;
    expires_at: string | null;
    expired: boolean;
};

export type ProtectionSettings = {
    enabled: boolean;
    hold: boolean;
    hold_online: boolean;
    auto_courier_check: boolean;
    blocked_action: 'refuse' | 'hold';
    medium_at: number;
    high_at: number;
    partner_history: boolean;
    partner_courier: boolean;
    partner_lists: boolean;
    partner_review: boolean;
    courier_cache_hours: number;
    retention_days: number;
};

export type RuleKind = 'refuse' | 'add' | 'reduce';

export type Rule = {
    code: string;
    kind: RuleKind;
    enabled: boolean;
    limit: number | null;
    limit_unit: string | null;
    max_limit: number;
    window: number | null;
    window_unit: 'minutes' | 'hours' | null;
    points: number | null;
};

export type CourierService = {
    code: string;
    enabled: boolean;
    configured: boolean;
    fields: { name: string; saved: boolean }[];
};

export type WebsiteRow = {
    id: string;
    name: string;
    partner: string;
    /** Whether its customers are asked for the code now. */
    asks_code: boolean;
    /** What was chosen for it, before the rule for every website. */
    chosen: boolean;
    locked: boolean;
};

export type FraudProtectionProps = {
    tab: 'orders' | 'lists' | 'rules' | 'couriers' | 'websites';
    view: 'held' | 'risky' | 'all';
    search: string | null;
    enabled: boolean;
    held_count: number;
    orders: Paginator<RiskOrder> | null;
    entries: Paginator<ListEntry> | null;
    settings: ProtectionSettings | null;
    rules: Rule[] | null;
    couriers: CourierService[] | null;
    websites: Paginator<WebsiteRow> | null;
    verification: { required_everywhere: boolean; off_everywhere: boolean };
    can: {
        review: boolean;
        manage_settings: boolean;
        manage_couriers: boolean;
    };
};
