import * as DialogPrimitive from '@radix-ui/react-dialog';
import {
    useCallback,
    useEffect,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import {
    CalendarDays,
    Check,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
} from '@/components/icons';
import MonthGrid from '@/components/month-grid';
import { Button } from '@/components/ui/button';
import { usePhoneScreen } from '@/hooks/use-phone-screen';
import { useTranslation } from '@/hooks/use-translation';
import { day, monthOf, shiftMonth } from '@/lib/calendar';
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
 * Below `xl` one month shows; on a phone the quick periods sit above it, in a
 * {@see Panel} at the bottom of the screen.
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
    const phone = usePhoneScreen();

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
    // On a phone the panel sees to that itself.
    useEffect(() => {
        if (!open || phone) {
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
    }, [open, phone, close]);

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
        <div ref={box} className="min-w-0">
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
                        'text-muted-foreground ms-auto size-4 transition-transform duration-[240ms] sm:ms-0',
                        open && 'rotate-180',
                    )}
                    aria-hidden
                />
            </Button>

            {open && (
                <Panel
                    title={t('dashboard.admin.filters.choose_period')}
                    phone={phone}
                    onClose={close}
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
                                        <MonthGrid
                                            key={shown}
                                            month={shown}
                                            locale={locale}
                                            today={filters.today}
                                            max={filters.today}
                                            low={low}
                                            high={high}
                                            onPick={chooseDay}
                                            onHover={setHovered}
                                            className={
                                                index === 0
                                                    ? 'max-xl:hidden'
                                                    : 'max-sm:w-full'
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
                </Panel>
            )}
        </div>
    );
}

/** Opened low on the screen, the panel brings its last button into view. */
function scrollToEnd(panel: HTMLDivElement | null) {
    panel?.scrollIntoView?.({
        block: 'nearest',
        behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)')
            .matches
            ? 'auto'
            : 'smooth',
    });
}

/**
 * Where the period opens: under its button, at the right of the controls it is
 * among; on a phone at the bottom of the screen, over the page, as a date box
 * does, so no narrow button or scrolling row cuts it short.
 */
function Panel({
    title,
    phone,
    onClose,
    children,
}: {
    title: string;
    phone: boolean;
    onClose: () => void;
    children: ReactNode;
}) {
    const look = {
        'data-test': 'period-panel',
        // Opens at every menu's pace (motion.css).
        'data-slot': 'menu-panel',
        className: cn(
            'bg-popover text-popover-foreground animate-in fade-in-0 zoom-in-95 z-50 rounded-xl border shadow-md outline-none motion-reduce:animate-none',
            phone
                ? 'fixed inset-x-2 bottom-2 max-h-[calc(100dvh-1rem)] overflow-y-auto'
                : 'absolute end-0 top-full mt-2 origin-top-right scroll-mb-10 overflow-hidden',
        ),
    };

    if (!phone) {
        return (
            <div ref={scrollToEnd} role="dialog" aria-label={title} {...look}>
                {children}
            </div>
        );
    }

    return (
        <DialogPrimitive.Root open onOpenChange={(next) => !next && onClose()}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="animate-in fade-in-0 fixed inset-0 z-50 bg-(--overlay)" />
                <DialogPrimitive.Content aria-describedby={undefined} {...look}>
                    <DialogPrimitive.Title className="sr-only">
                        {title}
                    </DialogPrimitive.Title>
                    {children}
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}
