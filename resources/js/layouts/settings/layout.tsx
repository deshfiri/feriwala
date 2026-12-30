import { Link, usePage } from '@inertiajs/react';
import { useRef, type PropsWithChildren } from 'react';
import {
    MapPin,
    Package,
    ShieldCheck,
    UserRound,
    Users,
} from '@/components/icons';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { useKeepInView } from '@/components/section-tabs';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useOpeningPath } from '@/hooks/use-opening-path';
import { useTranslation } from '@/hooks/use-translation';
import { cn, toUrl } from '@/lib/utils';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { index as staff } from '@/routes/staff';
import { show as subscription } from '@/routes/subscription';
import { edit as billingAddress } from '@/routes/subscription/billing-address';
import type { NavItem } from '@/types';

export type SettingsGroup = 'account' | 'billing' | 'team';

export type SettingsNavItem = NavItem & { group: SettingsGroup };

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { account } = usePage().props;
    const { t } = useTranslation();

    /*
     * Staff appears only when the account has staff to manage and this person
     * may manage them. A solo package, or a staff member who is not a manager,
     * sees no entry at all — not a greyed-out one, which reads as something
     * withheld rather than something the plan never included.
     */
    const sidebarNavItems: SettingsNavItem[] = [
        {
            title: t('common.settings.nav.profile'),
            href: edit(),
            icon: UserRound,
            group: 'account',
        },
        {
            title: t('common.settings.nav.security'),
            href: editSecurity(),
            icon: ShieldCheck,
            group: 'account',
        },

        /*
         * Shown to anyone with an account, activated or not. "What did I choose
         * and what will it cost" is a question an applicant asks before paying,
         * and an entry that appears only afterwards answers it too late.
         */
        ...(account
            ? [
                  {
                      title: t('common.settings.nav.package'),
                      href: subscription(),
                      icon: Package,
                      group: 'billing' as const,
                  },
                  // Invoices and receipts are under Finance in the sidebar (D68).
                  /*
                   * The address every online payment is made with: kept once,
                   * changed here.
                   */
                  {
                      title: t('common.settings.nav.billing_address'),
                      href: billingAddress(),
                      icon: MapPin,
                      group: 'billing' as const,
                  },
              ]
            : []),
        ...(account?.allowsStaff && account.managesStaff
            ? [
                  {
                      title: t('common.settings.nav.staff'),
                      href: staff(),
                      icon: Users,
                      group: 'team' as const,
                  },
              ]
            : []),
        /*
         * Appearance is not here: light, dark and system are in the top bar
         * on every page (owner, 2026-12-27).
         */
    ];

    return <SettingsFrame items={sidebarNavItems}>{children}</SettingsFrame>;
}

/**
 * The Settings page's frame in every panel: its title, the menu of its pages
 * and the page open now. The vendor panel passes its own entries.
 */
export function SettingsFrame({
    items: sidebarNavItems,
    children,
}: PropsWithChildren<{ items: SettingsNavItem[] }>) {
    const { isCurrentOrParentUrl } = useCurrentUrl();
    // The entry that was pressed is lit at once, not when its page has arrived.
    const opening = useOpeningPath();
    const { t } = useTranslation();

    /*
     * Below `xl` the menu is a row that scrolls sideways, and the page open now
     * (Staff, Billing address) can sit past the screen's edge: it is scrolled into
     * view, the row only, never the page. The layout stays mounted from one
     * settings page to the next, so the selector names the page.
     */
    const navRef = useRef<HTMLElement>(null);
    const at = (path?: string) =>
        sidebarNavItems.find((item) => isCurrentOrParentUrl(item.href, path));
    const currentItem = (opening && at(opening)) || at();

    useKeepInView(
        navRef,
        `[data-nav-key="${currentItem ? toUrl(currentItem.href) : ''}"]`,
    );

    const groups = (['account', 'billing', 'team'] as const)
        .map((group) => ({
            group,
            items: sidebarNavItems.filter((item) => item.group === group),
        }))
        .filter(({ items }) => items.length > 0);

    const navLink = (item: NavItem, index: number) => {
        const current = item === currentItem;

        return (
            <Link
                key={`${toUrl(item.href)}-${index}`}
                href={item.href}
                prefetch
                cacheFor="5s"
                data-nav-key={toUrl(item.href)}
                // Marks the page you are on for a screen reader, which a
                // background colour alone does not (§33.9).
                aria-current={current ? 'page' : undefined}
                className={cn(
                    'focus-visible:ring-ring flex items-center text-sm transition focus-visible:ring-2 focus-visible:outline-none',
                    'max-xl:shrink-0 max-xl:grow max-xl:snap-start max-xl:justify-center max-xl:gap-1.5 max-xl:rounded-md max-xl:px-3 max-xl:font-medium max-xl:whitespace-nowrap max-xl:focus-visible:ring-inset',
                    'xl:gap-2.5 xl:rounded-lg xl:px-3 xl:py-2',
                    current
                        ? 'max-xl:bg-background max-xl:text-foreground xl:bg-nav-active xl:text-nav-active-foreground max-xl:shadow-sm xl:font-semibold'
                        : 'text-muted-foreground hover:text-foreground xl:hover:bg-muted',
                )}
            >
                {item.icon && (
                    <item.icon className="size-4 shrink-0" aria-hidden />
                )}
                {item.title}
            </Link>
        );
    };

    return (
        <PageContainer>
            <PageHeader
                stays="settings-heading"
                title={t('common.settings.title')}
                description={t('common.settings.description')}
            />

            <div className="flex flex-col gap-4 sm:gap-6 xl:flex-row xl:items-start xl:gap-8">
                {/*
                 * One menu that changes shape: the grey switch every page's
                 * tabs are drawn as (`switch-look.ts`) on a phone, a tablet
                 * and a laptop beside the rail, a grouped list
                 * in a card from `xl`, where there is room for a third column
                 * (mobile redesign, 2026-12-15: beside the rail at 1024px the
                 * card left the form some 440px). One list, so a screen reader
                 * hears each entry once. The row snaps to a tab and draws no
                 * scrollbar, like every tab row.
                 */}
                <aside className="w-full xl:sticky xl:top-6 xl:w-60 xl:shrink-0">
                    <nav
                        ref={navRef}
                        data-stays="settings-menu"
                        className="max-xl:bg-muted xl:bg-card xl:text-card-foreground flex max-w-full snap-x scroll-px-1 gap-1 overflow-x-auto max-xl:h-9 max-xl:scrollbar-none max-xl:rounded-lg max-xl:p-1 sm:max-xl:w-fit xl:grid xl:gap-4 xl:overflow-visible xl:rounded-xl xl:border xl:p-3 xl:shadow-sm"
                        aria-label={t('common.settings.nav.label')}
                    >
                        {groups.map(({ group, items }) => (
                            <div
                                key={group}
                                className="contents xl:grid xl:gap-0.5"
                            >
                                <p className="text-muted-foreground hidden px-3 pb-1 text-xs font-semibold xl:block">
                                    {t(`common.settings.nav.groups.${group}`)}
                                </p>
                                {items.map((item, index) =>
                                    navLink(item, index),
                                )}
                            </div>
                        ))}
                    </nav>
                </aside>

                {/*
                 * Capped rather than full-width: a settings form is mostly text
                 * inputs, and an input stretched across a wide monitor is harder
                 * to fill in than a narrow one, not easier.
                 */}
                <div className="min-w-0 flex-1 space-y-4 sm:space-y-6 xl:max-w-3xl">
                    {children}
                </div>
            </div>
        </PageContainer>
    );
}
