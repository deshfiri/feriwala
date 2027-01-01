import { Link, type InertiaLinkProps } from '@inertiajs/react';
import type { ReactNode } from 'react';
import AppLogo from '@/components/app-logo';
import AppearanceToggleTab from '@/components/appearance-tabs';
import LanguageSwitcher from '@/components/language-switcher';
import { NavMain, railWidth } from '@/components/nav-main';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuItem,
    SidebarRail,
    useSidebar,
} from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

/**
 * The rail (§33.2), the same in every panel — Banij's admin and Partner
 * panels and the vendor portal (2026-12-15). What it lists is handed in by the
 * panel's own layout: Banij's from `useNavigation`, the vendor's from its own
 * session; nothing here reads either.
 *
 * It sits below the full-width top bar, which carries the logo (decided
 * 2026-12-15: "logo will be along with" the top bar), so on a computer it
 * starts under that bar and the logo sits right above it. It is part of the
 * page, kept in view while the page scrolls, so when the page is pulled past
 * its top the whole of it — bar, rail and page — moves together.
 *
 * On a phone the menu is a sheet from the foot of the screen (`PhoneMenu`).
 * On a tablet, below `lg` (1024px), it slides out over the page instead
 * (mobile redesign, 2026-12-15): the logo heads it, then the account, then the
 * navigation in rows tall enough for a thumb, with the entries pinned to its
 * foot (the Partner's Learning Center and Settings) and, under them, the
 * language and the appearance, which a phone's top bar has no room for. Its
 * width, corner, safe-area padding and close button are shaped in `app.css`;
 * it shuts when a page is chosen.
 *
 * The account menu lives in the top bar rather than down here, so there is
 * exactly one place to find it whether the rail is expanded, collapsed to
 * icons, or closed altogether on a phone. The account being worked in is
 * pinned at the top and does not scroll away; only the navigation does, in its
 * own scroll area.
 */
export function AppSidebar({
    groups,
    footer = [],
    home,
    accountCard,
}: {
    groups: NavGroup[];
    /** Entries pinned to the foot, below a hairline. */
    footer?: NavItem[];
    /** Where the menu's logo goes: the panel's dashboard. */
    home: NonNullable<InertiaLinkProps['href']>;
    /** Whose account this is (`AccountCard`), at the head. */
    accountCard?: ReactNode;
}) {
    const { isMobile } = useSidebar();

    return (
        <Sidebar
            collapsible="icon"
            variant="sidebar"
            sticky
            className="border-r-0!"
        >
            {(isMobile || accountCard) && (
                <SidebarHeader className="gap-0 overflow-x-clip p-0">
                    {isMobile && <MenuLogoRow href={home} />}

                    {accountCard && (
                        <div
                            className={cn(
                                'border-b px-3 py-2.5 transition-[padding] duration-[240ms] group-data-[collapsible=icon]:px-2',
                                railWidth,
                            )}
                        >
                            <SidebarMenu>
                                <SidebarMenuItem>{accountCard}</SidebarMenuItem>
                            </SidebarMenu>
                        </div>
                    )}
                </SidebarHeader>
            )}

            <SidebarContent className="scrollbar-thin gap-5 overflow-x-hidden py-4">
                <NavMain groups={groups} />
            </SidebarContent>

            {/* Set apart by a hairline, as the menu's preferences are. */}
            {footer.length > 0 && (
                <SidebarFooter className="overflow-x-clip border-t px-0 py-3">
                    <NavMain groups={[{ label: '', items: footer }]} />
                </SidebarFooter>
            )}

            {isMobile && <MenuPreferences />}

            {/*
             * Drag or click the edge to collapse, for people who never find
             * the header trigger. Only the rail has an edge to drag.
             */}
            {!isMobile && <SidebarRail />}
        </Sidebar>
    );
}

/**
 * The head of the slide-out menu: the logo, in a row as tall as the top bar the
 * menu slides over and at the same inset from the edge, with room at its end
 * for the menu's close button (placed in `app.css`).
 */
function MenuLogoRow({
    href,
}: {
    href: NonNullable<InertiaLinkProps['href']>;
}) {
    return (
        <div className="flex h-(--header-height) shrink-0 items-center border-b pr-14 pl-4">
            <Link
                href={href}
                prefetch
                className="focus-visible:ring-ring/50 flex h-10 min-w-0 items-center rounded-lg focus-visible:ring-2 focus-visible:outline-hidden"
            >
                <AppLogo />
            </Link>
        </div>
    );
}

/**
 * The foot of the slide-out menu: the language in use, and the appearance as
 * one tap on Light, Dark or System, side by side at a thumb's 40px — where a
 * phone keeps them (mobile redesign, 2026-12-15). A hairline sets them apart
 * from the pages above, as the logo's and the account's rows are set apart at
 * the head.
 */
function MenuPreferences() {
    return (
        <SidebarFooter className="flex-row items-center gap-2 border-t p-3">
            <LanguageSwitcher variant="menu" className="min-w-0 flex-1" />
            <AppearanceToggleTab iconOnly className="shrink-0 [&>button]:p-2" />
        </SidebarFooter>
    );
}
