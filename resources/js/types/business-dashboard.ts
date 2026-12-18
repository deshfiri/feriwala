import type { StatusTone } from '@/lib/status';
import type { ChartAxisTick, ChartSeries } from '@/types/chart';

/**
 * What Banij's own dashboard, a Partner's and a Vendor's are made of. Every
 * figure arrives written out by the server; nothing here is worked out again.
 */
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

export type DashboardOption = { value: string; label: string };

export type DashboardFilterState = {
    period: string;
    from: string | null;
    to: string | null;
    previous_from: string | null;
    previous_to: string | null;
    /** The time the comparison stops at, when that is part-way through a day. */
    previous_until: string | null;
    partner: { value: string; label: string } | null;
    website: { value: string; label: string } | null;
};

/** A part that could not be worked out says so; the rest of the page stands. */
export type Loaded<T> = T & { error?: boolean };

/** One thing followed over time: its figure, and the line drawn under it. */
export type Measure = {
    key: string;
    label: string;
    hint: string;
    metric: MetricValue;
    /** This period, and behind it the one before when there is one. */
    series: ChartSeries[];
    ticks: ChartAxisTick[];
    empty: boolean;
};

export type PerformanceData = Loaded<{
    granularity: 'hour' | 'day' | 'week' | 'month';
    measures: Measure[];
}>;

/** What a part of a bar is painted in: a status, the accent, or a chart colour. */
export type SegmentTone = StatusTone | 'brand' | 1 | 2 | 3 | 4 | 5;

export type Segment = {
    key: string;
    label: string;
    tone: SegmentTone;
    value: number;
    formatted: string;
    /** Its part of the whole, as a percentage. */
    share?: string | null;
    change?: MetricChange | null;
    href?: string;
};

export type StagesData = Loaded<{
    pipeline?: Segment[];
    total?: number;
    delivery_success?: MetricValue;
    cancellation?: MetricValue;
    return?: MetricValue;
}>;

export type Insight = {
    key: string;
    tone: 'success' | 'warning' | 'danger' | 'info';
    title: string;
    body: string;
    href: string | null;
};

export type InsightsData = Loaded<{ items?: Insight[] }>;

export type RankedRow = {
    key: string;
    name: string;
    note?: string | null;
    value: string;
    extra?: string;
    /** How long its bar is, against the first row's. */
    bar: string | null;
    href?: string;
};

export type RecentRow = {
    key: string;
    title: string;
    note: string;
    value: string;
    status: string;
    tone: StatusTone;
    href?: string;
};

export type ProductLeader = {
    name: string;
    sku: string | null;
    quantity: number;
    sales: string;
    bar: string | null;
};

export type RecentOrder = {
    id: string;
    reference: string;
    partner?: string;
    source?: 'wholesale' | 'store';
    product?: string;
    quantity?: number;
    stage: string;
    stage_tone: StatusTone;
    total: string;
    placed_at: string;
    href: string;
};
