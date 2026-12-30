import type { ReactNode } from 'react';
import { Check } from '@/components/icons';
import { cn } from '@/lib/utils';

/**
 * One numbered step inside a courier's card: a circle that turns green with a
 * tick once the step is done, a title, one line saying where it stands, an
 * action on the right, and whatever the step needs underneath.
 */
export default function CourierStep({
    number,
    done,
    title,
    status,
    action,
    children,
}: {
    number: number;
    done: boolean;
    title: string;
    status: ReactNode;
    action?: ReactNode;
    children?: ReactNode;
}) {
    return (
        <li className="flex gap-3 p-4 sm:gap-4 sm:p-5">
            <span
                aria-hidden="true"
                className={cn(
                    'flex size-8 shrink-0 items-center justify-center rounded-full border text-sm font-semibold',
                    done
                        ? 'border-success bg-success text-white'
                        : 'border-border bg-background text-muted-foreground',
                )}
            >
                {done ? <Check className="size-4" strokeWidth={3} /> : number}
            </span>

            <div className="min-w-0 flex-1 space-y-4">
                <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                    <div className="min-w-0 space-y-0.5">
                        <h3 className="text-sm leading-8 font-semibold">
                            {title}
                        </h3>
                        <p className="text-muted-foreground text-sm">
                            {status}
                        </p>
                    </div>
                    {action && <div className="shrink-0">{action}</div>}
                </div>

                {children}
            </div>
        </li>
    );
}
