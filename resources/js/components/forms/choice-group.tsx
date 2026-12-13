import { cn } from '@/lib/utils';

export type Choice<T extends string> = {
    value: T;
    label: string;
    /** One short line under the label, only when the label alone is not enough. */
    hint?: string;
};

/**
 * A few options shown side by side as cards, one of which is chosen — the
 * coupon form's scope cards, as one control. A real radio group underneath,
 * so the keyboard and screen readers work as they do for any radio.
 */
export default function ChoiceGroup<T extends string>({
    name,
    label,
    choices,
    value,
    onChange,
    columns = 2,
    disabled = false,
    className,
}: {
    name: string;
    /** Read out for the group; shown above it. */
    label: string;
    choices: Choice<T>[];
    value: T | '';
    onChange: (value: T) => void;
    columns?: 2 | 3;
    disabled?: boolean;
    className?: string;
}) {
    return (
        <fieldset className={cn('grid gap-1.5', className)}>
            <legend className="mb-1.5 text-sm font-medium">{label}</legend>
            <div
                role="radiogroup"
                aria-label={label}
                className={cn(
                    'grid gap-2',
                    columns === 3 ? 'sm:grid-cols-3' : 'grid-cols-2',
                )}
            >
                {choices.map((choice) => {
                    const selected = value === choice.value;

                    return (
                        <label
                            key={choice.value}
                            className={cn(
                                'border-border flex min-h-11 cursor-pointer flex-col justify-center rounded-lg border-[1.5px] px-3 py-2 text-sm transition-colors',
                                'has-[:focus-visible]:ring-ring/50 has-[:focus-visible]:ring-[3px]',
                                selected
                                    ? 'border-brand bg-brand-subtle font-semibold'
                                    : 'hover:bg-muted/60',
                                disabled && 'cursor-not-allowed opacity-50',
                            )}
                        >
                            <input
                                type="radio"
                                name={name}
                                value={choice.value}
                                checked={selected}
                                disabled={disabled}
                                onChange={() => onChange(choice.value)}
                                className="sr-only"
                            />
                            <span>{choice.label}</span>
                            {choice.hint && (
                                <span className="text-muted-foreground text-xs font-normal">
                                    {choice.hint}
                                </span>
                            )}
                        </label>
                    );
                })}
            </div>
        </fieldset>
    );
}
