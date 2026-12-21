import * as DialogPrimitive from '@radix-ui/react-dialog';
import {
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    Clock,
    X,
} from 'lucide-react';
import {
    useEffect,
    useId,
    useLayoutEffect,
    useRef,
    useState,
    type KeyboardEvent,
    type RefObject,
} from 'react';
import NativeSelect from '@/components/forms/native-select';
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

type Props = {
    /**
     * With a time as well. The value is then `YYYY-MM-DDTHH:mm`, and
     * `YYYY-MM-DD` without: exactly what the browser's own boxes gave.
     */
    time?: boolean;
    id?: string;
    /** Sends it with the form around it. */
    name?: string;
    /** Controlled, with `onChange`; or leave both out and give `defaultValue`. */
    value?: string;
    defaultValue?: string;
    onChange?: (value: string) => void;
    /** The first and last day that may be picked, `YYYY-MM-DD`. */
    min?: string;
    max?: string;
    /**
     * The time a day gets when it is picked before any time, `HH:mm`: `23:59`
     * suits an end. The time it is now, unless said.
     */
    defaultTime?: string;
    required?: boolean;
    disabled?: boolean;
    /** `sm` is the height of the controls above a table. */
    size?: 'sm' | 'default';
    className?: string;
    'aria-label'?: string;
    'aria-describedby'?: string;
    'aria-invalid'?: boolean;
    'aria-required'?: boolean;
    'data-test'?: string;
};

/**
 * The one box in Banij for a date, or a date and time (owner, 2026-12-21).
 *
 * Every browser draws its own calendar for `<input type="date">`, none of them
 * Banij's. This opens the calendar the dashboards' period picker has. It takes
 * and gives the same strings as the browser's box, and changes nothing about
 * them, so a form or a filter sends what it always sent.
 *
 * A date closes the panel as it is picked; a date and time stays open for the
 * time until Done. On a phone the panel sits at the bottom of the screen.
 */
export default function DateField({
    time = false,
    id,
    name,
    value,
    defaultValue = '',
    onChange,
    min,
    max,
    defaultTime,
    required = false,
    disabled = false,
    size = 'default',
    className,
    'aria-label': ariaLabel,
    'aria-describedby': describedBy,
    'aria-invalid': invalid,
    'aria-required': ariaRequired,
    'data-test': dataTest,
}: Props) {
    const { t, locale } = useTranslation();
    const valueId = useId();
    const [open, setOpen] = useState(false);
    const [own, setOwn] = useState(defaultValue);
    const trigger = useRef<HTMLButtonElement>(null);
    const posted = useRef<HTMLInputElement>(null);
    const initial = useRef(defaultValue);

    const length = time ? 16 : 10;
    const current = (value ?? own).slice(0, length);

    const change = (next: string) => {
        setOwn(next);
        onChange?.(next);
    };

    // The form is told, as it is when something is typed: some enable their
    // button only once something changed.
    const told = useRef(current);
    useEffect(() => {
        if (told.current !== current) {
            told.current = current;
            posted.current?.dispatchEvent(
                new Event('input', { bubbles: true }),
            );
        }
    }, [current]);

    // A form cleared after it is saved clears this box too.
    useEffect(() => {
        const form = posted.current?.form;
        const reset = () => setOwn(initial.current);

        form?.addEventListener('reset', reset);

        return () => form?.removeEventListener('reset', reset);
    }, []);

    const text =
        current === ''
            ? t(`common.date_field.${time ? 'choose_datetime' : 'choose_date'}`)
            : new Date(time ? `${current}Z` : day(current)).toLocaleString(
                  locale,
                  {
                      day: 'numeric',
                      month: 'short',
                      year: 'numeric',
                      ...(time
                          ? {
                                hour: 'numeric',
                                minute: '2-digit',
                                hour12: true,
                            }
                          : {}),
                      timeZone: 'UTC',
                  },
              );
    const clearable = current !== '' && !required && !disabled;

    return (
        <div className={cn('relative w-full min-w-0', className)}>
            <button
                ref={trigger}
                type="button"
                id={id}
                data-slot="input"
                data-test={dataTest}
                disabled={disabled}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-label={ariaLabel}
                aria-describedby={
                    describedBy ? `${describedBy} ${valueId}` : valueId
                }
                aria-invalid={invalid}
                aria-required={ariaRequired}
                onClick={() => setOpen(true)}
                className={cn(
                    'border-input dark:bg-input/30 flex w-full min-w-0 items-center gap-2 border bg-transparent pl-3 text-left text-base shadow-xs transition-[color,box-shadow] outline-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm',
                    'focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]',
                    'aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive',
                    open && 'border-ring ring-ring/50 ring-[3px]',
                    size === 'sm' ? 'h-8 rounded-lg' : 'h-9 rounded-md',
                    clearable ? 'pr-8' : 'pr-3',
                )}
            >
                <CalendarDays
                    aria-hidden="true"
                    className="text-muted-foreground size-4 shrink-0"
                />
                <span
                    id={valueId}
                    className={cn(
                        'truncate',
                        current === '' && 'text-muted-foreground',
                    )}
                >
                    {text}
                </span>
            </button>

            {clearable && (
                <button
                    type="button"
                    aria-label={`${t('common.date_field.clear')}${ariaLabel ? `: ${ariaLabel}` : ''}`}
                    onClick={() => {
                        change('');
                        trigger.current?.focus();
                    }}
                    className="text-muted-foreground hover:text-foreground focus-visible:ring-ring/50 absolute inset-y-0 right-0 grid w-8 place-items-center rounded-md outline-none focus-visible:ring-[3px]"
                >
                    <X aria-hidden="true" className="size-3.5" />
                </button>
            )}

            {/*
             * What the form sends. A text box nobody sees rather than a hidden
             * one, because the browser does not check that a hidden one is
             * filled in; its "fill in this field" points here.
             */}
            <input
                ref={posted}
                type="text"
                name={name}
                value={current}
                onChange={() => undefined}
                onFocus={() => trigger.current?.focus()}
                required={required}
                disabled={disabled}
                tabIndex={-1}
                aria-hidden="true"
                autoComplete="off"
                className="pointer-events-none absolute bottom-0 left-4 -z-10 h-px w-px opacity-0"
            />

            {open && (
                <Panel
                    trigger={trigger}
                    title={ariaLabel}
                    time={time}
                    value={current}
                    min={min}
                    max={max}
                    defaultTime={defaultTime}
                    required={required}
                    onChange={change}
                    onClose={() => setOpen(false)}
                />
            )}
        </div>
    );
}

function Panel({
    trigger,
    title,
    time,
    value,
    min,
    max,
    defaultTime,
    required,
    onChange,
    onClose,
}: {
    trigger: RefObject<HTMLButtonElement | null>;
    title?: string;
    time: boolean;
    value: string;
    min?: string;
    max?: string;
    defaultTime?: string;
    required: boolean;
    onChange: (value: string) => void;
    onClose: () => void;
}) {
    const { t, locale } = useTranslation();
    const moment = now();
    const today = moment.slice(0, 10);
    const picked = value === '' ? null : value.slice(0, 10);
    const at = value === '' ? null : value.slice(11, 16);

    const within = (date: string) =>
        (min === undefined || date >= min) &&
        (max === undefined || date <= max);
    const start =
        picked ??
        (min !== undefined && today < min
            ? min
            : max !== undefined && today > max
              ? max
              : today);

    // The day the arrow keys are at; the calendar shows its month.
    const [cursor, setCursor] = useState(start);
    const month = monthOf(cursor);
    // Held as state: the panel is drawn a moment after this is, and only then
    // can it be measured.
    const [panel, setPanel] = useState<HTMLDivElement | null>(null);
    const { place, placed } = usePlace(trigger, panel);
    // The keys are at the chosen day as soon as the panel is in its place.
    const follow = useRef(true);

    const show = (next: string) =>
        setCursor(
            // The same day of the month where there is one.
            [cursor.slice(8), '30', '29', '28']
                .map((number) => `${next}-${number}`)
                .find(
                    (date) =>
                        !Number.isNaN(day(date).getTime()) &&
                        day(date).toISOString().startsWith(next),
                ) ?? `${next}-01`,
        );

    useEffect(() => {
        if (placed && follow.current) {
            follow.current = false;
            panel
                ?.querySelector<HTMLButtonElement>(`[data-day="${cursor}"]`)
                ?.focus({ preventScroll: true });
        }
    }, [cursor, panel, placed]);

    const onKeyDown = (event: KeyboardEvent) => {
        const by = {
            ArrowLeft: -1,
            ArrowRight: 1,
            ArrowUp: -7,
            ArrowDown: 7,
        }[event.key];

        if (
            by === undefined ||
            !(event.target as HTMLElement).hasAttribute('data-day')
        ) {
            return;
        }

        event.preventDefault();
        const next = shiftDay(cursor, by);

        if (within(next)) {
            follow.current = true;
            setCursor(next);
        }
    };

    const pick = (date: string) => {
        setCursor(date);

        if (!time) {
            onChange(date);
            onClose();

            return;
        }

        onChange(`${date}T${at ?? defaultTime ?? moment.slice(11)}`);
    };

    const setTime = (next: Partial<ReturnType<typeof clock>>) =>
        onChange(
            `${picked ?? cursor}T${timeOf({ ...clock(at ?? defaultTime ?? moment.slice(11)), ...next })}`,
        );

    const year = Number(month.slice(0, 4));
    const first = min
        ? Number(min.slice(0, 4))
        : Number(today.slice(0, 4)) - 100;
    const last = max ? Number(max.slice(0, 4)) : Number(today.slice(0, 4)) + 20;
    const years = Array.from(
        { length: Math.max(last, year) - Math.min(first, year) + 1 },
        (_, index) => Math.max(last, year) - index,
    );
    const shownTime = at === null ? null : clock(at);

    return (
        <DialogPrimitive.Root open onOpenChange={(next) => !next && onClose()}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="max-sm:animate-in max-sm:fade-in-0 fixed inset-0 z-50 max-sm:bg-(--overlay)" />
                <DialogPrimitive.Content
                    ref={setPanel}
                    aria-describedby={undefined}
                    data-test="date-panel"
                    style={place}
                    onKeyDown={onKeyDown}
                    onOpenAutoFocus={(event) => event.preventDefault()}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        trigger.current?.focus({ preventScroll: true });
                    }}
                    className="bg-popover text-popover-foreground animate-in fade-in-0 zoom-in-95 ease-settle fixed z-50 max-h-[calc(100dvh-1rem)] overflow-y-auto rounded-xl border shadow-md duration-150 outline-none motion-reduce:animate-none max-sm:inset-x-2 max-sm:bottom-2"
                >
                    <DialogPrimitive.Title className="sr-only">
                        {title ??
                            t(
                                `common.date_field.${time ? 'choose_datetime' : 'choose_date'}`,
                            )}
                    </DialogPrimitive.Title>

                    <div className="p-3">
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
                            className="mx-auto max-sm:w-full"
                            title={
                                <div className="mb-3 flex items-center gap-1">
                                    <Step
                                        label={t(
                                            'common.date_field.previous_month',
                                        )}
                                        disabled={
                                            min !== undefined &&
                                            month <= monthOf(min)
                                        }
                                        onClick={() =>
                                            show(shiftMonth(month, -1))
                                        }
                                    >
                                        <ChevronLeft aria-hidden="true" />
                                    </Step>
                                    <NativeSelect
                                        size="sm"
                                        className="min-w-0 flex-1 sm:w-auto"
                                        aria-label={t(
                                            'common.date_field.month',
                                        )}
                                        value={month.slice(5)}
                                        onChange={(event) =>
                                            show(
                                                `${month.slice(0, 4)}-${event.target.value}`,
                                            )
                                        }
                                    >
                                        {Array.from(
                                            { length: 12 },
                                            (_, index) =>
                                                String(index + 1).padStart(
                                                    2,
                                                    '0',
                                                ),
                                        ).map((number) => (
                                            <option key={number} value={number}>
                                                {day(
                                                    `2024-${number}-01`,
                                                ).toLocaleDateString(locale, {
                                                    month: 'short',
                                                    timeZone: 'UTC',
                                                })}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <NativeSelect
                                        size="sm"
                                        className="min-w-0 flex-1 sm:w-auto"
                                        aria-label={t('common.date_field.year')}
                                        value={year}
                                        onChange={(event) =>
                                            show(
                                                `${event.target.value}-${month.slice(5)}`,
                                            )
                                        }
                                    >
                                        {years.map((option) => (
                                            <option key={option} value={option}>
                                                {option}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <Step
                                        label={t(
                                            'common.date_field.next_month',
                                        )}
                                        disabled={
                                            max !== undefined &&
                                            month >= monthOf(max)
                                        }
                                        onClick={() =>
                                            show(shiftMonth(month, 1))
                                        }
                                    >
                                        <ChevronRight aria-hidden="true" />
                                    </Step>
                                </div>
                            }
                        />
                    </div>

                    {time && (
                        <div
                            role="group"
                            aria-label={t('common.date_field.time')}
                            className="flex items-center gap-1.5 border-t p-3"
                        >
                            <Clock
                                aria-hidden="true"
                                className="text-muted-foreground mr-1 size-4 shrink-0"
                            />
                            <NativeSelect
                                size="sm"
                                className="min-w-0 flex-1 sm:w-auto"
                                aria-label={t('common.date_field.hour')}
                                value={shownTime?.hour ?? ''}
                                onChange={(event) =>
                                    setTime({
                                        hour: Number(event.target.value),
                                    })
                                }
                            >
                                {shownTime === null && (
                                    <option value="">--</option>
                                )}
                                {Array.from(
                                    { length: 12 },
                                    (_, index) => index || 12,
                                ).map((hour) => (
                                    <option key={hour} value={hour}>
                                        {hour}
                                    </option>
                                ))}
                            </NativeSelect>
                            <span aria-hidden="true">:</span>
                            <NativeSelect
                                size="sm"
                                className="min-w-0 flex-1 sm:w-auto"
                                aria-label={t('common.date_field.minute')}
                                value={shownTime?.minute ?? ''}
                                onChange={(event) =>
                                    setTime({ minute: event.target.value })
                                }
                            >
                                {shownTime === null && (
                                    <option value="">--</option>
                                )}
                                {Array.from({ length: 60 }, (_, index) =>
                                    String(index).padStart(2, '0'),
                                ).map((minute) => (
                                    <option key={minute} value={minute}>
                                        {minute}
                                    </option>
                                ))}
                            </NativeSelect>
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
                                            'focus-visible:ring-ring/50 h-7 rounded-md px-2 text-xs font-medium transition-colors outline-none focus-visible:ring-2',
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

                    <div className="flex items-center gap-2 border-t p-2">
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
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="ms-auto"
                            disabled={!within(today)}
                            onClick={() => {
                                if (time) {
                                    setCursor(today);
                                    onChange(moment);
                                } else {
                                    pick(today);
                                }
                            }}
                        >
                            {t(`common.date_field.${time ? 'now' : 'today'}`)}
                        </Button>
                        {time && (
                            <Button type="button" size="sm" onClick={onClose}>
                                {t('common.date_field.done')}
                            </Button>
                        )}
                    </div>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

function Step({
    label,
    ...props
}: { label: string } & React.ComponentProps<typeof Button>) {
    return (
        <Button
            type="button"
            variant="ghost"
            size="icon"
            className="size-8 shrink-0"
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
