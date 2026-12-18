import { useId, useRef, useState, type KeyboardEvent } from 'react';
import AreaTrend from '@/components/charts/area-trend';
import { Change, Figure } from '@/components/dashboard/figure';
import { useKeepInView } from '@/components/section-tabs';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { PerformanceData } from '@/types/business-dashboard';

/**
 * The business over the chosen period: its headline figures in a row, and the
 * chosen one drawn over time beneath them, with the period before behind it.
 *
 * The figures are the chart's own tabs, so a page of five charts is one chart
 * and five numbers. Arrow keys move between them (WAI-ARIA tabs). On a phone the
 * row scrolls sideways to the card's edges, with the chosen figure in view.
 */
export default function PerformanceCard({
    performance,
}: {
    performance: PerformanceData;
}) {
    const { t } = useTranslation();
    const id = useId();
    const row = useRef<HTMLDivElement>(null);
    const [chosen, setChosen] = useState<string | null>(null);
    const { measures } = performance;
    const measure =
        measures.find((one) => one.key === chosen) ?? measures.at(0);

    useKeepInView(row, `[data-measure="${measure?.key ?? ''}"]`);

    if (measure === undefined) {
        return null;
    }

    const onKeyDown = (event: KeyboardEvent) => {
        const at = measures.indexOf(measure);
        const to = {
            ArrowRight: (at + 1) % measures.length,
            ArrowLeft: (at - 1 + measures.length) % measures.length,
            Home: 0,
            End: measures.length - 1,
        }[event.key];

        if (to === undefined) {
            return;
        }

        event.preventDefault();
        setChosen(measures[to].key);
        row.current
            ?.querySelector<HTMLElement>(`[data-measure="${measures[to].key}"]`)
            ?.focus({ preventScroll: true });
    };

    const before = measure.series.find((one) => one.comparison);

    return (
        <section
            className="bg-card min-w-0 overflow-hidden rounded-xl border shadow-sm"
            aria-label={t('dashboard.kit.performance.title')}
            data-test="dashboard-performance"
        >
            <div
                ref={row}
                role="tablist"
                aria-label={t('dashboard.kit.performance.choose')}
                onKeyDown={onKeyDown}
                className="bg-border grid snap-x scrollbar-none auto-cols-[minmax(10rem,1fr)] grid-flow-col gap-px overflow-x-auto border-b"
            >
                {measures.map((one) => {
                    const selected = one === measure;

                    return (
                        <button
                            key={one.key}
                            type="button"
                            role="tab"
                            id={`${id}-${one.key}`}
                            data-measure={one.key}
                            aria-selected={selected}
                            aria-controls={`${id}-chart`}
                            tabIndex={selected ? 0 : -1}
                            onClick={() => setChosen(one.key)}
                            className={cn(
                                'bg-card relative flex min-w-0 snap-start flex-col gap-1.5 p-4 text-start transition-colors sm:px-5',
                                'focus-visible:ring-ring/50 focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset',
                                // The chosen one wears the accent along its foot, where
                                // it meets its chart.
                                'after:absolute after:inset-x-0 after:bottom-0 after:h-0.5',
                                selected
                                    ? 'after:bg-brand'
                                    : 'hover:bg-surface-hover',
                            )}
                        >
                            <span
                                className={cn(
                                    'truncate text-xs font-medium sm:text-sm',
                                    selected
                                        ? 'text-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {one.label}
                            </span>
                            <Figure
                                value={
                                    one.metric.available
                                        ? one.metric.formatted
                                        : t('dashboard.admin.unavailable')
                                }
                                className="text-lg leading-7 font-semibold tracking-tight sm:text-xl lg:max-xl:text-lg"
                            />
                            {one.metric.previous ? (
                                <span className="text-muted-foreground flex flex-wrap items-center gap-x-1.5 text-xs">
                                    <Change change={one.metric.change} />
                                    {t('dashboard.kit.was', {
                                        value: one.metric.previous,
                                    })}
                                </span>
                            ) : null}
                        </button>
                    );
                })}
            </div>

            <div
                id={`${id}-chart`}
                role="tabpanel"
                aria-labelledby={`${id}-${measure.key}`}
                className="space-y-4 p-4 sm:p-5"
            >
                <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 text-xs">
                    <p className="text-muted-foreground">
                        {measure.hint}
                        {' · '}
                        {t(
                            `dashboard.kit.performance.by_${performance.granularity}`,
                        )}
                    </p>
                    {before && (
                        <ul className="text-muted-foreground flex items-center gap-4">
                            <li className="flex items-center gap-1.5">
                                <span
                                    aria-hidden="true"
                                    className="bg-brand h-0.5 w-4 rounded-full"
                                />
                                {t('dashboard.kit.performance.this_period')}
                            </li>
                            <li className="flex items-center gap-1.5">
                                <span
                                    aria-hidden="true"
                                    className="border-muted-foreground w-4 border-t-2 border-dashed opacity-60"
                                />
                                {before.label}
                            </li>
                        </ul>
                    )}
                </div>

                <AreaTrend
                    // A new measure starts with nothing pointed at.
                    key={measure.key}
                    series={measure.empty ? [] : measure.series}
                    ticks={measure.ticks}
                    height={280}
                    emptyMessage={t('dashboard.kit.performance.empty')}
                />
            </div>
        </section>
    );
}
