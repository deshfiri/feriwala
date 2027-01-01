import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/**
 * A Taka-decimal control for use inside {@link FormField}'s render prop,
 * where `FormField` already owns the label, description, hint and error
 * (§33.5) and `MoneyInput`'s own label would duplicate it.
 *
 * Submits the decimal string exactly as typed — "500.25" — never a
 * minor-unit integer; the server is the only place that converts it,
 * through `App\Support\Money\DecimalAmount::parse()` (§36.1).
 *
 * Uncontrolled by default. Pass `value` and `onChange` to drive it from state,
 * as the pricing fields do; the string is still only held, never computed on.
 */
export default function MoneyField({
    id,
    name,
    defaultValue,
    value,
    onChange,
    'aria-describedby': ariaDescribedBy,
    'aria-invalid': ariaInvalid,
    'aria-required': ariaRequired,
    symbol = '৳',
    placeholder = '0.00',
    className,
}: {
    id: string;
    name: string;
    defaultValue?: string;
    value?: string;
    onChange?: (value: string) => void;
    'aria-describedby'?: string;
    'aria-invalid'?: boolean;
    'aria-required'?: boolean;
    /** The currency symbol shown inside the field. Defaults to Taka. */
    symbol?: string;
    /** What an empty box means, where empty is an answer. */
    placeholder?: string;
    className?: string;
}) {
    return (
        <div className="relative">
            <span
                aria-hidden="true"
                className="text-muted-foreground pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-base md:text-sm"
            >
                {symbol}
            </span>
            <Input
                id={id}
                name={name}
                type="text"
                inputMode="decimal"
                autoComplete="off"
                pattern="^\d+(\.\d{1,2})?$"
                placeholder={placeholder}
                {...(value === undefined
                    ? { defaultValue }
                    : {
                          value,
                          onChange: (event) => onChange?.(event.target.value),
                      })}
                aria-describedby={ariaDescribedBy}
                aria-invalid={ariaInvalid}
                aria-required={ariaRequired}
                className={cn('pl-7 tabular-nums', className)}
            />
        </div>
    );
}
