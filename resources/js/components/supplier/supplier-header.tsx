import { Link, router, usePage } from '@inertiajs/react';
import { Bell, LogOut, ShieldCheck, UserCog } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import AppearanceMenu from '@/components/appearance-menu';
import AppearanceToggleTab from '@/components/appearance-tabs';
import { Breadcrumbs } from '@/components/breadcrumbs';
import {
    HeaderBar,
    HeaderHint,
    headerIconControl,
} from '@/components/header/header-bar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import LanguageSwitcher from '@/components/language-switcher';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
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
 * Below `lg` the rail is a menu that slides out over the page, so the bar
 * carries the logo itself, as Banij's own bar does, and on a phone it is one
 * row of icons, edge to edge: the three-way appearance switch becomes the
 * one-icon appearance menu there (mobile redesign, 2026-12-15).
 */
export function SupplierHeader({
    breadcrumbs = [],
    account,
}: {
    breadcrumbs?: BreadcrumbItemType[];
    account: SupplierAccount | null;
}) {
    const { t } = useTranslation();
    const { name } = usePage().props;
    const unread = account?.unread_notifications ?? 0;

    return (
        <HeaderBar>
            <div className="flex min-w-0 flex-1 items-center gap-1.5">
                {/* From `lg` the logo heads the rail instead. */}
                <div className="flex shrink-0 items-center pl-4 lg:hidden">
                    <Link
                        href={dashboard()}
                        prefetch
                        className="focus-visible:ring-ring/50 flex h-9 items-center rounded-lg focus-visible:ring-2 focus-visible:outline-hidden"
                    >
                        <AppLogoIcon
                            alt=""
                            aria-hidden="true"
                            className="h-6 w-auto max-w-18 object-left sm:h-8 sm:max-w-40"
                        />
                        <span className="sr-only">{name}</span>
                    </Link>
                </div>
                <SidebarTrigger className={`${headerIconControl} shrink-0`} />
                <div className="hidden min-w-0 md:block">
                    <Breadcrumbs breadcrumbs={breadcrumbs} />
                </div>
            </div>

            <div className="flex shrink-0 items-center pr-3 sm:gap-1.5 sm:pr-4 lg:pr-0">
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
                        className={`${headerIconControl} relative`}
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
                            <Bell aria-hidden="true" className="size-4" />
                            {unread > 0 && (
                                <span
                                    aria-hidden="true"
                                    className="bg-brand text-brand-foreground ring-background absolute -top-0.5 -right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[10px] leading-none font-semibold tabular-nums ring-2"
                                >
                                    {unread > 99 ? '99+' : unread}
                                </span>
                            )}
                        </Link>
                    </Button>
                </HeaderHint>

                <LanguageSwitcher />
                <AppearanceMenu className="sm:hidden" />
                <AppearanceToggleTab
                    iconOnly
                    className="hidden sm:inline-flex"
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
                            <UserCog aria-hidden="true" className="size-4" />
                        </Button>
                    </DropdownMenuTrigger>

                    <DropdownMenuContent
                        align="end"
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
