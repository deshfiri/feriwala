import {
    CalendarDays,
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { DashboardFilterState } from '@/types/admin-dashboard';

/** The quick periods in the groups the panel lists them in; Custom comes last. */
const PRESETS = [
    ['today', 'yesterday'],
    ['last_7_days', 'last_30_days', 'last_90_days', 'last_365_days'],
    ['this_month', 'last_month', 'this_year'],
    ['all_time'],
    ['custom'],
].flatMap((group, index) =>
    group.map((preset, position) => ({
        preset,
        // A line above each group but the first, from `sm` up.
        divided: index > 0 && position === 0,
    })),
);

export type PeriodChoice = { period: string; from?: string; to?: string };

type Draft = { period: string; from: string | null; to: string | null };

/** `YYYY-MM-DD` as a date at midnight UTC: calendar days, free of any clock. */
const day = (value: string) => new Date(`${value}T00:00:00Z`);
const key = (date: Date) => date.toISOString().slice(0, 10);
const monthOf = (value: string) => value.slice(0, 7);
const shiftMonth = (month: string, by: number) => {
    const date = day(`${month}-01`);
    date.setUTCMonth(date.getUTCMonth() + by);

    return key(date).slice(0, 7);
};

/**
 * The dashboards' period, chosen as the owner's reference showed it
 * (2026-12-18): one button saying the period, opening a panel with the quick
 * periods on the left and two months on the right to pick any range, then
 * Cancel or Apply. In Banij's own colours, and opened the way Banij's
 * searchable pickers open their lists.
 *
 * The browser only draws days. What each quick period covers comes from the
 * server (`filters.ranges`), which also says what today is, so no later day can
 * be picked. Choosing two days makes a custom range; either order works.
 *
 * Below `xl` one month shows; on a phone the quick periods sit above it.
 */
export default function PeriodPicker({
    filters,
    onApply,
    hint,
}: {
    filters: DashboardFilterState;
    onApply: (choice: PeriodChoice) => void;
    /** Said when the button is pointed at: what the period is compared with. */
    hint?: string;
}) {
    const { t, locale } = useTranslation();
    const [open, setOpen] = useState(false);
    const [draft, setDraft] = useState<Draft>({
        period: filters.period,
        from: filters.from,
        to: filters.to,
    });
    // The first day of a range being picked, waiting for the second.
    const [first, setFirst] = useState<string | null>(null);
    const [hovered, setHovered] = useState<string | null>(null);
    // The right-hand month; the left is the one before it.
    const [month, setMonth] = useState(monthOf(filters.to ?? filters.today));
    const box = useRef<HTMLDivElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);

    const date = (value: string, withYear = true) =>
        day(value).toLocaleDateString(locale, {
            day: 'numeric',
            month: 'short',
            ...(withYear ? { year: 'numeric' } : {}),
            timeZone: 'UTC',
        });
    const span = (from: string | null, to: string | null) =>
        from === null
            ? t('dashboard.admin.filters.all_time_until', {
                  to: date(to ?? filters.today),
              })
            : from === to || to === null
              ? date(from)
              : `${date(from)} – ${date(to)}`;

    const close = useCallback((restoreFocus = true) => {
        setOpen(false);
        setFirst(null);
        setHovered(null);

        if (restoreFocus) {
            trigger.current?.focus();
        }
    }, []);

    const show = () => {
        setDraft({
            period: filters.period,
            from: filters.from,
            to: filters.to,
        });
        setMonth(monthOf(filters.to ?? filters.today));
        setFirst(null);
        setOpen(true);
    };

    // Away by a press elsewhere or Escape, as a list closes; nothing is applied.
    useEffect(() => {
        if (!open) {
            return;
        }

        const onPointer = (event: PointerEvent) => {
            if (!box.current?.contains(event.target as Node)) {
                close(false);
            }
        };
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                close();
            }
        };

        document.addEventListener('pointerdown', onPointer);
        document.addEventListener('keydown', onKey);

        return () => {
            document.removeEventListener('pointerdown', onPointer);
            document.removeEventListener('keydown', onKey);
        };
    }, [open, close]);

    const choosePreset = (period: string) => {
        setFirst(null);

        if (period === 'custom') {
            setDraft((now) => ({ ...now, period }));

            return;
        }

        const range = filters.ranges[period];
        setDraft({ period, from: range?.from ?? null, to: range?.to ?? null });

        if (range) {
            setMonth(monthOf(range.to));
        }
    };

    const chooseDay = (value: string) => {
        if (first === null) {
            setFirst(value);
            setDraft({ period: 'custom', from: value, to: null });

            return;
        }

        const [from, to] = value < first ? [value, first] : [first, value];
        setFirst(null);
        setDraft({ period: 'custom', from, to });
    };

    const apply = () => {
        close();

        if (draft.period !== 'custom') {
            onApply({ period: draft.period });

            return;
        }

        if (draft.from) {
            onApply({
                period: 'custom',
                from: draft.from,
                to: draft.to ?? draft.from,
            });
        }
    };

    // While the second day is being chosen, the range follows the pointer.
    const [low, high] =
        first !== null && hovered !== null
            ? hovered < first
                ? [hovered, first]
                : [first, hovered]
            : [draft.from, draft.to ?? draft.from];

    const label =
        filters.period === 'custom' && filters.from
            ? `${date(filters.from, false)} – ${date(filters.to ?? filters.from)}`
            : t(`dashboard.admin.filters.presets.${filters.period}`);

    return (
        <div ref={box} className="relative min-w-0 sm:static">
            <Button
                ref={trigger}
                type="button"
                variant="outline"
                onClick={() => (open ? close() : show())}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-label={`${t('dashboard.admin.filters.period')}: ${label}`}
                data-test="period-trigger"
                title={hint}
                className="w-full justify-start sm:w-auto"
            >
                <CalendarDays
                    className="text-muted-foreground size-4"
                    aria-hidden
                />
                <span className="truncate">{label}</span>
                <ChevronDown
                    className={cn(
                        'text-muted-foreground ms-auto size-4 transition-transform duration-200 sm:ms-0',
                        open && 'rotate-180',
                    )}
                    aria-hidden
                />
            </Button>

            {open && (
                <div
                    role="dialog"
                    aria-label={t('dashboard.admin.filters.choose_period')}
                    data-test="period-panel"
                    className="bg-popover text-popover-foreground animate-in fade-in-0 zoom-in-95 ease-settle absolute inset-x-0 top-full z-50 mt-2 overflow-hidden rounded-xl border shadow-md duration-150 motion-reduce:animate-none sm:inset-x-auto sm:end-0 sm:origin-top-right"
                >
                    <div className="flex flex-col sm:flex-row">
                        <ul
                            className="grid grid-cols-2 gap-0.5 border-b p-2 sm:flex sm:w-44 sm:shrink-0 sm:flex-col sm:border-e sm:border-b-0"
                            aria-label={t('dashboard.admin.filters.period')}
                        >
                            {PRESETS.map(({ preset, divided }) => {
                                const chosen = draft.period === preset;

                                return (
                                    <li
                                        key={preset}
                                        className={cn(
                                            divided &&
                                                'sm:mt-1 sm:border-t sm:pt-1',
                                        )}
                                    >
                                        <button
                                            type="button"
                                            data-period={preset}
                                            aria-pressed={chosen}
                                            onClick={() => choosePreset(preset)}
                                            className={cn(
                                                'hover:bg-accent focus-visible:ring-ring/50 flex h-9 w-full items-center justify-between gap-2 rounded-md px-3 text-start text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                                chosen &&
                                                    'bg-accent font-medium',
                                            )}
                                        >
                                            {t(
                                                `dashboard.admin.filters.presets.${preset}`,
                                            )}
                                            {chosen && (
                                                <Check
                                                    className="text-brand size-4 shrink-0"
                                                    aria-hidden
                                                />
                                            )}
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>

                        <div className="min-w-0 p-4">
                            <p
                                className="text-sm font-medium"
                                aria-live="polite"
                                data-test="period-range"
                            >
                                {first !== null
                                    ? `${date(first)} – …`
                                    : span(draft.from, draft.to)}
                            </p>
                            <p className="text-muted-foreground min-h-5 text-xs">
                                {first !== null &&
                                    t('dashboard.admin.filters.pick_last_day')}
                            </p>

                            <div className="relative mt-2 flex gap-6">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="absolute start-0 -top-1 size-8"
                                    onClick={() =>
                                        setMonth((now) => shiftMonth(now, -1))
                                    }
                                    aria-label={t(
                                        'dashboard.admin.filters.previous_month',
                                    )}
                                >
                                    <ChevronLeft
                                        className="size-4"
                                        aria-hidden
                                    />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="absolute end-0 -top-1 size-8"
                                    onClick={() =>
                                        setMonth((now) => shiftMonth(now, 1))
                                    }
                                    disabled={month >= monthOf(filters.today)}
                                    aria-label={t(
                                        'dashboard.admin.filters.next_month',
                                    )}
                                >
                                    <ChevronRight
                                        className="size-4"
                                        aria-hidden
                                    />
                                </Button>

                                {[shiftMonth(month, -1), month].map(
                                    (shown, index) => (
                                        <Month
                                            key={shown}
                                            month={shown}
                                            locale={locale}
                                            today={filters.today}
                                            low={low}
                                            high={high}
                                            onPick={chooseDay}
                                            onHover={setHovered}
                                            className={
                                                index === 0
                                                    ? 'max-xl:hidden'
                                                    : undefined
                                            }
                                        />
                                    ),
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="flex items-center justify-end gap-2 border-t p-3">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => close()}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button
                            type="button"
                            onClick={apply}
                            disabled={
                                draft.period === 'custom' &&
                                (draft.from === null || first !== null)
                            }
                        >
                            {t('dashboard.admin.filters.apply')}
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}

/** One month, Monday first, its days pressable up to today. */
function Month({
    month,
    locale,
    today,
    low,
    high,
    onPick,
    onHover,
    className,
}: {
    month: string;
    locale: string;
    today: string;
    low: string | null;
    high: string | null;
    onPick: (value: string) => void;
    onHover: (value: string | null) => void;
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
            <p className="mb-3 text-center text-sm font-semibold">
                {start.toLocaleDateString(locale, {
                    month: 'long',
                    year: 'numeric',
                    timeZone: 'UTC',
                })}
            </p>
            <div
                className="grid grid-cols-7 gap-y-1"
                onPointerLeave={() => onHover(null)}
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
                    const later = value > today;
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
                                disabled={later}
                                aria-pressed={edge || inside}
                                aria-label={day(value).toLocaleDateString(
                                    locale,
                                    {
                                        dateStyle: 'full',
                                        timeZone: 'UTC',
                                    },
                                )}
                                onClick={() => onPick(value)}
                                onPointerEnter={() => onHover(value)}
                                onFocus={() => onHover(value)}
                                className={cn(
                                    'focus-visible:ring-ring/50 flex h-9 w-full items-center justify-center rounded-md text-sm tabular-nums transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                    edge
                                        ? 'bg-brand text-brand-foreground font-semibold'
                                        : !later && 'hover:bg-accent',
                                    !edge &&
                                        value === today &&
                                        'text-brand font-semibold',
                                    later &&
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
