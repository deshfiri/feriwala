import type { LucideIcon } from '@/components/icons';
import { cn } from '@/lib/utils';
import { statusToneClasses, type StatusTone } from '@/lib/status';

/**
 * A status tag: a dot in the tone's colour and the label, on a soft rounded tag
 * that matches the rest of the UI.
 *
 * The label is required on purpose. A bare coloured dot forces the reader to
 * remember what each colour means, and fails outright for a colour-blind user
 * (§33.9). If space is genuinely too tight for a label, that is a signal the
 * column is wrong, not that the label should go.
 */
export default function StatusPill({
    tone,
    label,
    icon,
    className,
}: {
    tone: StatusTone;
    label: string;
    icon?: LucideIcon;
    className?: string;
}) {
    const Icon = icon;

    return (
        <span
            className={cn(
                'inline-flex w-fit items-center gap-1.5 rounded-md border px-2 py-0.5',
                'text-xs font-medium whitespace-nowrap',
                statusToneClasses[tone],
                className,
            )}
        >
            {/*
             * A dot in the tone's own colour; the label is what carries the
             * meaning, so colour is never the only signal (§33.9). A caller
             * that passes its own icon keeps it.
             */}
            {Icon ? (
                <Icon aria-hidden="true" className="size-3 shrink-0" />
            ) : (
                <span
                    aria-hidden="true"
                    className="size-1.5 shrink-0 rounded-full bg-current"
                />
            )}
            {label}
        </span>
    );
}
