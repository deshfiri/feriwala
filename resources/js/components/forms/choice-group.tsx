import { cn } from '@/lib/utils';

export type Choice<T extends string> = {
    value: T;
    label: string;
    /** A few words under the label, only when the label alone is not enough. */
    hint?: string;
};

/**
 * A few options shown as cards, one of which is chosen: a radio mark and a
 * label, so it reads as a choice and never as a box to type in. A real radio
 * group underneath, so the keyboard and screen readers work as they do for
 * any radio. The text keeps one weight whether chosen or not, so choosing
 * never changes a card's height. Cards side by side share one height, and with a
 * line under any of them every label starts at the top, so the labels stay level
 * however long the lines are (owner, 2026-12-30).
 */
export default function ChoiceGroup<T extends string>({
    name,
    label,
    choices,
    value,
    onChange,
    columns = 2,
    disabled = false,
    tall = false,
    className,
}: {
    name: string;
    /** Read out for the group; shown above it. */
    label: string;
    choices: Choice<T>[];
    value: T | '';
    onChange: (value: T) => void;
    /** 1 stacks the cards; 2 or 3 set them side by side from a small screen up. */
    columns?: 1 | 2 | 3;
    disabled?: boolean;
    /** As tall as the icon cards beside them, such as checkout's address choice. */
    tall?: boolean;
    className?: string;
}) {
    const top = !tall && choices.some((choice) => choice.hint);

    return (
        <fieldset className={cn('grid gap-2', className)}>
            <legend className="mb-2 text-sm font-medium">{label}</legend>
            <div
                role="radiogroup"
                aria-label={label}
                className={cn(
                    // As far apart as the fields above and below, so the columns line up.
                    'grid auto-rows-fr gap-x-4 gap-y-2',
                    columns === 2 && 'sm:grid-cols-2',
                    columns === 3 && 'sm:grid-cols-3',
                )}
            >
                {choices.map((choice) => {
                    const selected = value === choice.value;

                    return (
                        <label
                            key={choice.value}
                            className={cn(
                                // `relative` holds the hidden input: without it, one far down a
                                // form gave the dialog round it an empty strip to scroll into.
                                'relative flex cursor-pointer gap-3 rounded-lg border px-3 py-2.5 text-sm transition-colors',
                                top ? 'items-start' : 'items-center',
                                tall && 'min-h-[74px] rounded-xl px-4',
                                'has-[:focus-visible]:ring-ring/50 has-[:focus-visible]:ring-[3px]',
                                selected
                                    ? 'border-brand bg-brand-subtle'
                                    : 'border-input hover:bg-muted/60',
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
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'flex size-4 shrink-0 items-center justify-center rounded-full border',
                                    // Level with the label's first line.
                                    top && 'mt-0.5',
                                    selected
                                        ? 'border-brand bg-brand'
                                        : 'border-input bg-background',
                                )}
                            >
                                {selected && (
                                    <span className="bg-brand-foreground size-1.5 rounded-full" />
                                )}
                            </span>
                            <span className="min-w-0">
                                <span className="block font-medium">
                                    {choice.label}
                                </span>
                                {choice.hint && (
                                    <span className="text-muted-foreground block text-xs">
                                        {choice.hint}
                                    </span>
                                )}
                            </span>
                        </label>
                    );
                })}
            </div>
        </fieldset>
    );
}
