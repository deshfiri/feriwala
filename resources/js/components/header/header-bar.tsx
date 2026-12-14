import type { ReactElement, ReactNode } from 'react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

/**
 * The look every control in the top bar shares (redesigned 2026-12-15): the
 * same 36px height and rounded corners, no border or shadow of its own, a soft
 * fill on hover and while its menu is open.
 */
export const headerControl =
    'text-muted-foreground hover:bg-muted hover:text-foreground data-[state=open]:bg-muted data-[state=open]:text-foreground h-9 rounded-lg transition-colors';

/** A square control holding only an icon. */
export const headerIconControl = cn(headerControl, 'size-9 px-0');

/**
 * The top bar (§33.2; redesigned 2026-12-15 to the owner's reference: "this
 * kind of design, from the corners", all in white — "do not make other
 * colors").
 *
 * White, and one frame with the rail beside the page; the page, white too, is
 * outlined by a fine rule with its top corners rounded where it meets that
 * frame. With `frame`, those corners and the rule between them hang from this
 * bar rather than from the page, so they stay exactly where they are while the
 * page scrolls beneath ("when we are scrolling it becoming like before").
 * `frameClassName` places them where the page starts, beside the rail.
 */
export function HeaderBar({
    className,
    frame = false,
    frameClassName,
    children,
}: {
    className?: string;
    frame?: boolean;
    frameClassName?: string;
    children: ReactNode;
}) {
    return (
        <header
            className={cn(
                'bg-sidebar text-foreground sticky top-0 z-40 flex h-(--header-height) w-full shrink-0 items-center gap-2',
                className,
            )}
        >
            {children}

            {frame && (
                <div
                    aria-hidden="true"
                    className={cn(
                        'pointer-events-none absolute top-full right-0 left-0 hidden h-4 transition-[left] duration-200 ease-linear md:flex',
                        frameClassName,
                    )}
                >
                    {/*
                     * The top-left corner: the frame's white outside the curve
                     * and the curve's rule. Inside the curve nothing is drawn,
                     * so whatever the page shows there — a banner, a coloured
                     * card — shows, with its corner rounded.
                     */}
                    <span className="relative size-4 shrink-0 bg-[radial-gradient(circle_at_100%_100%,transparent_1rem,var(--sidebar)_calc(1rem+0.5px))]">
                        <span className="absolute inset-0 rounded-tl-2xl border-t border-l" />
                    </span>
                    {/* The rule along the page's top. */}
                    <span className="h-px flex-1 border-t" />
                    {/* The top-right corner, curving into the screen's edge, drawn the same way. */}
                    <span className="relative size-4 shrink-0 bg-[radial-gradient(circle_at_0%_100%,transparent_1rem,var(--sidebar)_calc(1rem+0.5px))]">
                        <span className="absolute inset-0 rounded-tr-2xl border-t border-r" />
                    </span>
                </div>
            )}
        </header>
    );
}

/** A thin upright rule between the bar's groups of controls. */
export function HeaderDivider() {
    return (
        <span
            aria-hidden="true"
            className="bg-border mx-1 hidden h-6 w-px shrink-0 md:block"
        />
    );
}

/** The name of an icon control, shown on hover and focus. */
export function HeaderHint({
    label,
    children,
}: {
    label: string;
    children: ReactElement;
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>{children}</TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
