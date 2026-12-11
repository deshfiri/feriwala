import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
} from '@/components/ui/sidebar';
import {
    useCurrentUrl,
    type IsCurrentOrParentUrlFn,
    type IsCurrentUrlFn,
} from '@/hooks/use-current-url';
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
 * One row of the rail. Icons sit a step quieter than their labels, so the eye
 * reads the words down the column and the icons only take over once the rail is
 * collapsed to them.
 */
const itemClasses = cn(
    'text-sidebar-foreground h-9 gap-2.5 rounded-lg px-2.5 font-medium transition-colors',
    '[&>svg]:text-muted-foreground hover:[&>svg]:text-sidebar-accent-foreground',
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
                >
                    {item.icon && <item.icon aria-hidden="true" />}
                    <span className="capitalize">{item.title}</span>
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
                        isActive={isCurrentUrl(item.href)}
                        tooltip={{ children: item.title }}
                    >
                        {item.icon && <item.icon aria-hidden="true" />}
                        <span className="capitalize">{item.title}</span>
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

const subButtonClasses =
    'text-sidebar-foreground data-[active=true]:bg-nav-active data-[active=true]:text-nav-active-foreground data-[active=true]:hover:bg-nav-active data-[active=true]:hover:text-nav-active-foreground h-8 rounded-md px-2.5 data-[active=true]:font-semibold';

/** One page inside a section. */
function NavSubLink({
    item,
    isCurrentUrl,
}: {
    item: NavItem;
    isCurrentUrl: IsCurrentUrlFn;
}) {
    const active = item.isActive ?? isCurrentUrl(item.href);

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
                >
                    <span className="capitalize">{item.title}</span>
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
    return (
        <Collapsible
            asChild
            className="group/subcollapsible"
            defaultOpen={holdsPage(item, isCurrentUrl)}
        >
            <SidebarMenuSubItem>
                <CollapsibleTrigger asChild>
                    <SidebarMenuSubButton
                        asChild
                        className="text-sidebar-foreground h-8 cursor-pointer rounded-md px-2.5"
                    >
                        <button type="button">
                            <span className="capitalize">{item.title}</span>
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
                        <SidebarGroupLabel className="text-muted-foreground text-2xs h-7 px-2.5 font-semibold tracking-wider uppercase">
                            {group.label}
                        </SidebarGroupLabel>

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
