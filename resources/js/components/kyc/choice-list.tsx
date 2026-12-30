import type { ReactNode } from 'react';
import { Check } from '@/components/icons';
import { cn } from '@/lib/utils';

/**
 * A choice on the KYC form as a list of round radio buttons (or tick boxes,
 * where several may be chosen): stacked on a phone, side by side in one box
 * from a tablet's width up (Project Owner, 2026-12-17: "the circle dot type of
 * selections"). Which document proves who someone is, and which country
 * issued it, are chosen alike.
 */
export function ChoiceList({
    kind,
    label,
    stacked = false,
    children,
    'data-test': dataTest = 'kyc-choices',
}: {
    kind: 'radio' | 'checkbox';
    label: string;
    /** One under another at every width: for a longer list. */
    stacked?: boolean;
    children: ReactNode;
    'data-test'?: string;
}) {
    return (
        <div
            role={kind === 'radio' ? 'radiogroup' : 'group'}
            aria-label={label}
            className={cn(
                'bg-card divide-border grid divide-y overflow-hidden rounded-xl border',
                !stacked &&
                    'sm:auto-cols-fr sm:grid-flow-col sm:divide-x sm:divide-y-0',
            )}
            data-test={dataTest}
        >
            {children}
        </div>
    );
}

/**
 * One row of a {@see ChoiceList}: the round button (a dot when chosen) or the
 * tick box, a name, and a line under it. The real input is inside, so the
 * keyboard and a screen reader treat it as any form's.
 */
export function ChoiceRow({
    kind,
    name,
    value,
    checked,
    disabled = false,
    onPick,
    title,
    description,
    leading,
    trailing,
    onClick,
    'data-test': dataTest,
}: {
    /** Any click on the row, chosen already or not: to reopen what it holds. */
    onClick?: () => void;
    kind: 'radio' | 'checkbox';
    name?: string;
    value: string;
    checked: boolean;
    disabled?: boolean;
    onPick: (on: boolean) => void;
    title: ReactNode;
    description?: ReactNode;
    /** Before the name: a flag. */
    leading?: ReactNode;
    /** After the name: a lock. */
    trailing?: ReactNode;
    'data-test'?: string;
}) {
    return (
        <label
            className={cn(
                'relative flex min-w-0 cursor-pointer items-start gap-3 px-4 py-3 transition-colors',
                'has-[:focus-visible]:ring-ring has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-inset',
                checked ? 'bg-brand-subtle/40' : 'hover:bg-accent/40',
                disabled && 'cursor-not-allowed opacity-60',
            )}
            onClick={onClick}
            data-test={dataTest}
        >
            <input
                type={kind}
                name={name}
                value={value}
                checked={checked}
                disabled={disabled}
                onChange={(event) => onPick(event.target.checked)}
                className="sr-only"
            />
            <span
                aria-hidden="true"
                className={cn(
                    'mt-0.5 grid size-[1.125rem] shrink-0 place-items-center border-2 transition-colors',
                    kind === 'radio' ? 'rounded-full' : 'rounded-[5px]',
                    checked
                        ? kind === 'radio'
                            ? 'border-brand'
                            : 'border-brand bg-brand text-brand-foreground'
                        : 'border-muted-foreground/50',
                )}
            >
                {kind === 'radio' ? (
                    <span
                        className={cn(
                            'bg-brand size-2 rounded-full transition-transform',
                            checked ? 'scale-100' : 'scale-0',
                        )}
                    />
                ) : (
                    checked && <Check className="size-3" strokeWidth={3} />
                )}
            </span>
            <span className="min-w-0 flex-1">
                <span className="flex items-center gap-1.5 text-sm font-medium">
                    {leading}
                    {title}
                    {trailing}
                </span>
                {description && (
                    <span className="text-muted-foreground block text-xs">
                        {description}
                    </span>
                )}
            </span>
        </label>
    );
}
