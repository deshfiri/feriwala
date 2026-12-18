import type { ChartAxisTick, ChartSeries, ChartSlice } from '@/types';

export type MetricChange = {
    percent: string;
    direction: 'up' | 'down' | 'flat';
};

export type MetricValue = {
    kind: 'money' | 'count' | 'rate' | 'unavailable' | 'duration' | 'rating';
    formatted: string;
    available: boolean;
    previous?: string | null;
    change?: MetricChange | null;
    reason?: string;
    numerator?: number;
    denominator?: number;
};

/** Today so far, each figure against yesterday by this time. */
export type DashboardToday = {
    error?: boolean;
    gmv_placed?: MetricValue;
    orders?: MetricValue;
    gmv_delivered?: MetricValue;
    revenue?: MetricValue;
};

export type DashboardFilterState = {
    period: string;
    from: string | null;
    to: string | null;
    previous_from: string | null;
    previous_to: string | null;
    partner: { value: string; label: string } | null;
    website: { value: string; label: string } | null;
    granularity: 'day' | 'week' | 'month';
    /** Today in Dhaka: the picker offers no later day. */
    today: string;
    /** Each preset's first and last day as of now, worked out by the server. */
    ranges: Record<string, { from: string | null; to: string }>;
};

export type DashboardOption = { value: string; label: string };

export type RevenuePiece = MetricValue & { key: string; label: string };

export type DashboardKpis = {
    error?: boolean;
    gmv_placed?: MetricValue;
    gmv_delivered?: MetricValue;
    revenue?: { total: MetricValue; pieces: RevenuePiece[] };
    net_profit?: MetricValue;
    orders?: MetricValue;
    average_order?: MetricValue;
    active_partners?: MetricValue;
    live_websites?: MetricValue;
    customer_accounts?: MetricValue;
    wallet?: {
        profit_holding: MetricValue;
        outstanding_deductions: MetricValue;
    };
};

export type DashboardCharts = {
    error?: boolean;
    trend?: {
        granularity: string;
        series: ChartSeries[];
        orders: ChartSeries[];
        ticks: ChartAxisTick[];
    };
    stages?: {
        slices: ChartSlice[];
        total: number;
        awaiting_processing: number;
        in_delivery: number;
        delivery_success: MetricValue;
        cancellation: MetricValue;
        return: MetricValue;
    };
};

// Each panel is a loose record of figures; the page knows how to lay out each one.
export type DashboardPanels = Record<
    string,
    Record<string, unknown> & { error?: boolean; href?: string }
>;

export type DashboardLists = {
    error?: boolean;
    top_partners?: { id: string; name: string; orders: number; gmv: string }[];
    best_sellers?: {
        name: string;
        sku: string | null;
        quantity: number;
        sales: string;
    }[];
    recent_orders?: {
        id: string;
        reference: string;
        partner: string;
        stage: string;
        total: string;
        placed_at: string;
        href: string;
    }[];
    recent_payments?: {
        reference: string;
        partner: string | null;
        purpose: string;
        status: string;
        status_label: string;
        gateway: string | null;
        amount: string;
        at: string;
    }[];
};
