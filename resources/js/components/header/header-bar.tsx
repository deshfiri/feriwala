import { useEffect, useState } from 'react';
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

/** Whether the page has scrolled under the top bar. */
export function useScrolled(offset = 4): boolean {
    const [scrolled, setScrolled] = useState(false);

    useEffect(() => {
        const update = () => setScrolled(window.scrollY > offset);

        update();
        window.addEventListener('scroll', update, { passive: true });

        return () => window.removeEventListener('scroll', update);
    }, [offset]);

    return scrolled;
}

/**
 * The top bar (§33.2; redesigned 2026-12-15 to the owner's reference: "this
 * kind of design, from the corners", all in white — "do not make other
 * colors").
 *
 * White, and one frame with the rail beside the page; the page, white too, is
 * outlined by a fine rule with its top-left corner rounded where it meets that
 * frame. Once the page scrolls under the bar, a fine rule appears beneath the
 * bar, so the two never run together.
 */
export function HeaderBar({
    className,
    children,
}: {
    className?: string;
    children: ReactNode;
}) {
    const scrolled = useScrolled();

    return (
        <header
            data-scrolled={scrolled}
            className={cn(
                'bg-sidebar text-foreground sticky top-0 z-40 flex h-(--header-height) w-full shrink-0 items-center gap-2 border-b border-transparent transition-colors duration-200',
                'data-[scrolled=true]:border-border',
                className,
            )}
        >
            {children}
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
