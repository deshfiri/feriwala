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
} from '@/components/ui/sidebar';
import { useNavigation } from '@/hooks/use-navigation';
import { dashboard } from '@/routes';

/**
 * The ERP rail (§33.2).
 *
 * The account menu lives in the header rather than down here, so there is
 * exactly one place to find it whether the rail is expanded, collapsed to icons,
 * or closed altogether on a phone.
 *
 * The brand row is exactly the header's height and shares its bottom rule, so
 * the two read as one frame around the page. The account being worked in is
 * pinned beneath it and does not scroll away; only the navigation does, in its
 * own scroll area, so a long administration section never pushes the
 * account's name out of sight. In the Partner panel, the Learning Center and
 * Settings are pinned to the foot (decided 2026-12-15), below that scroll
 * area, so they are always in the same place.
 */
export function AppSidebar() {
    const { sidebarGroups, sidebarFooter } = useNavigation();
    const { account } = usePage().props;

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader className="gap-0 p-0">
                <div className="flex h-(--header-height) shrink-0 items-center border-b px-3 group-data-[collapsible=icon]:px-2">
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

            <SidebarContent className="scrollbar-thin gap-5 py-4">
                <NavMain groups={sidebarGroups} />
            </SidebarContent>

            {sidebarFooter.length > 0 && (
                <SidebarFooter className="border-t px-0 py-3">
                    <NavMain groups={[{ label: '', items: sidebarFooter }]} />
                </SidebarFooter>
            )}

            {/* Drag or click the edge to collapse, for people who never find the header trigger. */}
            <SidebarRail />
        </Sidebar>
    );
}
