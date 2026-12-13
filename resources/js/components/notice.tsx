import {
    CircleAlert,
    CircleCheck,
    Info,
    TriangleAlert,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export type NoticeTone = 'info' | 'success' | 'warning' | 'danger' | 'neutral';

/**
 * Each tone as Banij draws it: a card with a whisper of the tone's colour, and
 * the tone's icon on a tile the way a dashboard figure carries its own. Plain
 * information takes the Banij orange; done, take care and gone wrong keep the
 * colours everyone reads them by.
 */
const tones: Record<
    NoticeTone,
    { icon: LucideIcon; surface: string; tile: string }
> = {
    info: {
        icon: Info,
        surface: 'border-brand/20 bg-brand-subtle/50',
        tile: 'bg-brand-subtle text-brand ring-brand/15',
    },
    success: {
        icon: CircleCheck,
        surface: 'border-success/25 bg-success-subtle/50',
        tile: 'bg-success-subtle text-success ring-success/15',
    },
    warning: {
        icon: TriangleAlert,
        surface: 'border-warning/30 bg-warning-subtle/50',
        tile: 'bg-warning-subtle text-warning ring-warning/20',
    },
    danger: {
        icon: CircleAlert,
        surface: 'border-danger/25 bg-danger-subtle/50',
        tile: 'bg-danger-subtle text-danger ring-danger/15',
    },
    neutral: {
        icon: Info,
        surface: 'bg-card',
        tile: 'bg-muted text-muted-foreground ring-border',
    },
};

/**
 * Something the reader has to know before they carry on (§33.9, §33.10).
 *
 * A shortfall, a payment waiting on reconciliation, a round that was sent back.
 * Stated in words with a title, and marked by its tone's icon and colour, so
 * the meaning never rests on colour alone.
 *
 * `inset` is for a notice sitting inside a card: a little tighter, with the
 * smaller corner a nested box should have. One on the page canvas matches the
 * cards around it.
 *
 * `role` defaults to `status`, which is announced without interrupting. Pass
 * `alert` only for something that has just gone wrong because of what the
 * reader did.
 */
export default function Notice({
    tone = 'info',
    title,
    children,
    action,
    icon,
    inset = false,
    role = 'status',
    className,
    ...rest
}: {
    tone?: NoticeTone;
    title?: ReactNode;
    children?: ReactNode;
    /** Buttons or links that resolve what the notice describes. */
    action?: ReactNode;
    /** In place of the tone's own icon, when a more particular one says it better. */
    icon?: LucideIcon;
    inset?: boolean;
    role?: 'status' | 'alert' | 'note';
    className?: string;
    /** Test hooks and other data attributes, passed to the box. */
    [data: `data-${string}`]: string | undefined;
}) {
    const look = tones[tone];
    const Icon = icon ?? look.icon;

    return (
        <div
            {...rest}
            role={role}
            className={cn(
                'flex items-start gap-3 border shadow-xs',
                inset ? 'rounded-lg p-3' : 'rounded-xl p-4',
                look.surface,
                className,
            )}
        >
            <span
                aria-hidden="true"
                className={cn(
                    'flex shrink-0 items-center justify-center rounded-lg ring-1',
                    inset ? 'size-7' : 'size-8',
                    look.tile,
                )}
            >
                <Icon className={inset ? 'size-3.5' : 'size-4'} />
            </span>

            <div
                className={cn(
                    'min-w-0 flex-1 text-sm',
                    // Line the first line of words up with the middle of the tile.
                    inset ? 'pt-0.5' : 'pt-1',
                )}
            >
                {title && (
                    <p className="text-foreground leading-6 font-semibold">
                        {title}
                    </p>
                )}

                {children && (
                    <div
                        className={cn(
                            'text-muted-foreground space-y-1 leading-6 text-pretty',
                            title && 'mt-0.5',
                        )}
                    >
                        {children}
                    </div>
                )}

                {action && (
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                        {action}
                    </div>
                )}
            </div>
        </div>
    );
}
