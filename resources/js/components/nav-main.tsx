import { Link } from '@inertiajs/react';
import { ChevronRight, Lock } from '@/components/icons';
import {
    createContext,
    useContext,
    useEffect,
    useRef,
    useState,
    useSyncExternalStore,
    type KeyboardEvent,
    type PointerEvent,
    type RefObject,
} from 'react';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import type {
    IsCurrentOrParentUrlFn,
    IsCurrentUrlFn,
} from '@/hooks/use-current-url';
import { useMenuUrl } from '@/hooks/use-pressed-entry';
import { useTranslation } from '@/hooks/use-translation';
import { titleCase } from '@/lib/title-case';
import { cn } from '@/lib/utils';
import type { NavBadge, NavBadgeTone, NavGroup, NavItem } from '@/types';
/**
 * Badge tones. The label always renders as text beside the colour, so a badge
 * still reads in greyscale and for a colour-blind user (§33.9).
 */
const badgeToneClasses: Record<NavBadgeTone, string> = {
    brand: 'bg-brand-subtle text-brand',
    info: 'bg-info-subtle text-info',
    danger: 'bg-danger-subtle text-danger',
    neutral: 'bg-muted text-muted-foreground',
};

/**
 * In the slide-out menu below `lg` (`ui/sidebar` stamps it `data-mobile`),
 * every row is 44px tall, a thumb's width, rather than the rail's 36 (mobile
 * redesign, 2026-12-15).
 */
const thumbRow = 'in-data-[mobile=true]:h-11';

/**
 * How a row moves (Project Owner, 2026-12-17: "make the sidebar smooth, do not
 * flicker"). It changes size with the rail, at the rail's own pace. Its colours
 * fade in only under the pointer: which page is current changes at once, on the
 * menu and the page together, since a fade there showed two menus half filled.
 */
// The rail's pace, as motion.css gives its frame.
const railPace = 'duration-[240ms]';

const rowMotion = cn(
    // Closing, a row narrows with the rail; opening, the rail uncovers it.
    'transition-[height,padding] group-data-[collapsible=icon]:transition-[width,height,padding]',
    'hover:not-data-[active=true]:transition-[height,padding,background-color,color]',
    // Also the row under the pointer when the rail is closed from the keyboard.
    'group-data-[collapsible=icon]:hover:not-data-[active=true]:transition-[width,height,padding,background-color,color]',
    railPace,
);

/** What only the open rail shows: gone before a row is too narrow for it. */
const fadesWithRail =
    'transition-opacity duration-[240ms] group-data-[collapsible=icon]:opacity-0 group-data-[collapsible=icon]:duration-100';

/** Cut clean, not to "Das…", while the rail closes over a name. */
const cutClean = 'truncate group-data-[collapsible=icon]:text-clip!';

/** A row's words. */
const labelClasses = cn(cutClean, fadesWithRail);

/**
 * One row of the rail. Icons sit a step quieter than their labels, so the eye
 * reads the words down the column and the icons only take over once the rail is
 * collapsed to them.
 */
// Names in the page's own text colour and medium weight, top level and
// nested alike: the search rows' former look, swapped with theirs (owner,
// 2026-12-26).
const itemClasses = cn(
    'text-foreground h-9 gap-2.5 rounded-lg px-2.5 font-medium',
    '[&>svg]:text-muted-foreground hover:[&>svg]:text-sidebar-accent-foreground',
    // 18px, where these outlines are as heavy as the names (`icons.ts`), and
    // still in the middle of the closed rail's 32px row.
    'group-data-[collapsible=icon]:p-[0.4375rem]! [&>svg]:size-4.5',
    rowMotion,
    thumbRow,
);

/**
 * The current row is a solid brand-coloured block with its own contrast label
 * colour, so it reads at a glance while scanning a long sidebar. The text is
 * bolder as well, so colour is not the only carrier of "current".
 */
/*
 * Every sidebar label, top level and nested, is shown with each word
 * capitalised ("Support Tickets"). Done in CSS, so the same lines read
 * normally where else they appear, and Bangla (which has no case) is untouched.
 */
const activeItemClasses = cn(
    'data-[active=true]:bg-nav-active data-[active=true]:text-nav-active-foreground data-[active=true]:[&>svg]:text-nav-active-foreground relative data-[active=true]:font-semibold',
    // Under the pointer, pressed, and while its section is open, where
    // `ui/sidebar` has a grey of its own that outranked the fill.
    'data-[active=true]:hover:bg-nav-active data-[active=true]:hover:text-nav-active-foreground data-[active=true]:hover:[&>svg]:text-nav-active-foreground',
    'data-[active=true]:active:bg-nav-active data-[active=true]:active:text-nav-active-foreground',
    'data-[active=true]:data-[state=open]:hover:bg-nav-active data-[active=true]:data-[state=open]:hover:text-nav-active-foreground',
);

/**
 * The pages of a section hang from their menu by lines, as replies hang from a
 * comment on YouTube (Project Owner, 2026-12-17): one runs down from the menu's
 * icon and a curve turns off it to each page, ending with the last. They replace
 * the pages' own icons, which only said the same thing again beside every name.
 *
 * Drawn by each page for itself, so a section opening inside another keeps the
 * outer line running past it. The space between rows is inside them, not between
 * them, so the line never breaks; the curve meets the middle of a 32px row, or
 * of the slide-out menu's 44px one.
 */
const branchClasses = cn(
    'mx-0 translate-x-0 gap-0 border-l-0 p-0',
    // It slides shut with the rail rather than vanishing as that begins.
    'group-data-[collapsible=icon]:flex',
);

/**
 * A section sliding open and shut. The little room at its sides and foot is for
 * a row's focus ring, which the slide would otherwise cut.
 *
 * It slides open only once the browser has taken over. A page drawn on the server
 * arrives with its section open already: sliding then, it was drawn shut and
 * snapped open on every page load.
 */
function useSlideClasses(): string {
    const takenOver = useSyncExternalStore(
        neverChanges,
        () => true,
        () => false,
    );

    return cn(
        'data-[state=closed]:animate-collapsible-up -mx-1 -mb-1 overflow-hidden px-1 pb-1',
        takenOver && 'data-[state=open]:animate-collapsible-down',
    );
}

const neverChanges = () => () => {};

export const branchItemClasses = cn(
    'relative pt-0.5 pl-4',
    'before:border-sidebar-line before:pointer-events-none before:absolute before:top-0 before:left-0 before:h-[1.125rem] before:w-3 before:rounded-bl-[0.625rem] before:border-b before:border-l',
    'in-data-[mobile=true]:before:h-6',
    'not-last:after:border-sidebar-line not-last:after:pointer-events-none not-last:after:absolute not-last:after:inset-y-0 not-last:after:left-0 not-last:after:border-l',
);

/**
 * Below `lg` the sidebar is a menu sliding out over the page. Choosing a page
 * closes it at once, so the page the person asked for is what they see next.
 */
function useCloseOnPick(): () => void {
    const { isMobile, setOpenMobile } = useSidebar();

    return () => {
        if (isMobile) {
            setOpenMobile(false);
        }
    };
}

/** A page shown but closed to this account: a lock, said in words too. */
export function NavLock() {
    const { t } = useTranslation();

    return (
        <Lock
            aria-label={t('nav.locked')}
            role="img"
            className={cn(
                'text-muted-foreground ml-auto size-3.5 shrink-0',
                fadesWithRail,
            )}
        />
    );
}

export function NavBadgePill({ badge }: { badge: NavBadge }) {
    return (
        <span
            className={cn(
                'text-2xs ml-auto shrink-0 rounded-full px-1.5 py-0.5 leading-none font-semibold tracking-wide uppercase',
                fadesWithRail,
                badgeToneClasses[badge.tone ?? 'neutral'],
            )}
        >
            {badge.label}
        </span>
    );
}

/**
 * A navigation entry with no children — one link, one row.
 */
function NavLink({
    item,
    isCurrentUrl,
}: {
    item: NavItem;
    isCurrentUrl: IsCurrentUrlFn;
}) {
    const isActive = item.isActive ?? isCurrentUrl(item.href);
    const closeOnPick = useCloseOnPick();

    return (
        <SidebarMenuItem>
            <SidebarMenuButton
                asChild
                className={cn(itemClasses, activeItemClasses)}
                isActive={isActive}
                tooltip={{ children: item.title }}
            >
                <Link
                    href={item.href}
                    prefetch
                    aria-current={isActive ? 'page' : undefined}
                    onClick={closeOnPick}
                >
                    {item.icon && <item.icon aria-hidden="true" />}
                    <span className={labelClasses}>
                        {titleCase(item.title)}
                    </span>
                    {item.badge && <NavBadgePill badge={item.badge} />}
                    {item.locked && <NavLock />}
                </Link>
            </SidebarMenuButton>
        </SidebarMenuItem>
    );
}

/**
 * How each section was left, for as long as the menu is there: a section inside
 * another is taken away with it, and is found again as it was.
 */
type SectionMemory = Map<string, { open: boolean; held: boolean }>;

const LeftSections = createContext<SectionMemory>(new Map());

/**
 * Whether a section is open. One holding the page open now starts open, and
 * opens when a page inside it is reached from anywhere else; it is never shut
 * for the person.
 */
function useSection(
    key: string,
    holding: boolean,
): [boolean, (open: boolean) => void] {
    const left = useContext(LeftSections);
    const [open, setOpen] = useState(() => {
        const last = left.get(key);

        return holding && !last?.held ? true : (last?.open ?? holding);
    });
    const [held, setHeld] = useState(holding);

    if (held !== holding) {
        setHeld(holding);

        if (holding) {
            setOpen(true);
        }
    }

    useEffect(() => {
        left.set(key, { open, held: holding });
    }, [left, key, open, holding]);

    return [open, setOpen];
}

/**
 * A navigation entry that owns children.
 *
 * Its row unfolds its pages below it. Collapsed to icons there is no room for
 * that, so they open beside the rail instead ({@link NavFlyout}). It is the same
 * row either way, so it moves with the rail instead of being drawn again, and a
 * section left open is open when the rail is.
 */
function NavBranch({
    item,
    isCurrentUrl,
    isCurrentOrParentUrl,
}: {
    item: NavItem;
    isCurrentUrl: IsCurrentUrlFn;
    isCurrentOrParentUrl: IsCurrentOrParentUrlFn;
}) {
    const children = item.items ?? [];
    const holdsCurrentPage =
        isCurrentOrParentUrl(item.href) ||
        children.some((child) => holdsPage(child, isCurrentUrl));
    const { state, isMobile } = useSidebar();
    const collapsed = state === 'collapsed' && !isMobile;
    const [open, setOpen] = useSection(item.title, holdsCurrentPage);
    const [flyoutOpen, setFlyoutOpen] = useState(false);
    const row = useRef<HTMLButtonElement>(null);
    const unfolded = open && !collapsed;
    const slideClasses = useSlideClasses();

    // Opened rail, closed pop-out: it would be back by itself the next time.
    if (!collapsed && flyoutOpen) {
        setFlyoutOpen(false);
    }

    /*
     * The pop-out opens on the press, as every menu does. A second press shuts it
     * before it reaches the row, so the click that follows must not open it again;
     * one with no press behind it, from a screen reader, opens it.
     */
    const openFlyoutByPress = (event: PointerEvent) => {
        if (collapsed && event.button === 0 && !event.ctrlKey) {
            event.preventDefault();
            setFlyoutOpen(true);
        }
    };

    const openFlyoutByKey = (event: KeyboardEvent) => {
        if (collapsed && ['Enter', ' ', 'ArrowDown'].includes(event.key)) {
            event.preventDefault();
            setFlyoutOpen(true);
        }
    };

    return (
        <Collapsible asChild open={unfolded}>
            <SidebarMenuItem>
                <SidebarMenuButton
                    ref={row}
                    className={cn(itemClasses, activeItemClasses)}
                    isActive={holdsCurrentPage}
                    tooltip={{ children: item.title }}
                    data-state={unfolded ? 'open' : 'closed'}
                    aria-haspopup={collapsed ? 'menu' : undefined}
                    aria-expanded={collapsed ? flyoutOpen : open}
                    onPointerDown={openFlyoutByPress}
                    onClick={(event) => {
                        if (!collapsed) {
                            setOpen(!open);
                        } else if (event.detail === 0) {
                            setFlyoutOpen(true);
                        }
                    }}
                    onKeyDown={openFlyoutByKey}
                >
                    {item.icon && <item.icon aria-hidden="true" />}
                    <span className={labelClasses}>
                        {titleCase(item.title)}
                    </span>
                    {item.badge && <NavBadgePill badge={item.badge} />}
                    {item.locked && <NavLock />}
                    <NavChevron
                        open={unfolded}
                        className={cn(fadesWithRail, item.badge && 'ml-1')}
                    />
                </SidebarMenuButton>

                <CollapsibleContent className={slideClasses}>
                    {/* The line starts under the middle of the menu's icon. */}
                    <SidebarMenuSub
                        className={cn(
                            branchClasses,
                            fadesWithRail,
                            'ml-[1.15625rem]',
                        )}
                    >
                        {children.map((child) =>
                            child.items && child.items.length > 0 ? (
                                <NavSubBranch
                                    key={child.title}
                                    parent={item.title}
                                    item={child}
                                    isCurrentUrl={isCurrentUrl}
                                />
                            ) : (
                                <NavSubLink
                                    key={child.title}
                                    item={child}
                                    isCurrentUrl={isCurrentUrl}
                                />
                            ),
                        )}
                    </SidebarMenuSub>
                </CollapsibleContent>

                {collapsed && (
                    <NavFlyout
                        item={item}
                        open={flyoutOpen}
                        onOpenChange={setFlyoutOpen}
                        row={row}
                        isCurrentUrl={isCurrentUrl}
                    />
                )}
            </SidebarMenuItem>
        </Collapsible>
    );
}

/** The arrow at the end of a section's row, turned down while it is open. */
export function NavChevron({
    open,
    className,
}: {
    open: boolean;
    className?: string;
}) {
    return (
        <ChevronRight
            aria-hidden="true"
            className={cn(
                'ml-auto size-4 shrink-0',
                className,
                // Turns at the pace its section unfolds (motion.css).
                'transition-[rotate,opacity] duration-[240ms]',
                open && 'rotate-90',
            )}
        />
    );
}

/** Whether an entry, or any entry beneath it, is the page open now. */
export function holdsPage(
    item: NavItem,
    isCurrentUrl: IsCurrentUrlFn,
): boolean {
    return (
        (item.isActive ?? isCurrentUrl(item.href)) ||
        (item.items ?? []).some((child) => holdsPage(child, isCurrentUrl))
    );
}

/** The same motion as a main row's, and a sub-row slides away with its section. */
const subRowMotion = cn(
    'group-data-[collapsible=icon]:flex',
    'hover:not-data-[active=true]:transition-colors hover:not-data-[active=true]:duration-200',
);

/*
 * A page inside a section is the same solid brand block as a top-level page,
 * and the main menu holding it stays filled too, so the rail always says both
 * which menu you are in and which page of it.
 */
const subButtonClasses = cn(
    'text-foreground data-[active=true]:bg-nav-active data-[active=true]:text-nav-active-foreground data-[active=true]:hover:bg-nav-active data-[active=true]:hover:text-nav-active-foreground data-[active=true]:active:bg-nav-active data-[active=true]:active:text-nav-active-foreground h-8 translate-x-0 rounded-lg px-2.5 font-medium data-[active=true]:font-semibold',
    subRowMotion,
    thumbRow,
);

/** A section that holds the page open now: a quieter cue than the page itself. */
const holdingClasses =
    'text-foreground font-semibold [&>svg]:text-brand hover:[&>svg]:text-brand';

/** One page inside a section. */
function NavSubLink({
    item,
    isCurrentUrl,
}: {
    item: NavItem;
    isCurrentUrl: IsCurrentUrlFn;
}) {
    const active = item.isActive ?? isCurrentUrl(item.href);
    const closeOnPick = useCloseOnPick();

    return (
        <SidebarMenuSubItem className={branchItemClasses}>
            <SidebarMenuSubButton
                asChild
                isActive={active}
                className={subButtonClasses}
            >
                <Link
                    href={item.href}
                    prefetch
                    aria-current={active ? 'page' : undefined}
                    onClick={closeOnPick}
                >
                    <span className={cutClean}>{titleCase(item.title)}</span>
                    {item.badge && <NavBadgePill badge={item.badge} />}
                    {item.locked && <NavLock />}
                </Link>
            </SidebarMenuSubButton>
        </SidebarMenuSubItem>
    );
}

/**
 * A section inside a section — Finance → Partner Finance → Payments. It opens
 * on its own, and starts open when the page open now is inside it.
 */
function NavSubBranch({
    parent,
    item,
    isCurrentUrl,
}: {
    parent: string;
    item: NavItem;
    isCurrentUrl: IsCurrentUrlFn;
}) {
    const holding = holdsPage(item, isCurrentUrl);
    const [open, setOpen] = useSection(`${parent}/${item.title}`, holding);
    const slideClasses = useSlideClasses();

    return (
        <Collapsible asChild open={open} onOpenChange={setOpen}>
            <SidebarMenuSubItem className={branchItemClasses}>
                <CollapsibleTrigger asChild>
                    <SidebarMenuSubButton
                        asChild
                        className={cn(
                            'text-foreground [&>svg]:text-muted-foreground hover:[&>svg]:text-sidebar-accent-foreground h-8 w-full translate-x-0 cursor-pointer rounded-lg px-2.5 font-medium',
                            subRowMotion,
                            thumbRow,
                            holding && holdingClasses,
                        )}
                    >
                        <button type="button">
                            <span className={cutClean}>
                                {titleCase(item.title)}
                            </span>
                            <NavChevron open={open} />
                        </button>
                    </SidebarMenuSubButton>
                </CollapsibleTrigger>
                <CollapsibleContent className={slideClasses}>
                    <SidebarMenuSub className={cn(branchClasses, 'ml-4')}>
                        {(item.items ?? []).map((child) => (
                            <NavSubLink
                                key={child.title}
                                item={child}
                                isCurrentUrl={isCurrentUrl}
                            />
                        ))}
                    </SidebarMenuSub>
                </CollapsibleContent>
            </SidebarMenuSubItem>
        </Collapsible>
    );
}

/**
 * A section while the rail is collapsed to icons: its icon opens a menu beside
 * the rail with every page under it, nested sections as labelled groups. The
 * icon is lit while the page open now is one of them, so the rail still says
 * where you are.
 */
function NavFlyout({
    item,
    open,
    onOpenChange,
    row,
    isCurrentUrl,
}: {
    item: NavItem;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The section's own row, which opens it and takes the focus back. */
    row: RefObject<HTMLButtonElement | null>;
    isCurrentUrl: IsCurrentUrlFn;
}) {
    const page = (child: NavItem) => {
        const active = child.isActive ?? isCurrentUrl(child.href);

        return (
            <div
                key={child.title}
                // A touch screen's menu rows are 40px tall (`app.css`).
                className={cn(
                    branchItemClasses,
                    'pointer-coarse:before:h-[1.375rem]',
                )}
            >
                <DropdownMenuItem
                    asChild
                    className={cn(
                        'h-8 cursor-pointer px-2.5 font-medium',
                        active &&
                            'bg-nav-active text-nav-active-foreground focus:bg-nav-active focus:text-nav-active-foreground focus-visible:ring-nav-active-foreground/80 font-semibold focus-visible:ring-2 focus-visible:ring-inset',
                    )}
                >
                    <Link
                        href={child.href}
                        prefetch
                        aria-current={active ? 'page' : undefined}
                    >
                        <span>{titleCase(child.title)}</span>
                    </Link>
                </DropdownMenuItem>
            </div>
        );
    };

    return (
        <DropdownMenu open={open} onOpenChange={onOpenChange}>
            {/* Only where it opens from: the row itself is what is pressed. */}
            <DropdownMenuTrigger asChild>
                <span
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0"
                />
            </DropdownMenuTrigger>
            <DropdownMenuContent
                side="right"
                align="start"
                sideOffset={8}
                aria-label={titleCase(item.title)}
                aria-labelledby={undefined}
                className="max-h-[80vh] min-w-56 overflow-y-auto"
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    row.current?.focus({ preventScroll: true });
                }}
            >
                <DropdownMenuLabel>{titleCase(item.title)}</DropdownMenuLabel>
                <div className="ml-4">
                    {(item.items ?? []).map((child) =>
                        child.items && child.items.length > 0 ? (
                            <DropdownMenuGroup
                                key={child.title}
                                className={branchItemClasses}
                            >
                                <DropdownMenuLabel className="text-muted-foreground flex h-8 items-center px-2.5 text-xs font-semibold">
                                    {titleCase(child.title)}
                                </DropdownMenuLabel>
                                <div className="ml-4">
                                    {child.items.map(page)}
                                </div>
                            </DropdownMenuGroup>
                        ) : (
                            page(child)
                        ),
                    )}
                </div>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * The rows are as wide as the open rail whatever else happens: a scroll bar
 * appearing when a section opens lies over the rail's edge instead of pushing
 * them in, and they are uncovered as the rail opens instead of stretching.
 */
export const railWidth =
    'not-in-data-[mobile=true]:min-w-(--sidebar-width) group-data-[collapsible=icon]:min-w-0!';

/**
 * Sectioned sidebar navigation (§33.2).
 *
 * Sections are what make a long sidebar scannable: someone hunting for the KYC
 * queue looks for "Administration" and reads four entries, instead of reading
 * twenty. An empty group renders nothing at all rather than a heading with no
 * rows under it — the permission gate upstream decides what a person may see,
 * and a bare label would advertise a section they cannot reach.
 */
export function NavMain({ groups }: { groups: NavGroup[] }) {
    const { isCurrentUrl, isCurrentOrParentUrl } = useMenuUrl();
    const [left] = useState<SectionMemory>(() => new Map());

    return (
        <LeftSections value={left}>
            {groups
                .filter((group) => group.items.length > 0)
                .map((group) => (
                    <SidebarGroup
                        key={group.label}
                        className={cn(
                            'px-3 py-0 transition-[padding] group-data-[collapsible=icon]:px-2',
                            railPace,
                            railWidth,
                        )}
                    >
                        {/* A group without a label (the sidebar's foot) shows none. */}
                        {group.label !== '' && (
                            <SidebarGroupLabel className="text-muted-foreground h-7 px-2.5 text-xs font-semibold">
                                {titleCase(group.label)}
                            </SidebarGroupLabel>
                        )}

                        <SidebarMenu className="gap-0.5">
                            {group.items.map((item) =>
                                item.items && item.items.length > 0 ? (
                                    <NavBranch
                                        key={item.title}
                                        item={item}
                                        isCurrentUrl={isCurrentUrl}
                                        isCurrentOrParentUrl={
                                            isCurrentOrParentUrl
                                        }
                                    />
                                ) : (
                                    <NavLink
                                        key={item.title}
                                        item={item}
                                        isCurrentUrl={isCurrentUrl}
                                    />
                                ),
                            )}
                        </SidebarMenu>
                    </SidebarGroup>
                ))}
        </LeftSections>
    );
}
