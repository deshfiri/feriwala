import { Link, usePage } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { AccountBadge } from '@/components/account-badge';
import AppLogo from '@/components/app-logo';
import AppearanceToggleTab from '@/components/appearance-tabs';
import LanguageSwitcher from '@/components/language-switcher';
import { NavMain } from '@/components/nav-main';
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
import { useNavigation } from '@/hooks/use-navigation';
import { dashboard } from '@/routes';

/**
 * The ERP rail (§33.2).
 *
 * It sits below the full-width top bar, which carries the logo (decided
 * 2026-12-15: "logo will be along with" the top bar), so on a computer it
 * starts under that bar and the logo sits right above it. It is part of the
 * page, kept in view while the page scrolls, so when the page is pulled past
 * its top the whole of it — bar, rail and page — moves together.
 *
 * Below `lg` (1024px) it is a menu that slides out over the page instead
 * (mobile redesign, 2026-12-15): the logo heads it, then the account, then the
 * navigation in rows tall enough for a thumb, with the Learning Center and
 * Settings at its foot and, under them, the language and the appearance, which
 * a phone's top bar has no room for. Its width, corner, safe-area padding and
 * close button are shaped in `app.css`; it shuts when a page is chosen.
 *
 * The account menu lives in the top bar rather than down here, so there is
 * exactly one place to find it whether the rail is expanded, collapsed to
 * icons, or closed altogether on a phone. The account being worked in is
 * pinned at the top and does not scroll away; only the navigation does, in its
 * own scroll area. In the Partner panel, the Learning Center and Settings are
 * pinned to the foot (decided 2026-12-15).
 */
export function AppSidebar() {
    const { sidebarGroups, sidebarFooter } = useNavigation();
    const { account } = usePage().props;
    const { isMobile } = useSidebar();

    return (
        <Sidebar
            collapsible="icon"
            variant="sidebar"
            sticky
            className="border-r-0!"
        >
            {(isMobile || account) && (
                <SidebarHeader className="gap-0 p-0">
                    {isMobile && <MenuLogoRow href={dashboard()} />}

                    {account && (
                        <div className="border-b px-3 py-2.5 group-data-[collapsible=icon]:px-2">
                            <SidebarMenu>
                                <SidebarMenuItem>
                                    <AccountBadge />
                                </SidebarMenuItem>
                            </SidebarMenu>
                        </div>
                    )}
                </SidebarHeader>
            )}

            <SidebarContent className="scrollbar-thin gap-5 py-4">
                <NavMain groups={sidebarGroups} />
            </SidebarContent>

            {sidebarFooter.length > 0 && (
                <SidebarFooter className="px-0 py-3">
                    <NavMain groups={[{ label: '', items: sidebarFooter }]} />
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
 * for the menu's close button (placed in `app.css`). Shared with the Supplier
 * portal's menu.
 */
export function MenuLogoRow({
    href,
}: {
    href: ComponentProps<typeof Link>['href'];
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
 * the head. Shared with the Supplier portal's menu.
 */
export function MenuPreferences() {
    return (
        <SidebarFooter className="flex-row items-center gap-2 border-t p-3">
            <LanguageSwitcher variant="menu" className="min-w-0 flex-1" />
            <AppearanceToggleTab iconOnly className="shrink-0 [&>button]:p-2" />
        </SidebarFooter>
    );
}
