import { useCallback, useRef, type ReactElement, ReactNode } from 'react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

/**
 * The look every control in the top bar shares: no border or shadow of its
 * own, a soft fill on hover and while its menu is open.
 *
 * Below `lg` it is an app bar's control (mobile redesign, 2026-12-15): a round
 * 40px touch target, its icon at 20px in the bar's one ink, so the few
 * controls a phone's bar keeps read as one set. A touch screen has no hover,
 * so there the fill shows while a finger is on the control and while its menu
 * is open — read from `aria-expanded`, because a menu trigger that also
 * carries a hint takes the hint's `data-state`. From `lg`, the computer's bar
 * as it was redesigned the same day: 36px, rounded corners, a quieter ink.
 */
export const headerControl = cn(
    'text-foreground/80 hover:bg-muted hover:text-foreground data-[state=open]:bg-muted data-[state=open]:text-foreground h-10 rounded-full transition-colors',
    'max-lg:active:bg-muted max-lg:aria-expanded:bg-muted max-lg:aria-expanded:text-foreground',
    'lg:text-muted-foreground lg:h-9 lg:rounded-lg',
);

/** A square control holding only an icon. */
export const headerIconControl = cn(headerControl, 'size-10 px-0 lg:size-9');

/** The icon inside a bar control: 20px below `lg`, 16px from it. */
export const headerIcon = 'size-5 lg:size-4';

/**
 * A count on a bar control (cart lines, unread notifications): brand-filled,
 * over the icon's top-right corner, and ringed in the bar's own colour so it
 * stands clear of the icon it overlaps. From `lg`, at the control's corner,
 * as on the computer's bar. In dark mode the fill is the base accent rather
 * than the lifted one, so its white figures read as well as they do in light
 * (polish, 2026-12-15).
 */
export const headerBadge =
    'bg-brand text-brand-foreground ring-sidebar text-2xs absolute top-1 right-1 flex h-4 min-w-4 items-center justify-center rounded-full px-1 leading-none font-semibold tabular-nums ring-2 lg:-top-0.5 lg:-right-0.5 dark:bg-(--brand-base)';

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
 *
 * The frame belongs to the rail, so it is drawn from `lg` only, where the rail
 * is; below it the menu slides out over the page and the page runs plain and
 * full width under the bar, which a hairline along its foot keeps apart from
 * the page (mobile redesign, 2026-12-15). The bar keeps its 56px for its
 * controls and grows by the device's safe area above them, so on a phone that
 * runs Banij from its home screen the bar's colour runs up under the status
 * bar and the controls stay clear of it.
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
                'bg-sidebar text-foreground sticky top-0 z-40 flex h-[calc(var(--header-height)+var(--safe-top))] w-full shrink-0 items-center gap-2 pt-(--safe-top)',
                /*
                 * The hairline is drawn inside the bar rather than as a
                 * border, so its 56px stay whole and the controls centre on
                 * a whole pixel, crisp on a phone's screen.
                 */
                'max-lg:shadow-[inset_0_-1px_0_var(--border)]',
                className,
            )}
        >
            {children}

            {frame && (
                <div
                    aria-hidden="true"
                    className={cn(
                        'pointer-events-none absolute top-full right-0 left-0 hidden h-4 transition-[left] duration-200 ease-linear lg:flex',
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

/**
 * A thin upright rule between the bar's groups of controls, on a computer's
 * bar only: below `lg` the few controls left read as one set without it. It
 * stands a little further off than the controls stand from each other, so
 * the account reads as its own group.
 */
export function HeaderDivider() {
    return (
        <span
            aria-hidden="true"
            className="bg-border mx-1.5 hidden h-6 w-px shrink-0 lg:block"
        />
    );
}

/**
 * A bar menu's way back to its button when it closes: focus returns without
 * scrolling the page. Left to the menu, it returns with a plain `focus()`, and
 * the page's top scroll padding (so a jump lands below the bar) has the browser
 * scroll up to "reveal" a button that is already in view: closing a menu sent
 * the page back towards its top (found 2026-12-17). Where the person moved on
 * to something else — tapped a field outside — focus stays there.
 *
 *     const { trigger, onCloseAutoFocus } = useBarMenuFocus<HTMLButtonElement>();
 *     <DropdownMenuTrigger asChild><Button ref={trigger} …/></DropdownMenuTrigger>
 *     <DropdownMenuContent onCloseAutoFocus={onCloseAutoFocus} …>
 */
export function useBarMenuFocus<T extends HTMLElement>() {
    const trigger = useRef<T>(null);

    const onCloseAutoFocus = useCallback((event: Event) => {
        event.preventDefault();

        const now = document.activeElement;

        if (
            now === null ||
            now === document.body ||
            now.closest('[role="menu"]') !== null
        ) {
            trigger.current?.focus({ preventScroll: true });
        }
    }, []);

    return { trigger, onCloseAutoFocus };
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
