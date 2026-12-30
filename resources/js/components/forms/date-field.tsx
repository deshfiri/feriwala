import { useEffect, useId, useRef, useState } from 'react';
import { CalendarDays, X } from '@/components/icons';
import DatePanel from '@/components/forms/date-panel';
import { useTranslation } from '@/hooks/use-translation';
import { day } from '@/lib/calendar';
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
     * The time a day gets when it is picked before any time, `HH:mm`. The time
     * it is now, unless said.
     */
    defaultTime?: string;
    /**
     * When something ends: a day picked before any time gets 11:59 PM, and
     * there is no "Set to now", which would end it at once.
     */
    end?: boolean;
    required?: boolean;
    disabled?: boolean;
    /** `sm` is the height of the controls above a table. */
    size?: 'sm' | 'default';
    /** Said while empty, in place of "Choose date": a filter's From or To. */
    placeholder?: string;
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
 * time until Done. On a phone the panel sits at the bottom of the screen. The
 * panel itself is {@see DatePanel}.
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
    end = false,
    required = false,
    disabled = false,
    size = 'default',
    placeholder,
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
            ? (placeholder ??
              t(
                  `common.date_field.${time ? 'choose_datetime' : 'choose_date'}`,
              ))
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
                <DatePanel
                    trigger={trigger}
                    title={ariaLabel}
                    text={current === '' ? null : text}
                    time={time}
                    value={current}
                    min={min}
                    max={max}
                    defaultTime={end ? '23:59' : defaultTime}
                    end={end}
                    required={required}
                    onChange={change}
                    onClose={() => setOpen(false)}
                />
            )}
        </div>
    );
}
