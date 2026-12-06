import { Link, usePage } from '@inertiajs/react';
import {
    FileText,
    MapPin,
    Package,
    Palette,
    Receipt,
    ShieldCheck,
    UserRound,
    Users,
} from 'lucide-react';
import type { PropsWithChildren } from 'react';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTranslation } from '@/hooks/use-translation';
import { cn, toUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { index as staff } from '@/routes/staff';
import { show as subscription } from '@/routes/subscription';
import { edit as billingAddress } from '@/routes/subscription/billing-address';
import { index as invoices } from '@/routes/subscription/invoices';
import { index as receipts } from '@/routes/subscription/receipts';
import type { NavItem } from '@/types';

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const { account } = usePage().props;
    const { t } = useTranslation();

    /*
     * Staff appears only when the account has staff to manage and this person
     * may manage them. A solo package, or a staff member who is not a manager,
     * sees no entry at all — not a greyed-out one, which reads as something
     * withheld rather than something the plan never included.
     */
    const sidebarNavItems: NavItem[] = [
        {
            title: t('common.settings.nav.profile'),
            href: edit(),
            icon: UserRound,
        },
        {
            title: t('common.settings.nav.security'),
            href: editSecurity(),
            icon: ShieldCheck,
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
                  },
                  /*
                   * Beside the package, and on the same terms. The activation
                   * invoice is issued when the payment is recorded, so an
                   * applicant who has not paid yet already has a document to
                   * read — and a screen only reachable by typing its address is
                   * not reachable.
                   */
                  {
                      title: t('common.settings.nav.invoices'),
                      href: invoices(),
                      icon: FileText,
                  },
                  /*
                   * And the receipts beside them: an invoice is what somebody
                   * is asked to pay, a receipt is the proof they did. The
                   * screen existed and nothing linked to it, which is the same
                   * as not having it.
                   */
                  {
                      title: t('common.settings.nav.receipts'),
                      href: receipts(),
                      icon: Receipt,
                  },
                  /*
                   * The address every online payment is made with: kept once,
                   * changed here.
                   */
                  {
                      title: t('common.settings.nav.billing_address'),
                      href: billingAddress(),
                      icon: MapPin,
                  },
              ]
            : []),
        ...(account?.allowsStaff && account.managesStaff
            ? [
                  {
                      title: t('common.settings.nav.staff'),
                      href: staff(),
                      icon: Users,
                  },
              ]
            : []),
        {
            title: t('common.settings.nav.appearance'),
            href: editAppearance(),
            icon: Palette,
        },
    ];

    /*
     * The same entries, in three plain groups so a long list reads at a glance:
     * who you are, what you pay, who you work with.
     */
    const groupOf = (item: NavItem) => {
        const url = toUrl(item.href);

        if (
            [
                toUrl(subscription()),
                toUrl(invoices()),
                toUrl(receipts()),
                toUrl(billingAddress()),
            ].includes(url)
        ) {
            return 'billing';
        }

        return url === toUrl(staff()) ? 'team' : 'account';
    };

    const groups = (['account', 'billing', 'team'] as const)
        .map((group) => ({
            group,
            items: sidebarNavItems.filter((item) => groupOf(item) === group),
        }))
        .filter(({ items }) => items.length > 0);

    const navLink = (item: NavItem, index: number) => {
        const current = isCurrentOrParentUrl(item.href);

        return (
            <Link
                key={`${toUrl(item.href)}-${index}`}
                href={item.href}
                // Marks the page you are on for a screen reader, which a
                // background colour alone does not (§33.9).
                aria-current={current ? 'page' : undefined}
                className={cn(
                    'focus-visible:ring-ring flex items-center gap-2.5 rounded-lg text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none',
                    'shrink-0 px-3 py-2 whitespace-nowrap lg:whitespace-normal',
                    current
                        ? 'bg-nav-active text-nav-active-foreground font-medium'
                        : 'text-muted-foreground hover:bg-accent hover:text-foreground',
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
                title={t('common.settings.title')}
                description={t('common.settings.description')}
            />

            <div className="flex flex-col gap-6 lg:flex-row lg:items-start lg:gap-8">
                {/*
                 * One menu that changes shape: a scrolling row of tabs on a
                 * phone, a grouped list in a card on a desktop. One list, so a
                 * screen reader hears each entry once.
                 */}
                <aside className="w-full lg:sticky lg:top-6 lg:w-60 lg:shrink-0">
                    <nav
                        className="lg:bg-card lg:text-card-foreground -mx-4 flex gap-1 overflow-x-auto border-b px-4 pb-3 lg:mx-0 lg:grid lg:gap-4 lg:overflow-visible lg:rounded-xl lg:border lg:p-3 lg:shadow-sm"
                        aria-label={t('common.settings.nav.label')}
                    >
                        {groups.map(({ group, items }) => (
                            <div
                                key={group}
                                className="contents lg:grid lg:gap-0.5"
                            >
                                <p className="text-muted-foreground hidden px-3 pb-1 text-[11px] font-semibold tracking-wider uppercase lg:block">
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
                <div className="min-w-0 flex-1 space-y-6 lg:max-w-3xl">
                    {children}
                </div>
            </div>
        </PageContainer>
    );
}
