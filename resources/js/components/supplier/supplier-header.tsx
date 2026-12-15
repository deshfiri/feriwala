import { Link, router, usePage } from '@inertiajs/react';
import { Bell, LogOut, ShieldCheck, UserCog } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import AppearanceToggleTab from '@/components/appearance-tabs';
import { Breadcrumbs } from '@/components/breadcrumbs';
import {
    HeaderBar,
    HeaderHint,
    headerBadge,
    headerIcon,
    headerIconControl,
} from '@/components/header/header-bar';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger, useSidebar } from '@/components/ui/sidebar';
import LanguageSwitcher from '@/components/language-switcher';
import StatusPill from '@/components/status-pill';
import { useInitials } from '@/hooks/use-initials';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import { dashboard, logout } from '@/routes/supplier';
import { index as notifications } from '@/routes/supplier/notifications';
import { edit as profile } from '@/routes/supplier/profile';
import { edit as security } from '@/routes/supplier/security';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

type SupplierAccount = {
    business_name: string;
    reference: string;
    status_label: string;
    operational: boolean;
    unread_notifications: number;
};

/**
 * The Supplier portal's command bar — the same row §33.2 asks every ERP
 * shell for (rail toggle, breadcrumbs, quick actions, account menu), wired
 * to the Supplier's own guard session rather than the Client/Partner one.
 * Drawn with the same blended top bar and controls as Banij's own panels
 * (2026-12-15).
 *
 * Below `lg` the rail is a menu that slides out over the page, so the bar is
 * built like Banij's own app bar (mobile redesign, 2026-12-15): the menu
 * first and the logo beside it, then on the right the bell and the account,
 * shown as the business's initials. The language and the appearance wait at
 * the foot of the menu; the account's standing shows beside the bell from
 * `md`, where there is room for it.
 */
export function SupplierHeader({
    breadcrumbs = [],
    account,
}: {
    breadcrumbs?: BreadcrumbItemType[];
    account: SupplierAccount | null;
}) {
    const { t } = useTranslation();
    const getInitials = useInitials();
    const { isMobile } = useSidebar();
    const { name } = usePage().props;
    const unread = account?.unread_notifications ?? 0;

    return (
        <HeaderBar>
            {/*
             * Below `lg`, the menu's 20px mark sits at the page's own edge —
             * 16px in on a phone, 24px from `sm` — and the logo follows it.
             */}
            <div className="flex min-w-0 flex-1 items-center gap-1 pl-1.5 sm:pl-3.5 lg:gap-1.5 lg:pl-0">
                <SidebarTrigger className={cn(headerIconControl, 'shrink-0')} />
                {/* From `lg` the logo heads the rail instead. */}
                <div className="flex shrink-0 items-center lg:hidden">
                    <Link
                        href={dashboard()}
                        prefetch
                        className="focus-visible:ring-ring/50 flex h-10 items-center rounded-lg focus-visible:ring-2 focus-visible:outline-hidden"
                    >
                        <AppLogoIcon
                            alt=""
                            aria-hidden="true"
                            className="h-7 w-auto max-w-24 object-left sm:h-8 sm:max-w-40"
                        />
                        <span className="sr-only">{name}</span>
                    </Link>
                </div>
                <div className="hidden min-w-0 lg:block">
                    <Breadcrumbs breadcrumbs={breadcrumbs} />
                </div>
            </div>

            {/*
             * The account's initials end where the page does: 16px in on a
             * phone, 24px from `sm`.
             */}
            <div className="flex shrink-0 items-center gap-1 pr-3 sm:pr-5 lg:gap-1.5 lg:pr-0">
                {account && (
                    <StatusPill
                        tone={
                            account.operational
                                ? 'success'
                                : ('info' as StatusTone)
                        }
                        label={account.status_label}
                        className="mr-1 hidden md:inline-flex"
                    />
                )}

                <HeaderHint label={t('nav.notifications.title')}>
                    <Button
                        variant="ghost"
                        size="icon"
                        className={cn(headerIconControl, 'relative')}
                        asChild
                    >
                        <Link
                            href={notifications()}
                            aria-label={
                                unread > 0
                                    ? t('nav.notifications.unread', {
                                          count: unread,
                                      })
                                    : t('nav.notifications.none')
                            }
                        >
                            <Bell aria-hidden="true" className={headerIcon} />
                            {unread > 0 && (
                                <span
                                    aria-hidden="true"
                                    className={headerBadge}
                                >
                                    {unread > 99 ? '99+' : unread}
                                </span>
                            )}
                        </Link>
                    </Button>
                </HeaderHint>

                <LanguageSwitcher
                    variant="header"
                    className="hidden lg:inline-flex"
                />
                <AppearanceToggleTab
                    iconOnly
                    className="hidden lg:inline-flex"
                />

                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon"
                            className={headerIconControl}
                            aria-label={
                                account?.business_name ??
                                t('supplier.portal_name')
                            }
                        >
                            {/*
                             * Below `lg`, the business's initials in a circle,
                             * like the account picture on Banij's own bar.
                             */}
                            {account && (
                                <Avatar className="size-8 lg:hidden">
                                    <AvatarFallback className="bg-brand-subtle text-brand text-xs font-semibold">
                                        {getInitials(account.business_name)}
                                    </AvatarFallback>
                                </Avatar>
                            )}
                            <UserCog
                                aria-hidden="true"
                                className={cn(
                                    headerIcon,
                                    account && 'hidden lg:block',
                                )}
                            />
                        </Button>
                    </DropdownMenuTrigger>

                    {/*
                     * Below `lg` it opens at the bar's foot, as the account
                     * menu on Banij's own app bar does.
                     */}
                    <DropdownMenuContent
                        align="end"
                        sideOffset={isMobile ? 8 : undefined}
                        collisionPadding={8}
                        className="w-56"
                    >
                        {account && (
                            <>
                                <DropdownMenuLabel className="truncate font-normal">
                                    <p className="truncate text-sm font-medium">
                                        {account.business_name}
                                    </p>
                                    <p className="text-muted-foreground truncate text-xs">
                                        {account.reference}
                                    </p>
                                </DropdownMenuLabel>
                                <DropdownMenuSeparator />
                            </>
                        )}

                        <DropdownMenuItem asChild>
                            <Link href={profile()}>
                                <UserCog aria-hidden="true" />
                                {t('supplier.nav.profile')}
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild>
                            <Link href={security()}>
                                <ShieldCheck aria-hidden="true" />
                                {t('supplier.nav.security')}
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            onSelect={() => router.post(logout().url)}
                        >
                            <LogOut aria-hidden="true" />
                            {t('supplier.nav.sign_out')}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </HeaderBar>
    );
}
