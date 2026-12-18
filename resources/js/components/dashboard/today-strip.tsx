import { Link } from '@inertiajs/react';
import { Change, Figure } from '@/components/dashboard/figure';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { MetricValue } from '@/types/business-dashboard';

export type TodayCell = {
    key: string;
    label: string;
    metric: MetricValue;
    /** What it is held against, or what it is made of. */
    hint?: string;
    href?: string;
};

/**
 * The few figures somebody opens the page for, in one band: today, this month,
 * and the money on its way. They stay what they say whatever period the rest of
 * the page is showing.
 *
 * One surface with hairlines between the figures rather than a card for each,
 * so four numbers read as one answer. Two to a row on a phone.
 */
export default function TodayStrip({ cells }: { cells: TodayCell[] }) {
    const { t } = useTranslation();

    if (cells.length === 0) {
        return null;
    }

    return (
        <dl
            className="bg-border grid grid-cols-2 gap-px overflow-hidden rounded-xl border shadow-sm lg:auto-cols-fr lg:grid-flow-col lg:grid-cols-none"
            data-test="dashboard-today"
        >
            {cells.map((cell) => (
                <div
                    key={cell.key}
                    className={cn(
                        'bg-card relative flex min-w-0 flex-col gap-1.5 p-4 max-lg:last:odd:col-span-2 sm:px-5',
                        cell.href && 'hover:bg-surface-hover transition-colors',
                    )}
                >
                    <dt className="text-muted-foreground text-xs font-medium sm:text-sm">
                        {cell.href ? (
                            <Link
                                href={cell.href}
                                className="after:absolute after:inset-0"
                            >
                                {cell.label}
                            </Link>
                        ) : (
                            cell.label
                        )}
                    </dt>
                    <dd className="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                        <Figure
                            value={
                                cell.metric.available
                                    ? cell.metric.formatted
                                    : t('dashboard.admin.unavailable')
                            }
                            className="text-lg leading-7 font-semibold tracking-tight sm:text-xl"
                        />
                        <Change change={cell.metric.change} />
                    </dd>
                    {cell.hint && (
                        <dd className="text-muted-foreground text-xs text-pretty">
                            {cell.hint}
                        </dd>
                    )}
                </div>
            ))}
        </dl>
    );
}
