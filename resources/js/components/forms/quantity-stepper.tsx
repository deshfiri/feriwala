import { useState } from 'react';
import { Minus, Plus } from '@/components/icons';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * A whole-number quantity with − and + either side, as one control.
 *
 * Submits through an ordinary named input, so it drops into a `<Form>` like
 * the number field it replaces. Typing is allowed; the value is held to
 * `min`…`max` when the field is left or a button is pressed. The server checks
 * the quantity again whatever is sent.
 *
 * Holds its own value from `defaultValue`, or follows `value` when the form
 * keeps it (then `onValueChange` hears every change, an empty field as '').
 * The one quantity control for every order, return, exchange and damage.
 */
export default function QuantityStepper({
    id,
    name,
    defaultValue,
    value,
    onValueChange,
    min = 1,
    max,
    label,
    size = 'default',
    invalid,
    disabled,
    required,
    describedBy,
    onCommit,
    className,
}: {
    id?: string;
    name: string;
    defaultValue?: number;
    /** The quantity as the form holds it; '' while nothing is entered. */
    value?: string;
    onValueChange?: (text: string) => void;
    min?: number;
    max?: number | null;
    /** Read out for the field; the buttons say "Decrease" / "Increase". */
    label: string;
    size?: 'default' | 'large';
    invalid?: boolean;
    disabled?: boolean;
    required?: boolean;
    /** The hint or error the field's label points to, from `FormField`. */
    describedBy?: string;
    /** Called with the held value when − or + is pressed, or a typed number is left or entered. */
    onCommit?: (quantity: number) => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const [ownText, setOwnText] = useState(
        defaultValue === undefined ? '' : String(defaultValue),
    );
    const controlled = value !== undefined;
    const text = controlled ? value : ownText;
    const setText = (next: string) => {
        if (!controlled) {
            setOwnText(next);
        }

        onValueChange?.(next);
    };

    const clamp = (value: number) => {
        const floored = Number.isFinite(value) ? Math.trunc(value) : min;
        const high = max ?? Number.MAX_SAFE_INTEGER;

        return Math.min(Math.max(floored, min), high);
    };
    const current = clamp(Number.parseInt(text, 10));
    const commit = (quantity: number) => {
        setText(String(quantity));

        if (quantity !== defaultValue) {
            onCommit?.(quantity);
        }
    };
    const step = (by: number) => commit(clamp(current + by));

    // On a phone the ordinary size is 40px, like every field beside it, and
    // each button a 40px square for a thumb.
    const button = cn(
        'text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:ring-ring flex shrink-0 items-center justify-center transition-colors focus-visible:ring-2 focus-visible:outline-none disabled:pointer-events-none disabled:opacity-40',
        size === 'large' ? 'w-11' : 'w-9 max-sm:w-10',
    );

    return (
        <div
            className={cn(
                'border-input bg-background focus-within:ring-ring/40 inline-flex w-fit items-stretch overflow-hidden rounded-lg border shadow-xs focus-within:ring-2',
                size === 'large' ? 'h-11' : 'h-9 max-sm:h-10',
                invalid && 'border-destructive',
                className,
            )}
            data-test="quantity-stepper"
        >
            <button
                type="button"
                className={button}
                onClick={() => step(-1)}
                disabled={disabled || current <= min}
                aria-label={t('common.decrease')}
            >
                <Minus className="size-4" aria-hidden="true" />
            </button>
            <input
                id={id}
                name={name}
                type="text"
                role="spinbutton"
                aria-valuemin={min}
                aria-valuemax={max ?? undefined}
                aria-valuenow={text === '' ? undefined : current}
                inputMode="numeric"
                autoComplete="off"
                value={text}
                placeholder={String(min)}
                onChange={(event) =>
                    setText(event.target.value.replace(/[^0-9]/g, ''))
                }
                onBlur={() => {
                    // A form-held field left empty stays empty: "not entered yet".
                    if (!(controlled && text === '')) {
                        commit(current);
                    }
                }}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && onCommit) {
                        event.preventDefault();
                        commit(current);
                    }
                }}
                disabled={disabled}
                required={required}
                aria-label={label}
                aria-describedby={describedBy}
                aria-invalid={invalid || undefined}
                className={cn(
                    'border-input w-14 border-x bg-transparent text-center font-medium tabular-nums outline-none',
                    size === 'large' ? 'text-base' : 'text-sm',
                )}
            />
            <button
                type="button"
                className={button}
                onClick={() => step(1)}
                disabled={
                    disabled ||
                    (max !== undefined && max !== null && current >= max)
                }
                aria-label={t('common.increase')}
            >
                <Plus className="size-4" aria-hidden="true" />
            </button>
        </div>
    );
}
