import * as DialogPrimitive from '@radix-ui/react-dialog';
import {
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
    type ComponentProps,
    type KeyboardEvent,
    type RefObject,
} from 'react';
import {
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Clock,
} from '@/components/icons';
import MonthGrid from '@/components/month-grid';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import {
    clock,
    day,
    monthOf,
    now,
    shiftDay,
    shiftMonth,
    timeOf,
} from '@/lib/calendar';
import { cn } from '@/lib/utils';

/** What the middle of the panel shows. */
type View = 'days' | 'months' | 'years' | 'hours' | 'minutes';

/** How many years one page of them has. */
const YEARS = 12;

const two = (value: number) => String(value).padStart(2, '0');

/**
 * The calendar a {@see DateField} opens (owner, 2026-12-21 and 22).
 *
 * The month's name opens the months, and the year there the years; the hour and
 * the minute open theirs. Each is picked in the same place in the same way, so
 * nothing here is drawn by the browser or the phone, and the panel never
 * changes size while it is used. The minutes go by fives, large enough for a
 * finger, and the arrows beside them by one.
 */
export default function DatePanel({
    trigger,
    title,
    text,
    time,
    value,
    min,
    max,
    defaultTime,
    end,
    required,
    onChange,
    onClose,
}: {
    trigger: RefObject<HTMLButtonElement | null>;
    title?: string;
    /** The value as the box shows it, for a phone, where the box is covered. */
    text: string | null;
    time: boolean;
    value: string;
    min?: string;
    max?: string;
    defaultTime?: string;
    /** When something ends: no "Set to now". */
    end: boolean;
    required: boolean;
    onChange: (value: string) => void;
    onClose: () => void;
}) {
    const { t, locale } = useTranslation();
    const today = now().slice(0, 10);
    const picked = value === '' ? null : value.slice(0, 10);
    const at = value === '' ? null : value.slice(11, 16);
    const shownTime = at === null ? null : clock(at);

    const within = (date: string) =>
        (min === undefined || date >= min) &&
        (max === undefined || date <= max);

    const [view, setView] = useState<View>('days');
    // The day the arrow keys are at; the calendar shows its month.
    const [cursor, setCursor] = useState(
        picked ??
            (min !== undefined && today < min
                ? min
                : max !== undefined && today > max
                  ? max
                  : today),
    );
    const month = monthOf(cursor);
    const year = Number(month.slice(0, 4));
    // The last year on the page of years, which opens a few years either side.
    const [lastYear, setLastYear] = useState(year);

    // Held as state: the panel is drawn a moment after this is, and only then
    // can it be measured.
    const [panel, setPanel] = useState<HTMLDivElement | null>(null);
    const { place, placed } = usePlace(trigger, panel);
    // The keys follow to the chosen day, month or hour as each comes on screen.
    const follow = useRef(true);

    const turnTo = (next: View) => {
        follow.current = true;
        setView(next);
    };

    useEffect(() => {
        if (!placed || !panel || !follow.current) {
            return;
        }

        follow.current = false;
        (
            panel.querySelector<HTMLElement>(
                view === 'days' ? `[data-day="${cursor}"]` : '[data-chosen]',
            ) ??
            panel.querySelector<HTMLElement>('[data-option]:not(:disabled)')
        )?.focus({ preventScroll: true });
    }, [cursor, panel, placed, view]);

    /** Another month, at the same day where it has one and it may be picked. */
    const show = (next: string) => {
        const days = [cursor.slice(8), '30', '29', '28']
            .map((number) => `${next}-${number}`)
            .filter((date) => {
                const real = day(date);

                return (
                    !Number.isNaN(real.getTime()) &&
                    real.toISOString().startsWith(date)
                );
            });
        const date = days[0];

        setCursor(
            within(date)
                ? date
                : max !== undefined && date > max
                  ? max
                  : (min ?? date),
        );
    };

    const monthOpen = (next: string) =>
        (min === undefined || next >= monthOf(min)) &&
        (max === undefined || next <= monthOf(max));
    const yearOpen = (next: number) =>
        (min === undefined || next >= Number(min.slice(0, 4))) &&
        (max === undefined || next <= Number(max.slice(0, 4)));

    const onKeyDown = (event: KeyboardEvent) => {
        const target = event.target as HTMLElement;
        const across = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
        const down = { ArrowUp: -1, ArrowDown: 1 }[event.key];

        if (across === undefined && down === undefined) {
            return;
        }

        if (target.hasAttribute('data-day')) {
            event.preventDefault();
            const next = shiftDay(cursor, across ?? (down ?? 0) * 7);

            if (within(next)) {
                follow.current = true;
                setCursor(next);
            }
        } else if (target.hasAttribute('data-option')) {
            event.preventDefault();
            const options = [
                ...(panel?.querySelectorAll<HTMLElement>('[data-option]') ??
                    []),
            ];
            options[
                options.indexOf(target) + (across ?? (down ?? 0) * 3)
            ]?.focus();
        }
    };

    const pick = (date: string) => {
        setCursor(date);

        if (time) {
            onChange(`${date}T${at ?? defaultTime ?? now().slice(11)}`);
        } else {
            onChange(date);
            onClose();
        }
    };

    const setTime = (next: Partial<ReturnType<typeof clock>>) =>
        onChange(
            `${picked ?? cursor}T${timeOf({ ...clock(at ?? defaultTime ?? now().slice(11)), ...next })}`,
        );

    const setNow = () => {
        // Read as it is pressed: the panel may have been open a while.
        const moment = now();

        setCursor(moment.slice(0, 10));
        turnTo('days');
        onChange(moment);
    };

    const step = (by: 1 | -1) => {
        if (view === 'minutes') {
            const minute = Number(shownTime?.minute ?? 0) + by;
            setTime({ minute: two((minute + 60) % 60) });
        } else if (view === 'years') {
            setLastYear((shown) => shown + by * YEARS);
        } else {
            show(shiftMonth(month, view === 'months' ? by * 12 : by));
        }
    };
    const stepOpen = (by: 1 | -1) =>
        view === 'minutes' ||
        (view === 'years'
            ? yearOpen(by === 1 ? lastYear + 1 : lastYear - YEARS)
            : view === 'months'
              ? yearOpen(year + by)
              : monthOpen(shiftMonth(month, by)));
    const ofTime = view === 'hours' || view === 'minutes';

    return (
        <DialogPrimitive.Root open onOpenChange={(next) => !next && onClose()}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="max-sm:animate-in max-sm:fade-in-0 fixed inset-0 z-50 max-sm:bg-(--overlay)" />
                <DialogPrimitive.Content
                    ref={setPanel}
                    aria-describedby={undefined}
                    data-test="date-panel"
                    data-view={view}
                    style={place}
                    onKeyDown={onKeyDown}
                    onOpenAutoFocus={(event) => event.preventDefault()}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        trigger.current?.focus({ preventScroll: true });
                    }}
                    // Opens at every menu's pace (motion.css).
                    data-slot="menu-panel"
                    className="bg-popover text-popover-foreground animate-in fade-in-0 zoom-in-95 fixed z-50 max-h-[calc(100dvh-1rem)] w-76 overflow-y-auto rounded-xl border shadow-lg outline-none motion-reduce:animate-none max-sm:inset-x-2 max-sm:bottom-2 max-sm:w-auto"
                >
                    <DialogPrimitive.Title className="sr-only">
                        {title ??
                            t(
                                `common.date_field.${time ? 'choose_datetime' : 'choose_date'}`,
                            )}
                    </DialogPrimitive.Title>

                    <p
                        aria-hidden="true"
                        className={cn(
                            'border-b px-4 py-3 text-center text-sm font-medium sm:hidden',
                            text === null && 'text-muted-foreground',
                        )}
                    >
                        {text ??
                            t(
                                `common.date_field.${time ? 'choose_datetime' : 'choose_date'}`,
                            )}
                    </p>

                    <div className="px-4 pt-3 pb-2">
                        <div className="mb-2 flex h-9 items-center justify-between">
                            <Step
                                label={t(
                                    `common.date_field.${view === 'days' ? 'previous_month' : 'earlier'}`,
                                )}
                                hidden={view === 'hours'}
                                disabled={!stepOpen(-1)}
                                onClick={() => step(-1)}
                            >
                                <ChevronLeft aria-hidden="true" />
                            </Step>
                            {ofTime || view === 'years' ? (
                                <p
                                    aria-live="polite"
                                    className="text-sm font-semibold"
                                >
                                    {view === 'years'
                                        ? `${lastYear - YEARS + 1} – ${lastYear}`
                                        : t(
                                              `common.date_field.${view === 'hours' ? 'hour' : 'minute'}`,
                                          )}
                                </p>
                            ) : (
                                <button
                                    type="button"
                                    data-test="date-heading"
                                    aria-label={`${t(
                                        `common.date_field.${view === 'days' ? 'choose_month' : 'choose_year'}`,
                                    )}: ${heading(month, view, locale)}`}
                                    onClick={() => {
                                        if (view === 'months') {
                                            setLastYear(year + 5);
                                        }

                                        turnTo(
                                            view === 'days'
                                                ? 'months'
                                                : 'years',
                                        );
                                    }}
                                    className="hover:bg-accent focus-visible:ring-ring/50 flex h-8 items-center gap-1 rounded-md px-2.5 text-sm font-semibold transition-colors outline-none focus-visible:ring-2"
                                >
                                    {heading(month, view, locale)}
                                    <ChevronDown
                                        aria-hidden="true"
                                        className="text-muted-foreground size-4"
                                    />
                                </button>
                            )}
                            <Step
                                label={t(
                                    `common.date_field.${view === 'days' ? 'next_month' : 'later'}`,
                                )}
                                hidden={view === 'hours'}
                                disabled={!stepOpen(1)}
                                onClick={() => step(1)}
                            >
                                <ChevronRight aria-hidden="true" />
                            </Step>
                        </div>

                        {/* As tall as a month of six weeks, whatever it shows. */}
                        <div className="h-[16.5rem]">
                            {view === 'days' && (
                                <MonthGrid
                                    month={month}
                                    locale={locale}
                                    today={today}
                                    min={min}
                                    max={max}
                                    low={picked}
                                    high={picked}
                                    tabStop={cursor}
                                    onPick={pick}
                                    className="w-full"
                                    title={<></>}
                                />
                            )}
                            {view === 'months' && (
                                <Options
                                    options={Array.from(
                                        { length: 12 },
                                        (_, index) => {
                                            const key = `${year}-${two(index + 1)}`;

                                            return {
                                                key,
                                                label: day(
                                                    `${key}-01`,
                                                ).toLocaleDateString(locale, {
                                                    month: 'short',
                                                    timeZone: 'UTC',
                                                }),
                                                chosen: key === month,
                                                current: key === monthOf(today),
                                                disabled: !monthOpen(key),
                                            };
                                        },
                                    )}
                                    onPick={(key) => {
                                        show(key);
                                        turnTo('days');
                                    }}
                                />
                            )}
                            {view === 'years' && (
                                <Options
                                    options={Array.from(
                                        { length: YEARS },
                                        (_, index) => {
                                            const option =
                                                lastYear - YEARS + 1 + index;

                                            return {
                                                key: String(option),
                                                label: String(option),
                                                chosen: option === year,
                                                current:
                                                    String(option) ===
                                                    today.slice(0, 4),
                                                disabled: !yearOpen(option),
                                            };
                                        },
                                    )}
                                    onPick={(key) => {
                                        show(`${key}-${month.slice(5)}`);
                                        turnTo('months');
                                    }}
                                />
                            )}
                            {view === 'hours' && (
                                <Options
                                    options={Array.from(
                                        { length: 12 },
                                        (_, index) => ({
                                            key: String(index || 12),
                                            label: String(index || 12),
                                            chosen:
                                                shownTime?.hour ===
                                                (index || 12),
                                        }),
                                    )}
                                    onPick={(key) => {
                                        setTime({ hour: Number(key) });
                                        turnTo('minutes');
                                    }}
                                />
                            )}
                            {view === 'minutes' && (
                                <Options
                                    options={Array.from(
                                        { length: 12 },
                                        (_, index) => ({
                                            key: two(index * 5),
                                            label: two(index * 5),
                                            chosen:
                                                shownTime?.minute ===
                                                two(index * 5),
                                        }),
                                    )}
                                    onPick={(key) => {
                                        setTime({ minute: key });
                                        turnTo('days');
                                    }}
                                />
                            )}
                        </div>
                    </div>

                    {time && (
                        <div
                            role="group"
                            aria-label={t('common.date_field.time')}
                            className="flex items-center gap-2 border-t px-4 py-3"
                        >
                            <Clock
                                aria-hidden="true"
                                className="text-muted-foreground size-4 shrink-0"
                            />
                            <span className="me-auto text-sm font-medium">
                                {t('common.date_field.time')}
                            </span>
                            <TimePart
                                label={t('common.date_field.hour')}
                                open={view === 'hours'}
                                onClick={() =>
                                    turnTo(view === 'hours' ? 'days' : 'hours')
                                }
                            >
                                {shownTime === null
                                    ? '--'
                                    : String(shownTime.hour)}
                            </TimePart>
                            <span
                                aria-hidden="true"
                                className="text-muted-foreground -mx-1"
                            >
                                :
                            </span>
                            <TimePart
                                label={t('common.date_field.minute')}
                                open={view === 'minutes'}
                                onClick={() =>
                                    turnTo(
                                        view === 'minutes' ? 'days' : 'minutes',
                                    )
                                }
                            >
                                {shownTime?.minute ?? '--'}
                            </TimePart>
                            <div
                                role="group"
                                aria-label={t('common.date_field.half')}
                                className="bg-muted flex shrink-0 gap-0.5 rounded-lg p-0.5"
                            >
                                {(['am', 'pm'] as const).map((half) => (
                                    <button
                                        key={half}
                                        type="button"
                                        aria-pressed={shownTime?.half === half}
                                        onClick={() => setTime({ half })}
                                        className={cn(
                                            'focus-visible:ring-ring/50 h-8 rounded-md px-2.5 text-xs font-medium transition-colors outline-none focus-visible:ring-2',
                                            shownTime?.half === half
                                                ? 'bg-brand text-brand-foreground'
                                                : 'text-muted-foreground hover:text-foreground',
                                        )}
                                    >
                                        {t(`common.date_field.${half}`)}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    <div className="flex items-center gap-1 border-t px-2 py-2">
                        {!required && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                disabled={value === ''}
                                onClick={() => {
                                    onChange('');
                                    onClose();
                                }}
                            >
                                {t('common.date_field.clear')}
                            </Button>
                        )}
                        {time && !end && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                disabled={!within(today)}
                                onClick={setNow}
                            >
                                {t('common.date_field.now')}
                            </Button>
                        )}
                        {time ? (
                            <Button
                                type="button"
                                size="sm"
                                className="ms-auto min-w-20"
                                onClick={onClose}
                            >
                                {t('common.date_field.done')}
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="ms-auto"
                                disabled={!within(today)}
                                onClick={() => pick(now().slice(0, 10))}
                            >
                                {t('common.date_field.today')}
                            </Button>
                        )}
                    </div>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

/** "December 2026" over the days, "2026" over the months. */
function heading(month: string, view: View, locale: string): string {
    return view === 'months'
        ? month.slice(0, 4)
        : day(`${month}-01`).toLocaleDateString(locale, {
              month: 'long',
              year: 'numeric',
              timeZone: 'UTC',
          });
}

/** Months, years, hours or minutes, filling the calendar's own space. */
function Options({
    options,
    onPick,
}: {
    options: {
        key: string;
        label: string;
        chosen: boolean;
        /** This month or this year. */
        current?: boolean;
        disabled?: boolean;
    }[];
    onPick: (key: string) => void;
}) {
    return (
        <div className="grid h-full auto-rows-fr grid-cols-3 gap-1.5">
            {options.map((option) => (
                <button
                    key={option.key}
                    type="button"
                    data-option={option.key}
                    data-chosen={option.chosen || undefined}
                    aria-pressed={option.chosen}
                    disabled={option.disabled}
                    onClick={() => onPick(option.key)}
                    className={cn(
                        'focus-visible:ring-ring/50 flex items-center justify-center rounded-md text-sm tabular-nums transition-colors outline-none focus-visible:ring-2',
                        option.chosen
                            ? 'bg-brand text-brand-foreground font-semibold'
                            : 'enabled:hover:bg-accent',
                        !option.chosen &&
                            option.current &&
                            'text-brand font-semibold',
                        option.disabled &&
                            'text-muted-foreground/40 cursor-not-allowed',
                    )}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}

/** The hour or the minute: shows it, and opens its choices above. */
function TimePart({
    label,
    open,
    children,
    onClick,
}: {
    label: string;
    open: boolean;
    children: string;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            aria-label={`${label}: ${children}`}
            aria-expanded={open}
            onClick={onClick}
            className={cn(
                'focus-visible:ring-ring/50 h-9 w-11 shrink-0 rounded-lg border text-sm font-medium tabular-nums transition-colors outline-none focus-visible:ring-2',
                open
                    ? 'border-brand bg-brand-subtle text-brand'
                    : 'border-input hover:bg-accent',
            )}
        >
            {children}
        </button>
    );
}

function Step({
    label,
    hidden = false,
    ...props
}: { label: string; hidden?: boolean } & ComponentProps<typeof Button>) {
    return (
        <Button
            type="button"
            variant="ghost"
            size="icon"
            className={cn('size-8 shrink-0', hidden && 'invisible')}
            aria-label={label}
            {...props}
        />
    );
}

/**
 * Where the panel goes on a computer: under its box, above it when there is no
 * room below, and never past the edge of the screen. The page cannot scroll
 * while the panel is open, so it is worked out once, and again if the window
 * changes size. On a phone the stylesheet places it.
 */
function usePlace(
    trigger: RefObject<HTMLButtonElement | null>,
    panel: HTMLDivElement | null,
) {
    const [placed, setPlaced] = useState(false);
    const [place, setPlace] = useState<{ top: number; left: number }>();

    useLayoutEffect(() => {
        const work = () => {
            const box = trigger.current?.getBoundingClientRect();
            if (!box || !panel) {
                return;
            }

            setPlaced(true);

            if (window.innerWidth < 640) {
                setPlace(undefined);

                return;
            }

            const edge = 8;
            const below = box.bottom + 6;
            const above = box.top - 6 - panel.offsetHeight;
            const fits =
                below + panel.offsetHeight <= window.innerHeight - edge;

            setPlace({
                top: Math.max(
                    edge,
                    fits || above < edge
                        ? Math.min(
                              below,
                              window.innerHeight - edge - panel.offsetHeight,
                          )
                        : above,
                ),
                left: Math.max(
                    edge,
                    Math.min(
                        box.left,
                        window.innerWidth - edge - panel.offsetWidth,
                    ),
                ),
            });
        };

        work();
        window.addEventListener('resize', work);

        return () => window.removeEventListener('resize', work);
    }, [trigger, panel]);

    return { place, placed };
}
