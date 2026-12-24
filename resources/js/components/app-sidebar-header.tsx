import { Link, usePage, type InertiaLinkProps } from '@inertiajs/react';
import type { ReactNode } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import AppearanceMenu from '@/components/appearance-menu';
import { Breadcrumbs } from '@/components/breadcrumbs';
import GlobalSearch from '@/components/global-search';
import { HeaderBar, headerIconControl } from '@/components/header/header-bar';
import LanguageSwitcher from '@/components/language-switcher';
import { SidebarTrigger, useSidebar } from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { titleCase } from '@/lib/title-case';
import { cn, toUrl } from '@/lib/utils';
import type {
    BreadcrumbItem as BreadcrumbItemType,
    NavGroup,
    NavItem,
} from '@/types';

/**
 * Where you are, for a page that names no trail of its own: the panel's own
 * entry for it — the page itself, else the deepest section it sits under (a
 * listing's own page is in Product Listings) — named as the rail names it.
 * Nothing when the page is not one the panel lists.
 */
function crumbsFromNavigation(
    groups: NavGroup[],
    currentPath: string,
): BreadcrumbItemType[] {
    let closest: { item: NavItem; depth: number } | null = null;

    for (const item of groups.flatMap((group) =>
        group.items.flatMap((entry) => [entry, ...(entry.items ?? [])]),
    )) {
        const path = new URL(toUrl(item.href), 'http://localhost').pathname;

        // The page itself, decided as the rail decides its current row.
        if (item.isActive ?? path === currentPath) {
            closest = { item, depth: Infinity };
            break;
        }

        if (
            currentPath.startsWith(`${path}/`) &&
            path.length > (closest?.depth ?? 0)
        ) {
            closest = { item, depth: path.length };
        }
    }

    return closest === null
        ? []
        : [{ title: titleCase(closest.item.title), href: closest.item.href }];
}

/**
 * The command bar (§33.2; redesigned 2026-12-15 to the owner's reference), the
 * same in every panel — Banij's admin and Partner panels and the vendor
 * portal (2026-12-15: "make the UI same to same, header to the bottom").
 *
 * One bar in Banij's colour across the whole top of the screen, everything in
 * it white (2026-12-24); beneath it the rail and the page are one sheet with
 * its top corners rounded at both edges ({@see HeaderBar}). On the left, the
 * logo, in a
 * space as wide as the rail beneath it (narrowing with the rail), then the rail
 * toggle and breadcrumbs saying where you are. Search in the middle. On the
 * right, the panel's own shortcuts (`tools`: the Partner's wallet balance and
 * cart), language, appearance, notifications and the account menu — every
 * control the same height with the same rounded corners, a hint naming each
 * icon, one rhythm between them. It stays put while the page scrolls: in a
 * data-dense ERP the header is the one thing that must always be within reach.
 *
 * Below `lg` there is no rail (the menu slides out over the page), so the bar
 * is an app's (mobile redesign, 2026-12-15): the menu first, the logo beside
 * it, a hairline along its foot and no frame around the page. A phone keeps
 * its few round controls on the right — search, the Partner's cart,
 * notifications and the account — the menu's mark and the account's picture
 * in line with the page's edges; language and appearance wait at the foot of
 * the menu, the wallet in it under Finance. From `sm` search is a field in the
 * middle again, with language beside the bell, and the wallet from `md`.
 */
export function AppSidebarHeader({
    breadcrumbs = [],
    home,
    searchGroups,
    tools,
    notifications,
    accountMenu,
}: {
    breadcrumbs?: BreadcrumbItemType[];
    /** Where the logo goes: the panel's dashboard. */
    home: NonNullable<InertiaLinkProps['href']>;
    /** The pages Search looks through: the panel's own. */
    searchGroups: NavGroup[];
    /** The panel's own shortcuts, first on the right. */
    tools?: ReactNode;
    notifications: ReactNode;
    accountMenu: ReactNode;
}) {
    const { name, branding } = usePage().props;
    const { state, isMobile } = useSidebar();
    const { currentUrl } = useCurrentUrl();
    const collapsed = !isMobile && state === 'collapsed';

    // The page's own trail when it gives one, else the panel's entry for it —
    // so every panel's bar says where you are, the vendor portal's included.
    const trail =
        breadcrumbs.length > 0
            ? breadcrumbs
            : crumbsFromNavigation(searchGroups, currentUrl);

    return (
        /*
         * Three columns, the outer two always equal, so search sits in the
         * exact middle of the screen (2026-12-15: "search will be in the
         * middle"); what is on either side fits its half — the breadcrumbs
         * give way first, and the wallet's and account's words show only once
         * there is room for them. On a phone, search is an icon at the end of
         * the middle column, so it lines up with the controls after it.
         */
        <HeaderBar
            className="grid grid-cols-[auto_minmax(0,1fr)_auto] gap-0 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]"
            frame
        >
            {/*
             * Below `lg`, the menu's 20px mark sits at the page's own edge —
             * 16px in on a phone, 24px from `sm` — and the logo follows it.
             */}
            <div className="flex min-w-0 items-center gap-1 pl-1.5 sm:pl-3.5 lg:gap-0 lg:pl-0">
                <SidebarTrigger
                    className={cn(headerIconControl, 'shrink-0 lg:hidden')}
                />

                {/*
                 * The logo, over the rail and as wide as it. When the rail
                 * collapses to icons, the full logo fades out and the brand mark
                 * (the favicon an administrator set, else Banij's own) fades in
                 * at the centre of the narrow rail — moving with the rail, at its
                 * pace, so the two never fall out of line (2026-12-15).
                 */}
                <div
                    className={cn(
                        'relative flex h-full shrink-0 items-center overflow-hidden transition-[width,padding] duration-200 ease-linear lg:w-(--sidebar-width) lg:pr-3 lg:pl-4',
                        collapsed &&
                            'lg:w-(--sidebar-width-icon) lg:pr-0 lg:pl-2',
                    )}
                >
                    <Link
                        href={home}
                        prefetch
                        className="focus-visible:ring-ring/50 relative flex h-10 items-center rounded-lg focus-visible:ring-2 focus-visible:outline-hidden lg:h-9"
                    >
                        <AppLogoIcon
                            alt=""
                            aria-hidden="true"
                            className={cn(
                                // White on the brand's bar (2026-12-24).
                                'h-7 w-auto max-w-24 object-left brightness-0 invert transition-[opacity,transform] duration-200 ease-out sm:h-8 sm:max-w-40',
                                collapsed &&
                                    'lg:pointer-events-none lg:-translate-x-1 lg:scale-95 lg:opacity-0',
                            )}
                        />
                        <img
                            src={branding?.favicon_url ?? '/favicon.svg'}
                            alt=""
                            aria-hidden="true"
                            decoding="async"
                            className={cn(
                                'pointer-events-none absolute top-1/2 left-0 hidden size-8 -translate-y-1/2 scale-75 object-contain opacity-0 brightness-0 invert transition-[opacity,transform] duration-200 ease-out lg:block',
                                collapsed && 'lg:scale-100 lg:opacity-100',
                            )}
                        />
                        <span className="sr-only">{name}</span>
                    </Link>
                </div>

                {/* The rail's toggle, after the logo, from `lg`. */}
                <div className="hidden min-w-0 flex-1 items-center gap-1.5 lg:flex lg:pl-1">
                    <SidebarTrigger
                        className={cn(headerIconControl, 'shrink-0')}
                    />

                    {/*
                     * Where you are; it gives way to search on a smaller
                     * screen. It takes the room left beside the toggle, which
                     * the trail measures itself against.
                     */}
                    <div className="@container hidden min-w-0 flex-1 xl:block">
                        <Breadcrumbs breadcrumbs={trail} />
                    </div>
                </div>
            </div>

            <div className="flex justify-end pr-1 sm:justify-center sm:px-2">
                <GlobalSearch groups={searchGroups} />
            </div>

            {/*
             * The account's picture ends where the page does: 16px in on a
             * phone, 24px from `sm`. One 4px step between every control, at
             * every width. From `lg`, language, appearance and the bell sit
             * together in one outlined group (2026-12-24, the header demo's
             * Option A), and the account stands a little further off.
             */}
            <div className="flex min-w-0 items-center justify-end gap-1 pr-3 sm:pr-5 lg:pr-4">
                {tools}
                <div className="flex items-center gap-1 lg:gap-0.5 lg:rounded-xl lg:border lg:p-0.5">
                    <LanguageSwitcher
                        variant="header"
                        className="hidden sm:inline-flex"
                    />
                    <AppearanceMenu className="hidden lg:inline-flex" />
                    {notifications}
                </div>

                <span aria-hidden="true" className="hidden w-1 lg:block" />

                {accountMenu}
            </div>
        </HeaderBar>
    );
}
