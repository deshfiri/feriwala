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
 *
 * It never gives up its width: in a crowded bar the icons were squeezed until
 * they all but touched (2026-12-27). The account's name gives way instead.
 */
export const headerControl = cn(
    'text-foreground/80 hover:bg-muted hover:text-foreground data-[state=open]:bg-muted data-[state=open]:text-foreground h-10 shrink-0 rounded-full transition-colors',
    'max-lg:active:bg-muted max-lg:aria-expanded:bg-muted max-lg:aria-expanded:text-foreground',
    'lg:text-muted-foreground lg:h-9 lg:rounded-lg',
);

/** A square control holding only an icon. */
export const headerIconControl = cn(headerControl, 'size-10 px-0 lg:size-9');

/**
 * Every icon in the bar: 20px below `lg`, and from it 18px, the size of the
 * rail's own icons (the owner, 2026-12-30: 16px "looks small", 20px one step too
 * large, "make the size consistent"). Only the chevrons are smaller.
 */
export const headerIcon = 'size-5 lg:size-4.5';

/**
 * A count on a bar control (cart lines, unread notifications): white with the
 * brand's figures on the brand-coloured bar (2026-12-24), over the icon's
 * top-right corner, and ringed in the bar's own colour so it stands clear of
 * the icon it overlaps. From `lg`, at the control's corner, as on the
 * computer's bar. The same in light and dark, as the bar is.
 */
export const headerBadge =
    'bg-white text-(--brand-base) ring-(--brand-base) text-2xs absolute top-1 right-1 flex h-4 min-w-4 items-center justify-center rounded-full px-1 leading-none font-semibold tabular-nums ring-2 lg:-top-0.5 lg:-right-0.5';

/**
 * The top bar (§33.2; redesigned 2026-12-15 to the owner's reference, "this
 * kind of design, from the corners"; in Banij's colour since 2026-12-24, the
 * owner's pick from the header demo: "make the full thing banij color and
 * logo colour white", `.banij-bar` in app.css).
 *
 * The brand, across the whole top of the screen. Beneath it the rail and the
 * page are one sheet, its top corners rounded at both edges of the screen
 * ("the left side ending design will be like the right side"), the bar's
 * colour showing outside each curve. With `frame`, those corners hang from
 * this bar rather than from the sheet, so they stay exactly where they are
 * while the page scrolls beneath ("when we are scrolling it becoming like
 * before").
 *
 * The corners are drawn from `lg` only, where the rail is; below it the menu
 * slides out over the page and the page runs plain and full width under the
 * bar (mobile redesign, 2026-12-15). The bar is 56px there and 50px from
 * `lg` (2026-12-27), and grows by the device's safe area above its controls,
 * so on a phone that runs Banij from its home screen the bar's colour runs up
 * under the status bar and the controls stay clear of it.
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
                'banij-bar sticky top-0 z-40 flex h-[calc(var(--header-height)+var(--safe-top))] w-full shrink-0 items-center gap-2 pt-(--safe-top)',
                className,
            )}
        >
            {children}

            {frame && (
                <div
                    aria-hidden="true"
                    className={cn(
                        'pointer-events-none absolute top-full right-0 left-0 hidden h-4 transition-[left] duration-[240ms] lg:flex',
                        frameClassName,
                    )}
                >
                    {/*
                     * The top-left corner, at the screen's edge over the rail:
                     * the bar's colour outside the curve. It is a rounded
                     * box's shadow, clipped to the corner, so the browser
                     * smooths the curve as it does any rounded corner (a
                     * gradient's hard edge drew it jagged, 2026-12-24).
                     * Inside it nothing is drawn, so whatever shows there
                     * shows with its corner rounded.
                     */}
                    <span className="relative size-4 shrink-0 overflow-hidden">
                        <span className="absolute inset-0 rounded-tl-2xl shadow-[0_0_0_1rem_var(--brand-base)]" />
                    </span>
                    <span className="flex-1" />
                    {/* The top-right corner, the same at the other edge. */}
                    <span className="relative size-4 shrink-0 overflow-hidden">
                        <span className="absolute inset-0 rounded-tr-2xl shadow-[0_0_0_1rem_var(--brand-base)]" />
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
 * to something else — tapped a field outside, or opened another of the bar's
 * menus — focus stays there.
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
        const menu = now?.closest('[role="menu"]') ?? null;

        // Focus still in the menu going away comes back; focus in another
        // bar menu, opened by the same press that closed this one, stays
        // there. Taking it back shut the new menu at once and flashed this
        // button's hint (2026-12-24: one press from menu to menu).
        if (
            now === null ||
            now === document.body ||
            (menu !== null && menu.getAttribute('data-state') !== 'open')
        ) {
            trigger.current?.focus({ preventScroll: true });
        }
    }, []);

    return { trigger, onCloseAutoFocus };
}

/**
 * How the bar's menus open: without the glass sheet a menu otherwise lays over
 * the whole page (motion.css), the bar included. With the sheet, a press on
 * another control in the bar while a menu was open only closed that menu, and
 * a second press was needed (the owner, 2026-12-24: "when I open one of this
 * when click to another option in the header its not properly working").
 * Without it, one press closes the open menu and opens the next, or opens the
 * wallet pill, as a menu bar does.
 *
 *     <DropdownMenu {...barMenu}>
 */
export const barMenu = { modal: false } as const;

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
