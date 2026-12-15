import { Link, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import AppearanceMenu from '@/components/appearance-menu';
import { Breadcrumbs } from '@/components/breadcrumbs';
import GlobalSearch from '@/components/global-search';
import {
    HeaderBar,
    HeaderDivider,
    headerControl,
    headerIconControl,
} from '@/components/header/header-bar';
import LanguageSwitcher from '@/components/language-switcher';
import NotificationMenu from '@/components/notification-menu';
import PartnerHeaderTools from '@/components/partner-header-tools';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger, useSidebar } from '@/components/ui/sidebar';
import { UserInfo } from '@/components/user-info';
import { UserMenuContent } from '@/components/user-menu-content';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

/**
 * The ERP command bar (§33.2; redesigned 2026-12-15 to the owner's reference).
 *
 * One white bar across the whole top of the screen, one frame with the rail;
 * the white page beside it is outlined with its top-left corner rounded
 * ({@see HeaderBar}). On the left, the logo, in a
 * space as wide as the rail beneath it (narrowing with the rail), then the rail
 * toggle and breadcrumbs saying where you are. Search in the middle. On the
 * right, the Partner's wallet balance and cart, language, appearance,
 * notifications and the account menu — every control the same height with the
 * same rounded corners, a hint naming each icon. It stays put while the page
 * scrolls: in a data-dense ERP the header is the one thing that must always be
 * within reach.
 *
 * Below `lg` there is no rail (the menu slides out over the page), so the logo
 * takes only its own width and the bar draws no frame around the page. On a
 * phone it is one row of icons: logo and menu, search, then the wallet, cart,
 * language, notifications and account, edge to edge so all of them fit at
 * 360px (mobile redesign, 2026-12-15).
 */
export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { name, branding } = usePage().props;
    const { state, isMobile } = useSidebar();
    const collapsed = !isMobile && state === 'collapsed';

    return (
        /*
         * Three columns, the outer two always equal, so search sits in the
         * exact middle of the screen (2026-12-15: "search will be in the
         * middle"); what is on either side fits its half — the breadcrumbs
         * give way first, and the wallet's and account's words show only once
         * there is room for them. A phone's half is too narrow for its tools,
         * so there the outer columns take what they need and search sits in
         * the middle of the space between them.
         */
        <HeaderBar
            className="grid grid-cols-[auto_minmax(0,1fr)_auto] gap-0 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]"
            frame
            frameClassName={cn(
                'lg:left-(--sidebar-width)',
                collapsed && 'lg:left-(--sidebar-width-icon)',
            )}
        >
            <div className="flex min-w-0 items-center">
                {/*
                 * The logo, over the rail and as wide as it. When the rail
                 * collapses to icons, the full logo fades out and the brand mark
                 * (the favicon an administrator set, else Banij's own) fades in
                 * at the centre of the narrow rail — moving with the rail, at its
                 * pace, so the two never fall out of line (2026-12-15).
                 */}
                <div
                    className={cn(
                        'relative flex h-full shrink-0 items-center overflow-hidden pr-1 pl-4 transition-[width,padding] duration-200 ease-linear lg:w-(--sidebar-width) lg:pr-3',
                        collapsed &&
                            'lg:w-(--sidebar-width-icon) lg:pr-0 lg:pl-2',
                    )}
                >
                    <Link
                        href={dashboard()}
                        prefetch
                        className="focus-visible:ring-ring/50 relative flex h-9 items-center rounded-lg focus-visible:ring-2 focus-visible:outline-hidden"
                    >
                        <AppLogoIcon
                            alt=""
                            aria-hidden="true"
                            className={cn(
                                'h-6 w-auto max-w-18 object-left transition-[opacity,transform] duration-200 ease-out sm:h-8 sm:max-w-40',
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
                                'pointer-events-none absolute top-1/2 left-0 hidden size-8 -translate-y-1/2 scale-75 object-contain opacity-0 transition-[opacity,transform] duration-200 ease-out lg:block',
                                collapsed && 'lg:scale-100 lg:opacity-100',
                            )}
                        />
                        <span className="sr-only">{name}</span>
                    </Link>
                </div>

                <div className="flex min-w-0 flex-1 items-center gap-1.5 lg:pl-1">
                    <SidebarTrigger
                        className={cn(headerIconControl, 'shrink-0')}
                    />

                    {/* Where you are; it gives way to search on a smaller screen. */}
                    <div className="hidden min-w-0 xl:block">
                        <Breadcrumbs breadcrumbs={breadcrumbs} />
                    </div>
                </div>
            </div>

            <div className="flex justify-center sm:px-2">
                <GlobalSearch />
            </div>

            <div className="flex min-w-0 items-center justify-end pr-3 sm:gap-1 sm:pr-4">
                <PartnerHeaderTools />

                <div className="flex items-center sm:gap-0.5">
                    <LanguageSwitcher />
                    {/* On a phone, appearance stays in Settings to keep the bar to one row. */}
                    <AppearanceMenu className="hidden sm:inline-flex" />
                    <NotificationMenu />
                </div>

                <HeaderDivider />

                <HeaderUserMenu />
            </div>
        </HeaderBar>
    );
}

/**
 * The account menu (§33.2).
 *
 * It lives here rather than in the sidebar footer so there is exactly one place
 * to find it, whether the rail is expanded, collapsed to icons, or closed
 * altogether on a phone. On a wide screen it carries the person's first name
 * beside their picture, so whose session this is reads at a glance; the full
 * name, account and email are in the menu.
 */
function HeaderUserMenu() {
    const { auth } = usePage().props;
    const firstName = auth.user.name.trim().split(/\s+/)[0] ?? auth.user.name;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    className={cn(
                        headerControl,
                        'flex items-center gap-2 px-0.5 focus-visible:ring-2 focus-visible:outline-hidden xl:pr-2.5',
                        'focus-visible:ring-ring/50',
                    )}
                    aria-label={auth.user.name}
                    data-test="header-user-menu"
                >
                    <UserInfo user={auth.user} showName={false} />
                    <span className="text-foreground hidden max-w-32 truncate text-sm font-medium xl:block">
                        {firstName}
                    </span>
                    <ChevronDown
                        aria-hidden="true"
                        className="hidden size-3.5 xl:block"
                    />
                </button>
            </DropdownMenuTrigger>

            <DropdownMenuContent
                align="end"
                sideOffset={8}
                // Never closer than 8px to a phone's edge.
                collisionPadding={8}
                className="w-64 max-w-[calc(100vw-1rem)] rounded-xl p-1.5"
            >
                <UserMenuContent user={auth.user} />
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
