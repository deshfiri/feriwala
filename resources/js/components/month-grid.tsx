import type { ReactNode } from 'react';
import { day } from '@/lib/calendar';
import { cn } from '@/lib/utils';

/**
 * One month, Monday first, its days pressable between `min` and `max`. The one
 * calendar in Banij: the dashboards' period and every date box draw this.
 */
export default function MonthGrid({
    month,
    locale,
    today,
    min,
    max,
    title,
    tabStop,
    low,
    high,
    onPick,
    onHover,
    className,
}: {
    month: string;
    locale: string;
    today: string;
    /** The first and last day that may be picked. */
    min?: string;
    max?: string;
    /** In place of the month's name, for a box that lets it be changed. */
    title?: ReactNode;
    /**
     * The one day the Tab key stops at, where the arrow keys move between
     * days. Without it, Tab stops at each.
     */
    tabStop?: string;
    low: string | null;
    high: string | null;
    onPick: (value: string) => void;
    onHover?: (value: string | null) => void;
    className?: string;
}) {
    const start = day(`${month}-01`);
    const lead = (start.getUTCDay() + 6) % 7;
    const count = new Date(
        Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + 1, 0),
    ).getUTCDate();
    const days = Array.from(
        { length: count },
        (_, index) => `${month}-${String(index + 1).padStart(2, '0')}`,
    );
    // 1 January 2024 was a Monday.
    const weekdays = Array.from({ length: 7 }, (_, index) =>
        day(`2024-01-0${index + 1}`).toLocaleDateString(locale, {
            weekday: 'short',
            timeZone: 'UTC',
        }),
    );

    return (
        <div className={cn('w-64 shrink-0', className)}>
            {title ?? (
                <p className="mb-3 text-center text-sm font-semibold">
                    {start.toLocaleDateString(locale, {
                        month: 'long',
                        year: 'numeric',
                        timeZone: 'UTC',
                    })}
                </p>
            )}
            <div
                className="grid grid-cols-7 gap-y-1"
                onPointerLeave={() => onHover?.(null)}
            >
                {weekdays.map((name) => (
                    <span
                        key={name}
                        aria-hidden
                        className="text-muted-foreground pb-1 text-center text-xs"
                    >
                        {name}
                    </span>
                ))}
                {Array.from({ length: lead }, (_, index) => (
                    <span key={`lead-${index}`} />
                ))}
                {days.map((value, index) => {
                    const column = (lead + index) % 7;
                    const closed =
                        (min !== undefined && value < min) ||
                        (max !== undefined && value > max);
                    const edge = value === low || value === high;
                    const inside =
                        low !== null &&
                        high !== null &&
                        value > low &&
                        value < high;
                    const banded =
                        low !== null &&
                        high !== null &&
                        low !== high &&
                        value >= low &&
                        value <= high;

                    return (
                        <div
                            key={value}
                            className={cn(
                                banded && 'bg-brand-subtle',
                                banded &&
                                    (value === low || column === 0) &&
                                    'rounded-s-md',
                                banded &&
                                    (value === high || column === 6) &&
                                    'rounded-e-md',
                            )}
                        >
                            <button
                                type="button"
                                data-day={value}
                                disabled={closed}
                                tabIndex={
                                    tabStop === undefined || tabStop === value
                                        ? undefined
                                        : -1
                                }
                                aria-pressed={edge || inside}
                                aria-label={day(value).toLocaleDateString(
                                    locale,
                                    {
                                        dateStyle: 'full',
                                        timeZone: 'UTC',
                                    },
                                )}
                                onClick={() => onPick(value)}
                                onPointerEnter={() => onHover?.(value)}
                                onFocus={() => onHover?.(value)}
                                className={cn(
                                    'focus-visible:ring-ring/50 flex h-9 w-full items-center justify-center rounded-md text-sm tabular-nums transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                    edge
                                        ? 'bg-brand text-brand-foreground font-semibold'
                                        : !closed && 'hover:bg-accent',
                                    !edge &&
                                        value === today &&
                                        'text-brand font-semibold',
                                    closed &&
                                        'text-muted-foreground/40 cursor-not-allowed',
                                )}
                            >
                                {Number(value.slice(8))}
                            </button>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
