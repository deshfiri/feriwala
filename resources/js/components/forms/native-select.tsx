import { useRef, type ChangeEvent, type ComponentProps } from 'react';
import { ChevronDown } from '@/components/icons';
import { cn } from '@/lib/utils';

/** What a select holds, the same for one choice and for several. */
const chosen = (select: HTMLSelectElement): string =>
    select.multiple
        ? Array.from(select.selectedOptions, (option) => option.value).join(
              '\u0000',
          )
        : select.value;

/**
 * A native `<select>` dressed as the rest of the form controls.
 *
 * Native on purpose. It posts with the surrounding `<Form>` without any wiring,
 * opens the operating system's own picker on a phone, and works before the
 * page has hydrated — which is why screens reach for it over the Radix select.
 * What they should not do is restyle it by hand: five copies of the same class
 * string had drifted a pixel taller than `Input` and to a different corner.
 *
 * `className` lands on the wrapper, so a width such as `w-44` still sizes the
 * control. Everything else — `name`, `value`, `onChange`, `aria-*` — goes to
 * the `<select>` itself.
 *
 * `size="sm"` matches the table toolbar, where the search field and buttons are
 * all 32px tall; there it is as wide as its longest choice, up to 288px.
 *
 * A choice is taken the moment it is made. Picking from the list sends two
 * events, `input` and then `change`, and React tells `onChange` only of the
 * second. Anything that drew the form again in between (a form that watches
 * its fields as they are typed, as the Edit details pop-up does) put a
 * controlled select back to the value it was still being given: the picked
 * reason fell back to "Choose a reason…" (2026-12-27). So `onChange` is told
 * on `input`, before anything can draw, and the `change` that follows with
 * the same choice is not told again.
 */
type InputEventOf = Parameters<
    NonNullable<ComponentProps<'select'>['onInput']>
>[0];

export default function NativeSelect({
    className,
    size = 'default',
    onChange,
    onInput,
    ...props
}: Omit<ComponentProps<'select'>, 'size'> & {
    size?: 'sm' | 'default';
}) {
    // The choice already told on `input`, until its `change` arrives.
    const told = useRef<string | null>(null);

    const handleInput = (event: InputEventOf) => {
        onInput?.(event);

        if (onChange) {
            told.current = chosen(event.currentTarget);
            onChange(event as unknown as ChangeEvent<HTMLSelectElement>);
        }
    };

    const handleChange = (event: ChangeEvent<HTMLSelectElement>) => {
        const already = told.current;
        told.current = null;

        if (already !== null && already === chosen(event.currentTarget)) {
            return;
        }

        onChange?.(event);
    };

    return (
        <div
            className={cn(
                'relative',
                // Beside other filters it takes its longest choice's width,
                // up to a limit: one very long store name does not stretch it
                // across the toolbar.
                size === 'sm' ? 'w-full sm:w-auto sm:max-w-72' : 'w-full',
                className,
            )}
        >
            <select
                data-slot="native-select"
                className={cn(
                    'border-input dark:bg-input/30 w-full min-w-0 appearance-none rounded-lg border bg-transparent pr-9 pl-3 text-sm shadow-xs transition-[color,box-shadow] outline-none',
                    'focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]',
                    'disabled:cursor-not-allowed disabled:opacity-50',
                    'aria-invalid:border-destructive aria-invalid:ring-destructive/20',
                    size === 'sm' ? 'h-8' : 'h-9',
                )}
                {...props}
                onInput={handleInput}
                onChange={handleChange}
            />

            <ChevronDown
                aria-hidden="true"
                className="text-muted-foreground pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2"
            />
        </div>
    );
}
