import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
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
    DropdownMenuSeparator,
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
import {
    useCurrentUrl,
    type IsCurrentOrParentUrlFn,
    type IsCurrentUrlFn,
} from '@/hooks/use-current-url';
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
 * One row of the rail. Icons sit a step quieter than their labels, so the eye
 * reads the words down the column and the icons only take over once the rail is
 * collapsed to them.
 */
const itemClasses = cn(
    'text-sidebar-foreground h-9 gap-2.5 rounded-lg px-2.5 font-medium transition-colors',
    '[&>svg]:text-muted-foreground hover:[&>svg]:text-sidebar-accent-foreground',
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
    'data-[active=true]:bg-nav-active data-[active=true]:text-nav-active-foreground data-[active=true]:[&>svg]:text-nav-active-foreground data-[active=true]:hover:bg-nav-active data-[active=true]:hover:text-nav-active-foreground relative data-[active=true]:font-semibold',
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

function NavBadgePill({ badge }: { badge: NavBadge }) {
    return (
        <span
            className={cn(
                'text-2xs ml-auto shrink-0 rounded-full px-1.5 py-0.5 leading-none font-semibold tracking-wide uppercase',
                'group-data-[collapsible=icon]:hidden',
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
                    <span>{titleCase(item.title)}</span>
                    {item.badge && <NavBadgePill badge={item.badge} />}
                </Link>
            </SidebarMenuButton>
        </SidebarMenuItem>
    );
}

/**
 * A navigation entry that owns children.
 *
 * The parent's own `href` still navigates — the chevron expands, the label goes
 * somewhere. A group that can only be opened is a dead end for anyone driving
 * the sidebar from the keyboard.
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

    // Collapsed to icons there is no room to unfold a section, so its pages
    // open beside the rail instead.
    if (state === 'collapsed' && !isMobile) {
        return (
            <NavFlyout
                item={item}
                holdsCurrentPage={holdsCurrentPage}
                isCurrentUrl={isCurrentUrl}
            />
        );
    }

    return (
        <Collapsible
            asChild
            className="group/collapsible"
            defaultOpen={holdsCurrentPage}
        >
            <SidebarMenuItem>
                <CollapsibleTrigger asChild>
                    <SidebarMenuButton
                        className={cn(itemClasses, activeItemClasses)}
                        isActive={holdsCurrentPage}
                        tooltip={{ children: item.title }}
                    >
                        {item.icon && <item.icon aria-hidden="true" />}
                        <span>{titleCase(item.title)}</span>
                        {item.badge && <NavBadgePill badge={item.badge} />}
                        <ChevronRight
                            aria-hidden="true"
                            className={cn(
                                'ml-auto size-4 shrink-0 transition-transform duration-200',
                                'group-data-[state=open]/collapsible:rotate-90',
                                item.badge && 'ml-1',
                            )}
                        />
                    </SidebarMenuButton>
                </CollapsibleTrigger>

                <CollapsibleContent>
                    <SidebarMenuSub className="mt-0.5 mr-0 ml-[1.1875rem] gap-0.5 px-2">
                        {children.map((child) =>
                            child.items && child.items.length > 0 ? (
                                <NavSubBranch
                                    key={child.title}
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
            </SidebarMenuItem>
        </Collapsible>
    );
}

/** Whether an entry, or any entry beneath it, is the page open now. */
function holdsPage(item: NavItem, isCurrentUrl: IsCurrentUrlFn): boolean {
    return (
        (item.isActive ?? isCurrentUrl(item.href)) ||
        (item.items ?? []).some((child) => holdsPage(child, isCurrentUrl))
    );
}

/*
 * A page inside a section is the same solid brand block as a top-level page,
 * and the main menu holding it stays filled too, so the rail always says both
 * which menu you are in and which page of it.
 */
const subButtonClasses = cn(
    'text-sidebar-foreground [&>svg]:text-muted-foreground hover:[&>svg]:text-sidebar-accent-foreground data-[active=true]:bg-nav-active data-[active=true]:text-nav-active-foreground data-[active=true]:[&>svg]:text-nav-active-foreground data-[active=true]:hover:bg-nav-active data-[active=true]:hover:text-nav-active-foreground h-8 rounded-md px-2.5 data-[active=true]:font-semibold',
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
        <SidebarMenuSubItem>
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
                    {item.icon && <item.icon aria-hidden="true" />}
                    <span>{titleCase(item.title)}</span>
                    {item.badge && <NavBadgePill badge={item.badge} />}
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
    item,
    isCurrentUrl,
}: {
    item: NavItem;
    isCurrentUrl: IsCurrentUrlFn;
}) {
    const holding = holdsPage(item, isCurrentUrl);

    return (
        <Collapsible
            asChild
            className="group/subcollapsible"
            defaultOpen={holding}
        >
            <SidebarMenuSubItem>
                <CollapsibleTrigger asChild>
                    <SidebarMenuSubButton
                        asChild
                        className={cn(
                            'text-sidebar-foreground [&>svg]:text-muted-foreground hover:[&>svg]:text-sidebar-accent-foreground h-8 cursor-pointer rounded-md px-2.5',
                            thumbRow,
                            holding && holdingClasses,
                        )}
                    >
                        <button type="button">
                            {item.icon && <item.icon aria-hidden="true" />}
                            <span>{titleCase(item.title)}</span>
                            <ChevronRight
                                aria-hidden="true"
                                className="ml-auto size-3.5 shrink-0 transition-transform duration-200 group-data-[state=open]/subcollapsible:rotate-90"
                            />
                        </button>
                    </SidebarMenuSubButton>
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <SidebarMenuSub className="mx-0 mt-0.5 ml-2.5 gap-0.5 px-2">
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
    holdsCurrentPage,
    isCurrentUrl,
}: {
    item: NavItem;
    holdsCurrentPage: boolean;
    isCurrentUrl: IsCurrentUrlFn;
}) {
    const page = (child: NavItem) => {
        const active = child.isActive ?? isCurrentUrl(child.href);

        return (
            <DropdownMenuItem key={child.title} asChild>
                <Link
                    href={child.href}
                    prefetch
                    aria-current={active ? 'page' : undefined}
                    className={cn(
                        'cursor-pointer',
                        active &&
                            'bg-nav-active text-nav-active-foreground [&>svg]:text-nav-active-foreground font-semibold',
                    )}
                >
                    {child.icon && <child.icon aria-hidden="true" />}
                    <span>{titleCase(child.title)}</span>
                </Link>
            </DropdownMenuItem>
        );
    };

    return (
        <SidebarMenuItem>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <SidebarMenuButton
                        className={cn(itemClasses, activeItemClasses)}
                        isActive={holdsCurrentPage}
                        tooltip={{ children: item.title }}
                    >
                        {item.icon && <item.icon aria-hidden="true" />}
                        <span>{titleCase(item.title)}</span>
                    </SidebarMenuButton>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    side="right"
                    align="start"
                    sideOffset={8}
                    className="max-h-[80vh] min-w-56 overflow-y-auto"
                >
                    <DropdownMenuLabel>
                        {titleCase(item.title)}
                    </DropdownMenuLabel>
                    <DropdownMenuSeparator />
                    {(item.items ?? []).map((child) =>
                        child.items && child.items.length > 0 ? (
                            <DropdownMenuGroup key={child.title}>
                                <DropdownMenuLabel className="text-muted-foreground pt-2 text-xs font-semibold">
                                    {titleCase(child.title)}
                                </DropdownMenuLabel>
                                {child.items.map(page)}
                            </DropdownMenuGroup>
                        ) : (
                            page(child)
                        ),
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        </SidebarMenuItem>
    );
}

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
    const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

    return (
        <>
            {groups
                .filter((group) => group.items.length > 0)
                .map((group) => (
                    <SidebarGroup
                        key={group.label}
                        className="px-3 py-0 group-data-[collapsible=icon]:px-2"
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
        </>
    );
}
