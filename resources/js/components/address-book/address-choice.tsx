import type { ReactNode } from 'react';
import { Check } from '@/components/icons';
import { cn } from '@/lib/utils';

/** A saved address as a screen offers it: who it is for and where it is. */
export type AddressCard = {
    id: string;
    is_default: boolean;
    contact_name: string;
    contact_mobile: string;
    line: string;
    place: string;
    has_postcode: boolean;
    /** False for one saved before areas: no delivery charge can be worked out for it. */
    has_area?: boolean;
};

/**
 * One saved address to choose, as a card: the person, their number, and where
 * it is. A real radio underneath, so the keyboard and screen readers work as
 * they do for any radio.
 *
 * `children` is what the screen adds below: a pill, or in words why the
 * address cannot be used.
 */
export default function AddressChoice({
    address,
    name = 'address',
    selected,
    usable = true,
    disabled = false,
    onSelect,
    children,
    ...rest
}: {
    address: AddressCard;
    /** The radio group's name. */
    name?: string;
    selected: boolean;
    /** False for an address this screen cannot use; it is shown, greyed out. */
    usable?: boolean;
    disabled?: boolean;
    onSelect: () => void;
    children?: ReactNode;
    /** Test hooks and other data attributes, passed to the card. */
    [data: `data-${string}`]: string | undefined;
}) {
    return (
        <label
            {...rest}
            className={cn(
                'relative flex flex-col gap-1 rounded-xl border p-4 text-sm transition-colors',
                'has-[:focus-visible]:ring-ring/50 has-[:focus-visible]:ring-[3px]',
                usable ? 'cursor-pointer' : 'cursor-not-allowed opacity-60',
                selected
                    ? 'border-brand bg-brand-subtle ring-brand/20 ring-2'
                    : 'border-border',
                usable && !selected && 'hover:bg-muted/60',
            )}
        >
            <input
                type="radio"
                name={name}
                value={address.id}
                checked={selected}
                disabled={disabled || !usable}
                onChange={onSelect}
                className="sr-only"
            />
            <span className="flex items-start justify-between gap-2">
                <span className="min-w-0 font-semibold">
                    {address.contact_name}
                </span>
                <span
                    aria-hidden="true"
                    className={cn(
                        'flex size-5 shrink-0 items-center justify-center rounded-full border',
                        selected
                            ? 'border-brand bg-brand text-brand-foreground'
                            : 'border-input',
                    )}
                >
                    {selected && <Check className="size-3.5" />}
                </span>
            </span>
            <span className="text-muted-foreground tabular-nums">
                {address.contact_mobile}
            </span>
            <span className="leading-snug break-words">{address.line}</span>
            <span className="text-muted-foreground leading-snug">
                {address.place}
            </span>
            {children}
        </label>
    );
}
