import { Link } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import AreaTrend from '@/components/charts/area-trend';
import RadialBreakdown from '@/components/charts/radial-breakdown';
import Panel from '@/components/dashboard/panel';
import { TitleWithInfo } from '@/components/info-tip';
import Notice from '@/components/notice';
import type { Shape } from '@/components/skeleton/section-skeleton';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTranslation } from '@/hooks/use-translation';
import type {
    DashboardCharts,
    DashboardFilterState,
} from '@/types/admin-dashboard';
import { cn } from '@/lib/utils';

/*
 * The building blocks both business dashboards are made of — Banij's and a
 * partner's own — so the two read as one product: the same sections, the same
 * sales trend and stage breakdown, and the same lists.
 */

/**
 * A titled group of the page. Its heading sits one step above a panel's, so
 * the page reads as a few sections, each holding its panels.
 *
 * Its one column is exactly as wide as the page, so nothing inside — a row of
 * period chips, a long name in a list — can stretch it past a phone's screen.
 */
/**
 * A dashboard section: its title, and on the same line at the right whatever
 * controls it has (its filters), as a page header carries its actions. On a
 * phone the controls go under the title.
 */
export function DashboardSection({
    title,
    description,
    info,
    actions,
    children,
}: {
    title: string;
    description?: string;
    /** How to read this part, shown on hover, focus or tap. */
    info?: string;
    actions?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="grid min-w-0 grid-cols-1 gap-4">
            <header
                className={cn(
                    actions &&
                        'flex min-w-0 flex-col gap-3 lg:flex-row lg:items-center lg:justify-between',
                )}
            >
                <div className="min-w-0 space-y-1">
                    <TitleWithInfo info={info} className="leading-7">
                        <h2
                            className={cn(
                                'text-lg leading-7 font-semibold tracking-tight',
                                info && 'inline',
                            )}
                        >
                            {title}
                        </h2>
                    </TitleWithInfo>
                    {description && (
                        <p className="text-muted-foreground text-sm text-pretty">
                            {description}
                        </p>
                    )}
                </div>
                {actions}
            </header>
            {children}
        </section>
    );
}

/**
 * The headline figures are a line taller in a period that is compared with the
 * one before it, so each way of showing them is a section of its own to their
 * skeleton, with a shape of its own.
 */
export const withComparison = (
    section: string,
    { plain, compared }: Record<'plain' | 'compared', unknown>,
    { previous_from }: DashboardFilterState,
) =>
    previous_from
        ? { name: `${section}-compared`, shape: compared as Shape }
        : { name: section, shape: plain as Shape };

export function SalesCharts({
    charts,
    buying = false,
}: {
    charts?: DashboardCharts;
    /** What a wholesale-only package bought, rather than what was sold (D136). */
    buying?: boolean;
}) {
    const { t } = useTranslation();
    const [measure, setMeasure] = useState<'gmv' | 'orders'>('gmv');

    if (!charts) {
        return null;
    }

    if (charts.error) {
        return (
            <Notice tone="danger">{t('dashboard.admin.widget_error')}</Notice>
        );
    }

    if (!charts.trend && !charts.stages) {
        return null;
    }

    const stages = charts.stages;

    return (
        <div className="grid grid-cols-1 gap-4 md:gap-6 lg:grid-cols-3">
            {charts.trend && (
                <Panel
                    className="lg:col-span-2"
                    title={t(
                        buying
                            ? 'dashboard.partner.wholesale.trend_title'
                            : 'dashboard.admin.sales_trend.title',
                    )}
                    description={t(
                        buying
                            ? `dashboard.partner.wholesale.by_${charts.trend.granularity}`
                            : `dashboard.admin.sales_trend.by_${charts.trend.granularity}`,
                    )}
                    action={
                        <ToggleGroup
                            type="single"
                            variant="outline"
                            size="sm"
                            value={measure}
                            onValueChange={(value) =>
                                value && setMeasure(value as 'gmv' | 'orders')
                            }
                            aria-label={t(
                                'dashboard.admin.sales_trend.measure',
                            )}
                        >
                            <ToggleGroupItem value="gmv" className="h-9 sm:h-8">
                                {t(
                                    buying
                                        ? 'dashboard.partner.wholesale.amount'
                                        : 'dashboard.admin.sales_trend.gmv',
                                )}
                            </ToggleGroupItem>
                            <ToggleGroupItem
                                value="orders"
                                className="h-9 sm:h-8"
                            >
                                {t('dashboard.admin.sales_trend.orders')}
                            </ToggleGroupItem>
                        </ToggleGroup>
                    }
                >
                    {measure === 'gmv' ? (
                        <AreaTrend
                            series={charts.trend.series}
                            ticks={charts.trend.ticks}
                            height={260}
                            emptyMessage={t(
                                'dashboard.admin.sales_trend.empty',
                            )}
                        />
                    ) : (
                        <AreaTrend
                            series={charts.trend.orders}
                            height={260}
                            emptyMessage={t(
                                'dashboard.admin.sales_trend.empty',
                            )}
                        />
                    )}
                </Panel>
            )}

            {stages && (
                <Panel
                    className={charts.trend ? undefined : 'lg:col-span-3'}
                    title={t('dashboard.admin.stages.title')}
                    description={t('dashboard.admin.stages.description', {
                        count: stages.total,
                    })}
                >
                    <RadialBreakdown
                        slices={stages.slices}
                        size={150}
                        emptyMessage={t('dashboard.admin.stages.empty')}
                    />
                    <dl className="divide-border mt-4 divide-y border-t text-sm">
                        {(
                            [
                                'delivery_success',
                                'cancellation',
                                'return',
                            ] as const
                        ).map((key) => (
                            <div
                                key={key}
                                className="flex items-start justify-between gap-3 py-2.5"
                            >
                                <dt className="min-w-0">
                                    <span className="font-medium">
                                        {t(`dashboard.admin.stages.${key}`)}
                                    </span>
                                    <span className="text-muted-foreground block text-xs">
                                        {t(
                                            `dashboard.admin.stages.${key}_basis`,
                                            {
                                                numerator:
                                                    stages[key].numerator ?? 0,
                                                denominator:
                                                    stages[key].denominator ??
                                                    0,
                                            },
                                        )}
                                    </span>
                                </dt>
                                <dd className="tabular text-base font-semibold">
                                    {stages[key].formatted}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </Panel>
            )}
        </div>
    );
}

export function SimpleList({
    rows,
    empty,
    ranked = false,
}: {
    rows: {
        key: string;
        primary: string;
        secondary?: string;
        value: string;
        extra?: string;
        href?: string;
        mono?: boolean;
    }[];
    empty: string;
    ranked?: boolean;
}) {
    if (rows.length === 0) {
        return <p className="text-muted-foreground text-sm">{empty}</p>;
    }

    const primaryClass = (row: { mono?: boolean }) =>
        row.mono ? 'font-mono text-sm font-medium' : 'font-medium';

    // One line each on a computer; on a phone, where half the row is the
    // figure, a long title wraps rather than losing its end.
    const lineClass =
        'block truncate max-sm:whitespace-normal max-sm:break-words';

    return (
        <ol className="divide-border divide-y text-sm">
            {rows.map((row, index) => (
                <li
                    key={row.key}
                    className="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0"
                >
                    <div className="flex min-w-0 flex-1 items-center gap-3">
                        {ranked && (
                            <span
                                aria-hidden="true"
                                className="bg-muted text-muted-foreground flex size-6 shrink-0 items-center justify-center rounded-md text-xs font-medium tabular-nums"
                            >
                                {index + 1}
                            </span>
                        )}
                        <div className="min-w-0 flex-1">
                            {row.href ? (
                                <Link
                                    href={row.href}
                                    className={`${primaryClass(row)} ${lineClass} underline-offset-4 hover:underline`}
                                >
                                    {row.primary}
                                </Link>
                            ) : (
                                <span
                                    className={`${primaryClass(row)} ${lineClass}`}
                                >
                                    {row.primary}
                                </span>
                            )}
                            {row.secondary && (
                                <div
                                    className={`text-muted-foreground text-xs ${lineClass}`}
                                >
                                    {row.secondary}
                                </div>
                            )}
                        </div>
                    </div>
                    <div className="shrink-0 text-right">
                        <div className="tabular font-semibold">{row.value}</div>
                        {row.extra && (
                            <div className="text-muted-foreground text-xs">
                                {row.extra}
                            </div>
                        )}
                    </div>
                </li>
            ))}
        </ol>
    );
}
