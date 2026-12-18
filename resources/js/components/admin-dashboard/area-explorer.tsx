import { Link } from '@inertiajs/react';
import { ArrowRight, CircleAlert } from 'lucide-react';
import { useState } from 'react';
import { Figure } from '@/components/dashboard/figure';
import LoadError from '@/components/dashboard/load-error';
import Segmented from '@/components/dashboard/segmented';
import Notice from '@/components/notice';
import { useTranslation } from '@/hooks/use-translation';
import type { Loaded } from '@/types/business-dashboard';

/** Each area is a loose record of figures; this page knows how to lay each out. */
export type Areas = Record<
    string,
    Loaded<Record<string, unknown> & { href?: string }>
>;

type Row = { field: string; period?: boolean };

/**
 * Which figures each area shows, in order. `period: true` marks activity in
 * the chosen period; everything else is the current state, never date
 * filtered. The server decides which areas this viewer may see. What Banij does
 * not record yet (courier remittances, purchase orders) is not listed: a line
 * that can only ever say "Not available" is no figure.
 */
const LAYOUT: Record<string, Row[]> = {
    partners: [
        { field: 'snapshot.total' },
        { field: 'snapshot.active' },
        { field: 'snapshot.kyc_pending' },
        { field: 'snapshot.payment_pending' },
        { field: 'snapshot.approval_pending' },
        { field: 'snapshot.suspended' },
        { field: 'snapshot.expired' },
        { field: 'new', period: true },
        { field: 'activated', period: true },
        { field: 'without_sales', period: true },
    ],
    websites: [
        { field: 'total' },
        { field: 'live' },
        { field: 'being_built' },
        { field: 'suspended' },
        { field: 'maintenance' },
        { field: 'connection_problems' },
        { field: 'failed_updates' },
        { field: 'domains_expiring' },
    ],
    customers: [
        { field: 'registered' },
        { field: 'guests' },
        { field: 'verified_mobiles' },
        { field: 'new_registered', period: true },
        { field: 'flagged' },
    ],
    payments: [
        { field: 'collected', period: true },
        { field: 'succeeded', period: true },
        { field: 'pending', period: true },
        { field: 'failed', period: true },
        { field: 'refunded', period: true },
        { field: 'gateway_fees', period: true },
        { field: 'refunds_processed', period: true },
        { field: 'needs_reconciliation' },
    ],
    wallets: [
        { field: 'balance' },
        { field: 'platform_credit' },
        { field: 'reserved' },
        { field: 'profit_holding' },
        { field: 'outstanding_sms' },
        { field: 'outstanding_receivables' },
        { field: 'withdrawals_open' },
        { field: 'profit_released', period: true },
        { field: 'deposits', period: true },
        { field: 'withdrawals_paid', period: true },
    ],
    couriers: [
        { field: 'booked', period: true },
        { field: 'in_transit', period: true },
        { field: 'delivered', period: true },
        { field: 'failed', period: true },
        { field: 'returned', period: true },
        { field: 'success', period: true },
        { field: 'delivery_charges', period: true },
        { field: 'cod_expected', period: true },
    ],
    inventory: [
        { field: 'products' },
        { field: 'active_products' },
        { field: 'variants' },
        { field: 'categories' },
        { field: 'available' },
        { field: 'reserved' },
        { field: 'low_stock' },
        { field: 'out_of_stock' },
        { field: 'damaged' },
        { field: 'returned' },
        { field: 'cost_value' },
        { field: 'retail_value' },
    ],
    suppliers: [
        { field: 'total' },
        { field: 'approved' },
        { field: 'in_review' },
        { field: 'suspended' },
        { field: 'payables_open' },
        { field: 'payables_settled', period: true },
    ],
    packages: [
        { field: 'active' },
        { field: 'renewal_due' },
        { field: 'expiring_soon' },
        { field: 'pending_payment' },
        { field: 'sold', period: true },
        { field: 'revenue', period: true },
    ],
    referrals: [
        { field: 'referrals', period: true },
        { field: 'pending' },
        { field: 'paid', period: true },
    ],
    sms: [
        { field: 'sent', period: true },
        { field: 'failed', period: true },
        { field: 'otp', period: true },
        { field: 'order_updates', period: true },
        { field: 'provider_cost', period: true },
        { field: 'charges_collected', period: true },
        { field: 'charges_pending' },
    ],
    support: [
        { field: 'open' },
        { field: 'in_progress' },
        { field: 'awaiting_reply' },
        { field: 'unassigned' },
        { field: 'resolved' },
        { field: 'closed' },
        { field: 'first_response', period: true },
        { field: 'satisfaction', period: true },
    ],
    administration: [
        { field: 'staff' },
        { field: 'sensitive_actions', period: true },
    ],
    health: [
        { field: 'waiting' },
        { field: 'failed_last_hour' },
        { field: 'failed_last_day' },
    ],
};

function read(source: Record<string, unknown>, path: string): unknown {
    return path
        .split('.')
        .reduce<unknown>(
            (value, key) =>
                value && typeof value === 'object'
                    ? (value as Record<string, unknown>)[key]
                    : undefined,
            source,
        );
}

/**
 * Every area of the platform, one at a time: a choice of each the viewer may open,
 * and its figures beneath, those that stand now apart from those of the period.
 *
 * They were fourteen cards down the page, a hundred numbers at once. One card
 * holds the same figures, and the area somebody came for is one press away.
 */
export default function AreaExplorer({ areas }: { areas: Areas }) {
    const { t, locale } = useTranslation();
    const keys = Object.keys(LAYOUT).filter((key) => key in areas);
    const [chosen, setChosen] = useState<string | null>(null);
    const key = chosen !== null && keys.includes(chosen) ? chosen : keys.at(0);

    if (key === undefined) {
        return null;
    }

    const show = (value: unknown): { text: string; note?: string } => {
        if (typeof value === 'number') {
            return { text: value.toLocaleString(locale) };
        }

        if (typeof value === 'string') {
            return { text: value };
        }

        if (value && typeof value === 'object' && 'formatted' in value) {
            const metric = value as {
                formatted: string;
                available?: boolean;
                reason?: string;
                count?: number;
                numerator?: number;
                denominator?: number;
                kind?: string;
            };

            if (metric.available === false) {
                return {
                    text: t('dashboard.admin.unavailable'),
                    note: metric.reason,
                };
            }

            if (metric.kind === 'rate') {
                return {
                    text: metric.formatted,
                    note: t('dashboard.admin.rate_of', {
                        numerator: metric.numerator ?? 0,
                        denominator: metric.denominator ?? 0,
                    }),
                };
            }

            return {
                text:
                    metric.count !== undefined
                        ? `${metric.count.toLocaleString(locale)} · ${metric.formatted}`
                        : metric.formatted,
            };
        }

        return { text: '—' };
    };

    const area = areas[key];
    const words = `dashboard.admin.panels.${key}`;
    const groups = (
        [
            ['now', LAYOUT[key].filter((row) => !row.period)],
            ['period', LAYOUT[key].filter((row) => row.period)],
        ] as const
    ).filter(([, rows]) => rows.length > 0);

    return (
        <section
            className="bg-card min-w-0 overflow-hidden rounded-xl border shadow-sm"
            data-test="dashboard-areas"
        >
            <header className="flex items-center justify-between gap-4 px-4 pt-4 sm:px-5 sm:pt-5">
                <h2 className="text-base leading-6 font-semibold tracking-tight">
                    {t('dashboard.admin.areas')}
                </h2>
                {area.href && (
                    <Link
                        href={area.href}
                        className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 text-xs font-medium transition-colors max-sm:-m-2.5 max-sm:p-2.5"
                    >
                        {t('dashboard.admin.open_area', {
                            area: t(`${words}.title`),
                        })}
                        <ArrowRight aria-hidden="true" className="size-3.5" />
                    </Link>
                )}
            </header>

            <div className="px-4 pt-3 sm:px-5">
                <Segmented
                    wraps
                    label={t('dashboard.admin.areas')}
                    value={key}
                    onChange={setChosen}
                    items={keys.map((one) => ({
                        key: one,
                        label: (
                            <>
                                {t(`dashboard.admin.panels.${one}.title`)}
                                {areas[one].error && (
                                    <CircleAlert
                                        className="text-danger size-3.5"
                                        aria-hidden
                                    />
                                )}
                            </>
                        ),
                    }))}
                />
            </div>

            <div
                role="region"
                aria-live="polite"
                aria-label={t(`${words}.title`)}
                className="space-y-5 p-4 sm:p-5"
            >
                {area.error ? (
                    <LoadError only={['panels']} />
                ) : (
                    <>
                        {groups.map(([group, rows]) => (
                            <div key={group} className="space-y-3">
                                <h3 className="text-muted-foreground text-2xs font-semibold tracking-wider uppercase">
                                    {t(`dashboard.admin.groups.${group}`)}
                                </h3>
                                <dl className="grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
                                    {rows.map((row) => {
                                        const shown = show(
                                            read(area, row.field),
                                        );

                                        return (
                                            <div
                                                key={row.field}
                                                className="min-w-0 space-y-0.5"
                                                title={shown.note}
                                            >
                                                <dt className="text-muted-foreground text-xs leading-5 text-pretty">
                                                    {t(
                                                        `${words}.${row.field.replace('snapshot.', '')}`,
                                                    )}
                                                </dt>
                                                <dd className="text-sm font-semibold">
                                                    <Figure
                                                        value={shown.text}
                                                        className="max-sm:whitespace-normal"
                                                    />
                                                </dd>
                                            </div>
                                        );
                                    })}
                                </dl>
                            </div>
                        ))}
                        <AreaExtras areaKey={key} area={area} />
                    </>
                )}
            </div>
        </section>
    );
}

/** What an area has beyond single figures: its gateways, zones, trail or health. */
function AreaExtras({
    areaKey,
    area,
}: {
    areaKey: string;
    area: Record<string, unknown>;
}) {
    const { t, locale } = useTranslation();

    if (
        areaKey === 'payments' &&
        Array.isArray(area.by_gateway) &&
        area.by_gateway.length > 0
    ) {
        return (
            <ul className="grid gap-x-10 gap-y-2 border-t pt-4 text-xs sm:grid-cols-2 xl:grid-cols-3">
                {(
                    area.by_gateway as {
                        gateway: string;
                        count: number;
                        formatted: string;
                    }[]
                ).map((row) => (
                    <li
                        key={row.gateway}
                        className="flex justify-between gap-3"
                    >
                        <span className="text-muted-foreground">
                            {row.gateway === 'none'
                                ? t(
                                      'dashboard.admin.panels.payments.no_gateway',
                                  )
                                : row.gateway.toUpperCase()}
                        </span>
                        <span className="tabular-nums">
                            {row.count.toLocaleString(locale)} · {row.formatted}
                        </span>
                    </li>
                ))}
            </ul>
        );
    }

    if (
        areaKey === 'couriers' &&
        Array.isArray(area.zones) &&
        area.zones.length > 0
    ) {
        return (
            <ul className="grid gap-x-10 gap-y-2 border-t pt-4 text-xs sm:grid-cols-2 xl:grid-cols-3">
                {(
                    area.zones as {
                        zone: string;
                        count: number;
                        delivered: number;
                    }[]
                ).map((row) => (
                    <li key={row.zone} className="flex justify-between gap-3">
                        <span className="text-muted-foreground">
                            {t(`dashboard.admin.zones.${row.zone}`)}
                        </span>
                        <span className="tabular-nums">
                            {t('dashboard.admin.zone_figures', {
                                count: row.count.toLocaleString(locale),
                                delivered: row.delivered.toLocaleString(locale),
                            })}
                        </span>
                    </li>
                ))}
            </ul>
        );
    }

    if (
        areaKey === 'administration' &&
        Array.isArray(area.recent) &&
        area.recent.length > 0
    ) {
        return (
            <ul className="grid gap-x-10 gap-y-2 border-t pt-4 text-xs lg:grid-cols-2">
                {(
                    area.recent as {
                        action: string;
                        actor: string | null;
                        at: string;
                    }[]
                ).map((row, index) => (
                    <li
                        key={index}
                        className="flex flex-col gap-0.5 sm:flex-row sm:justify-between sm:gap-3"
                    >
                        <span className="truncate font-mono">{row.action}</span>
                        <span className="text-muted-foreground shrink-0">
                            {row.actor ?? t('dashboard.admin.system')} ·{' '}
                            {new Date(row.at).toLocaleString(locale, {
                                dateStyle: 'short',
                                timeStyle: 'short',
                            })}
                        </span>
                    </li>
                ))}
            </ul>
        );
    }

    if (areaKey === 'health') {
        const problems = (area.problems as string[] | undefined) ?? [];

        return problems.length === 0 ? (
            <Notice tone="success" inset>
                {t('dashboard.admin.health.ok')}
            </Notice>
        ) : (
            <Notice tone="danger" inset>
                <ul className="list-disc ps-4">
                    {problems.map((problem) => (
                        <li key={problem}>{problem}</li>
                    ))}
                </ul>
            </Notice>
        );
    }

    return null;
}
