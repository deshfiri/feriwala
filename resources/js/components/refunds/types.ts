import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';

export type RefundRow = {
    id: string;
    reference: string;
    status: 'requested' | 'approved' | 'rejected' | 'processed' | 'failed';
    status_label: string;
    status_tone: StatusTone;
    kind: string;
    kind_label: string;
    amount: Money;
    business: { name: string; url: string | null };
    order: { reference: string; url: string | null } | null;
    case: { reference: string; url: string | null } | null;
    method: string | null;
    requested_by: string | null;
    requested_at: string | null;
};

export type RefundDetail = RefundRow & {
    reason: string;
    /** How much of it is a wholesale order's Platform fee (D140). */
    platform_fee: Money | null;
    component: string;
    customer: { name: string | null; phone: string | null } | null;
    payment: {
        reference: string;
        url: string;
        method: string | null;
        gateway_reference: string | null;
        paid: Money;
        refunded: Money;
        remaining: Money;
    };
    decision_note: string | null;
    failure_reason: string | null;
    hand_note: string | null;
    refund_reference: string | null;
    /** The way it was paid can give it back by itself. */
    sends_itself: boolean;
    /** It goes into the business's wallet: paid from there, or a wholesale order never delivered (D159). */
    to_wallet: boolean;
    in_flight: boolean;
    unanswered: boolean;
    steps: {
        key: 'requested' | 'approved' | 'rejected' | 'sent' | 'recorded';
        by: string | null;
        at: string | null;
    }[];
};

/** A refund of one order that waits for somebody, as its own pages show it. */
export type WaitingRefund = {
    id: string;
    reference: string;
    state: 'requested' | 'approved' | 'failed' | 'in_flight';
    amount: Money;
    url: string | null;
};

export type RefundTotals = Record<
    'requested' | 'to_send',
    { count: number; amount: Money }
>;

export type RefundFilters = { search: string | null; status: string | null };
