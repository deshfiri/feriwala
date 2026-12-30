import { useCallback, useRef, useState } from 'react';
import type { ComponentProps } from 'react';
import { ChevronDown } from '@/components/icons';
import CountryFlag from '@/components/country-flag';
import CountryList from '@/components/forms/country-list';
import type { CountryOption } from '@/components/forms/country-list';
import { cn } from '@/lib/utils';

/** A country, chosen by its flag and name. Posts its code under `name`. */
export default function CountryPicker({
    name,
    value,
    options,
    label,
    onChange,
    className,
    ...props
}: {
    name?: string;
    value: string;
    options: CountryOption[];
    /** What is being chosen, for a screen reader. */
    label: string;
    onChange: (value: string) => void;
} & Omit<
    ComponentProps<'button'>,
    'name' | 'value' | 'onChange' | 'type' | 'onClick'
>) {
    const box = useRef<HTMLDivElement>(null);
    const button = useRef<HTMLButtonElement>(null);
    const [open, setOpen] = useState(false);
    const close = useCallback(() => setOpen(false), []);
    const chosen = options.find((option) => option.value === value);

    return (
        <div ref={box} className="relative">
            {name && <input type="hidden" name={name} value={value} />}
            <button
                {...props}
                ref={button}
                type="button"
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-label={`${label}: ${chosen?.label ?? ''}`}
                onClick={() => setOpen((was) => !was)}
                className={cn(
                    'border-input flex h-9 w-full min-w-0 items-center gap-2 rounded-lg border bg-transparent px-3 text-base shadow-xs transition-[color,box-shadow] outline-none max-sm:h-10 md:text-sm',
                    'focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px]',
                    'disabled:cursor-not-allowed disabled:opacity-50',
                    'aria-invalid:border-destructive aria-invalid:ring-destructive/20',
                    className,
                )}
            >
                {chosen && <CountryFlag country={chosen.value} />}
                <span className="min-w-0 flex-1 truncate text-start">
                    {chosen?.label}
                </span>
                <ChevronDown
                    className="text-muted-foreground size-4 shrink-0"
                    aria-hidden="true"
                />
            </button>

            {open && (
                <CountryList
                    box={box}
                    options={options}
                    value={value}
                    label={label}
                    onClose={close}
                    onSelect={(choice) => {
                        onChange(choice);
                        setOpen(false);
                        button.current?.focus();
                    }}
                />
            )}
        </div>
    );
}
