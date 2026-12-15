import { Link } from '@inertiajs/react';
import AppLogo from '@/components/app-logo';
import { MenuLogoRow, MenuPreferences } from '@/components/app-sidebar';
import { NavMain } from '@/components/nav-main';
import { SupplierAccountBadge } from '@/components/supplier/supplier-account-badge';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuItem,
    SidebarMenuButton,
    SidebarRail,
    SidebarSeparator,
    useSidebar,
} from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes/supplier';
import type { NavGroup } from '@/types';

type SupplierAccount = {
    business_name: string;
    reference: string;
};

/**
 * The Supplier portal's own rail — same shared `Sidebar` primitives and the
 * same `NavMain` renderer the Admin/Client shell uses (§4, D25), so both
 * portals look and behave like one design system. Never the ERP sidebar
 * itself: this reads from the Supplier's own nav groups, built from the
 * Supplier's own guard session, not from `useNavigation()`'s
 * permission-scoped registry.
 *
 * Below `lg` it is the same slide-out menu as Banij's own (mobile redesign,
 * 2026-12-15): the logo row, then the account, then the navigation in rows a
 * thumb can hit, and at its foot the language and the appearance, which the
 * portal's top bar keeps to a computer.
 */
export function SupplierSidebar({
    groups,
    account,
}: {
    groups: NavGroup[];
    account: SupplierAccount | null;
}) {
    const { isMobile } = useSidebar();

    return (
        <Sidebar collapsible="icon" variant="inset">
            {isMobile ? (
                <SidebarHeader className="gap-0 p-0">
                    <MenuLogoRow href={dashboard()} />

                    {account && (
                        <div className="border-b px-3 py-2">
                            <SidebarMenu>
                                <SidebarMenuItem>
                                    <SupplierAccountBadge account={account} />
                                </SidebarMenuItem>
                            </SidebarMenu>
                        </div>
                    )}
                </SidebarHeader>
            ) : (
                <SidebarHeader className="gap-2">
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton size="lg" asChild>
                                <Link href={dashboard()} prefetch>
                                    <AppLogo />
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>

                    <SidebarSeparator className="mx-0 group-data-[collapsible=icon]:hidden" />

                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SupplierAccountBadge account={account} />
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarHeader>
            )}

            <SidebarContent
                className={cn('gap-4', isMobile && 'scrollbar-thin py-4')}
            >
                <NavMain groups={groups} />
            </SidebarContent>

            {isMobile && <MenuPreferences />}

            {/* Only the rail has an edge to drag. */}
            {!isMobile && <SidebarRail />}
        </Sidebar>
    );
}
