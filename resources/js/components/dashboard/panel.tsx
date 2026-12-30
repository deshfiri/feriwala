import type { ReactNode } from 'react';
import { TitleWithInfo } from '@/components/info-tip';
import { cn } from '@/lib/utils';

/**
 * A titled block on the dashboard.
 *
 * Deliberately thin. `ui/card` is the vendored shadcn primitive and stays that
 * way; this is the one place the dashboard's own spacing and heading rhythm are
 * decided, so twelve panels cannot each invent their own. It shares its surface,
 * corner and heading size with `SectionCard`, so the dashboard and the screens
 * behind it read as one product.
 *
 * The heading is a real `h2`. A dashboard is a page of sections, and someone
 * navigating it by headings should be able to jump between them.
 *
 * On a phone its edges are 16px, like every card's there, and it can never be
 * stretched wider than its grid cell by what is inside it — a long name, a
 * row of chips — which is what used to push dashboard sections off a phone's
 * screen (mobile redesign, 2026-12-15). An action that does not fit beside
 * the title goes under it.
 */
export default function Panel({
    title,
    description,
    info,
    action,
    children,
    className,
    contentClassName,
}: {
    title: string;
    description?: string;
    /** How these figures are worked out, shown on hover, focus or tap. */
    info?: string;
    action?: ReactNode;
    children: ReactNode;
    className?: string;
    contentClassName?: string;
}) {
    return (
        <section
            className={cn(
                'bg-card text-card-foreground flex min-w-0 flex-col rounded-xl border shadow-sm',
                className,
            )}
        >
            <header
                className={cn(
                    'flex flex-wrap justify-between gap-3 px-4 pt-4 sm:px-5 sm:pt-5',
                    description ? 'items-start' : 'items-center',
                )}
            >
                <div className="min-w-0 space-y-1">
                    <TitleWithInfo info={info} className="leading-6">
                        <h2
                            className={cn(
                                'text-base leading-6 font-semibold tracking-tight',
                                info && 'inline',
                            )}
                        >
                            {title}
                        </h2>
                    </TitleWithInfo>
                    {description && (
                        <p className="text-muted-foreground text-sm">
                            {description}
                        </p>
                    )}
                </div>

                {action && <div className="shrink-0">{action}</div>}
            </header>

            <div
                className={cn(
                    'flex-1 px-(--panel-edge) pt-4 pb-(--panel-edge) [--panel-edge:1rem] sm:[--panel-edge:1.25rem]',
                    contentClassName,
                )}
            >
                {children}
            </div>
        </section>
    );
}
