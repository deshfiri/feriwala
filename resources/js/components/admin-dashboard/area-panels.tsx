import { Link } from '@inertiajs/react';
import { ArrowRight } from '@/components/icons';
import Panel from '@/components/dashboard/panel';
import Notice from '@/components/notice';
import { useTranslation } from '@/hooks/use-translation';
import type { DashboardPanels } from '@/types/admin-dashboard';

export type Row = { field: string; period?: boolean };

/**
 * Which figures each area shows, in order. `period: true` marks activity in
 * the chosen period; everything else is the current state, never date
 * filtered. The server decides which areas this viewer may see.
 */
export const LAYOUT: Record<string, Row[]> = {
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
        { field: 'owed_by_partners' },
        { field: 'withdrawals_open' },
        { field: 'profit_released', period: true },
        { field: 'deposits', period: true },
        { field: 'withdrawals_paid', period: true },
        { field: 'ledger_check' },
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
        { field: 'courier_settlements' },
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
        { field: 'purchase_orders' },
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
        { field: 'sla' },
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

export default function AreaPanels({
    panels,
    layout = LAYOUT,
    labels = 'dashboard.admin.panels',
}: {
    panels: DashboardPanels;
    /** Which figures each area shows; Banij's own by default. */
    layout?: Record<string, Row[]>;
    /** Where each area's words live, so a partner reads "your" not "partners'". */
    labels?: string;
}) {
    const { t, locale } = useTranslation();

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

    const keys = Object.keys(layout).filter((key) => key in panels);

    return (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
            {keys.map((key) => {
                const panel = panels[key];

                return (
                    <Panel
                        key={key}
                        title={t(`${labels}.${key}.title`)}
                        action={
                            panel.href ? (
                                <Link
                                    href={panel.href}
                                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 text-xs max-sm:-m-2.5 max-sm:p-2.5"
                                >
                                    {t('dashboard.admin.open')}
                                    <ArrowRight
                                        className="size-3"
                                        aria-hidden
                                    />
                                </Link>
                            ) : undefined
                        }
                    >
                        {panel.error ? (
                            <Notice tone="danger" inset>
                                {t('dashboard.admin.widget_error')}
                            </Notice>
                        ) : (
                            <>
                                {(
                                    [
                                        [
                                            'now',
                                            layout[key].filter(
                                                (row) => !row.period,
                                            ),
                                        ],
                                        [
                                            'period',
                                            layout[key].filter(
                                                (row) => row.period,
                                            ),
                                        ],
                                    ] as const
                                )
                                    .filter(([, rows]) => rows.length > 0)
                                    .map(([group, rows], index, groups) => (
                                        <div
                                            key={group}
                                            className={
                                                index > 0 ? 'mt-4' : undefined
                                            }
                                        >
                                            {groups.length > 1 && (
                                                <h3 className="text-muted-foreground mb-1 text-xs font-medium tracking-wide uppercase">
                                                    {t(
                                                        `dashboard.admin.groups.${group}`,
                                                    )}
                                                </h3>
                                            )}
                                            <dl className="divide-border divide-y text-sm">
                                                {rows.map((row) => {
                                                    const shown = show(
                                                        read(panel, row.field),
                                                    );

                                                    return (
                                                        <div
                                                            key={row.field}
                                                            className="flex items-baseline justify-between gap-3 py-1.5"
                                                        >
                                                            <dt className="text-muted-foreground min-w-0">
                                                                {t(
                                                                    `${labels}.${key}.${row.field.replace('snapshot.', '')}`,
                                                                )}
                                                                {shown.note && (
                                                                    <span className="block text-xs">
                                                                        {
                                                                            shown.note
                                                                        }
                                                                    </span>
                                                                )}
                                                            </dt>
                                                            <dd className="tabular shrink-0 text-right font-medium">
                                                                {shown.text}
                                                            </dd>
                                                        </div>
                                                    );
                                                })}
                                            </dl>
                                        </div>
                                    ))}
                                <PanelExtras panelKey={key} panel={panel} />
                            </>
                        )}
                    </Panel>
                );
            })}
        </div>
    );
}

function PanelExtras({
    panelKey,
    panel,
}: {
    panelKey: string;
    panel: Record<string, unknown>;
}) {
    const { t, locale } = useTranslation();

    if (
        panelKey === 'payments' &&
        Array.isArray(panel.by_gateway) &&
        panel.by_gateway.length > 0
    ) {
        return (
            <ul className="mt-3 grid gap-1 border-t pt-3 text-xs">
                {(
                    panel.by_gateway as {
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
        panelKey === 'couriers' &&
        Array.isArray(panel.zones) &&
        panel.zones.length > 0
    ) {
        return (
            <ul className="mt-3 grid gap-1 border-t pt-3 text-xs">
                {(
                    panel.zones as {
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
        panelKey === 'administration' &&
        Array.isArray(panel.recent) &&
        panel.recent.length > 0
    ) {
        return (
            <ul className="mt-3 grid gap-2 border-t pt-3 text-xs sm:gap-1">
                {(
                    panel.recent as {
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

    if (panelKey === 'health') {
        const problems = (panel.problems as string[] | undefined) ?? [];

        return problems.length === 0 ? (
            <Notice tone="success" inset className="mt-3">
                {t('dashboard.admin.health.ok')}
            </Notice>
        ) : (
            <Notice tone="danger" inset className="mt-3">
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
