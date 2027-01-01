import type { InertiaLinkProps } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import BrandingHead from '@/components/branding-head';
import ImpersonationBanner from '@/components/impersonation-banner';
import NavigationSkeleton from '@/components/navigation-skeleton';
import PhoneMenu from '@/components/phone-menu';
import SectionPages from '@/components/section-pages';
import TabBar, {
    tabsFrom,
    withoutTabs,
    type PhoneTab,
} from '@/components/tab-bar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useIsPhone } from '@/hooks/use-mobile';
import { PressedEntry, usePressedEntry } from '@/hooks/use-pressed-entry';
import { useRealtimeUpdates } from '@/hooks/use-realtime-updates';
import type { BreadcrumbItem, NavGroup, NavItem } from '@/types';

/**
 * The one frame every signed-in panel is drawn in — Banij's admin and
 * Partner panels and the vendor portal alike (2026-12-15: "make the UI same
 * to same, header to the bottom, everything same").
 *
 * Banij's coloured bar across the whole top, the logo in it in white; beneath
 * it the rail and the page are one sheet with its top corners rounded at both
 * edges of the screen (2026-12-24), a hairline between them. Below `lg` there is
 * no rail — the menu slides out over the page, or on a phone rises from its foot
 * (`PhoneMenu`) — so the page runs plain and full width under the bar, with no
 * outline.
 *
 * It draws and nothing more: what goes in it — the pages a panel links to,
 * its home, whose account it is, its bell and account menu — is handed in by
 * the panel's own layout, read from that panel's own session. A vendor and a
 * Partner share this frame and nothing behind it.
 */
export function AppFrame({
    children,
    breadcrumbs = [],
    mainId,
    skipLabel,
    home,
    groups,
    footer = [],
    searchGroups,
    phoneTabs,
    accountCard,
    tools,
    notifications,
    accountMenu,
}: {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
    /** The page's own landmark, which the skip link jumps to. */
    mainId: string;
    skipLabel: string;
    /** Where the logo goes: the panel's dashboard. */
    home: NonNullable<InertiaLinkProps['href']>;
    /** The rail's sections. */
    groups: NavGroup[];
    /** Entries pinned to the rail's foot. */
    footer?: NavItem[];
    /** What Search pages looks through. */
    searchGroups: NavGroup[];
    /** The main pages in a phone's bottom bar, in order ({@see TabBar}). */
    phoneTabs: PhoneTab[];
    /** Whose account this is, at the head of the rail. */
    accountCard?: ReactNode;
    /** The panel's own shortcuts, at the start of the bar's controls. */
    tools?: ReactNode;
    notifications: ReactNode;
    accountMenu: ReactNode;
}) {
    useRealtimeUpdates();

    const isPhone = useIsPhone();
    const { isCurrentUrl, currentUrl } = useCurrentUrl();
    const menu = usePressedEntry(groups, footer);
    const tabs = tabsFrom(menu.groups, phoneTabs, (href) =>
        isCurrentUrl(href, menu.pressed ?? undefined),
    );

    return (
        <AppShell variant="sidebar" className="flex-col">
            <BrandingHead />
            <a
                href={`#${mainId}`}
                className="bg-background focus:ring-ring sr-only rounded-md px-3 py-2 focus:not-sr-only focus:absolute focus:z-50 focus:ring-2"
            >
                {skipLabel}
            </a>
            <AppSidebarHeader
                breadcrumbs={breadcrumbs}
                home={home}
                searchGroups={searchGroups}
                tools={tools}
                notifications={notifications}
                accountMenu={accountMenu}
            />
            <div className="flex flex-1">
                <PressedEntry value={menu.pressed}>
                    {isPhone ? (
                        <PhoneMenu
                            // What the bottom bar does not hold.
                            groups={withoutTabs(menu.groups, tabs)}
                            footer={menu.footer}
                        />
                    ) : (
                        <AppSidebar
                            groups={menu.groups}
                            footer={menu.footer}
                            home={home}
                            accountCard={accountCard}
                        />
                    )}
                </PressedEntry>
                <AppContent
                    id={mainId}
                    variant="sidebar"
                    className="min-h-[calc(100svh-var(--header-height)-var(--safe-top))] min-w-0 overflow-x-clip lg:border-l"
                >
                    <ImpersonationBanner />
                    <SectionPages
                        tabs={tabs}
                        path={menu.pressed ?? currentUrl}
                    />
                    <NavigationSkeleton>{children}</NavigationSkeleton>
                </AppContent>
            </div>
            <TabBar tabs={tabs} />
        </AppShell>
    );
}
