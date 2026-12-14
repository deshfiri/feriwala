import { Link, usePage } from '@inertiajs/react';
import { AccountBadge } from '@/components/account-badge';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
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
 * its top the whole of it — bar, rail and page — moves together. On a phone the rail
 * opens as a sheet over the page, so the logo heads it there.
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
                    {isMobile && (
                        <div className="flex h-(--header-height) shrink-0 items-center border-b px-3">
                            <SidebarMenu>
                                <SidebarMenuItem>
                                    <SidebarMenuButton
                                        size="lg"
                                        asChild
                                        className="h-10 hover:bg-transparent active:bg-transparent"
                                    >
                                        <Link href={dashboard()} prefetch>
                                            <AppLogo />
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            </SidebarMenu>
                        </div>
                    )}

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

            {/* Drag or click the edge to collapse, for people who never find the header trigger. */}
            <SidebarRail />
        </Sidebar>
    );
}
