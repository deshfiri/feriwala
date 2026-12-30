import {
    Building2,
    ClipboardList,
    GraduationCap,
    House,
    LayoutGrid,
    LifeBuoy,
    Settings,
    ShieldAlert,
    ShieldCheck,
    BookMarked,
    Wallet,
} from '@/components/icons';
import type { ReactNode } from 'react';
import { usePage } from '@inertiajs/react';
import { NotificationLink } from '@/components/notification-menu';
import { SupplierAccountBadge } from '@/components/supplier/supplier-account-badge';
import { SupplierAccountMenu } from '@/components/supplier/supplier-header';
import BalancePill from '@/components/wallet/balance-pill';
import { useTranslation } from '@/hooks/use-translation';
import { AppFrame } from '@/layouts/app/app-frame';
import { lockRestrictedEntries } from '@/lib/restrictions';
import { dashboard, restricted as accountStatus } from '@/routes/supplier';
import { index as addresses } from '@/routes/supplier/addresses';
import { index as allocations } from '@/routes/supplier/allocations';
import { index as fulfilment } from '@/routes/supplier/fulfilment';
import { create as kyc } from '@/routes/supplier/kyc';
import { index as learning } from '@/routes/supplier/learning';
import { index as listingLots } from '@/routes/supplier/listing-lots';
import { index as listings } from '@/routes/supplier/listings';
import { index as notifications } from '@/routes/supplier/notifications';
import { index as offers } from '@/routes/supplier/offers';
import { index as payables } from '@/routes/supplier/payables';
import { index as purchaseInvoices } from '@/routes/supplier/purchase-invoices';
import { index as payoutMethods } from '@/routes/supplier/payout-methods';
import { edit as profile } from '@/routes/supplier/profile';
import { edit as security } from '@/routes/supplier/security';
import { index as stock } from '@/routes/supplier/stock';
import { index as supportTickets } from '@/routes/supplier/support';
import { quickView, show as wallet } from '@/routes/supplier/wallet';
import { index as withdrawals } from '@/routes/supplier/withdrawals';
import type {
    BreadcrumbItem as BreadcrumbItemType,
    NavGroup,
    NavItem,
} from '@/types';

type SupplierAccount = {
    business_name: string;
    reference: string;
    status: string;
    status_label: string;
    operational: boolean;
    unread_notifications: number;
    /** Features staff have restricted, and when each ends (D137). */
    restrictions?: Array<{ feature: string; ends_at: string | null }>;
};

/**
 * The Supplier portal shell (D25). Drawn in the very frame Banij's admin and
 * Partner panels use ({@see AppFrame}: the same top bar, search, rail,
 * slide-out menu and page — 2026-12-15: "make the UI same to same, header to
 * the bottom") — one design system, not two — but every piece of *data*
 * behind it comes from the Supplier's own guard session (`supplierAccount`,
 * shared only for a `supplier` request) and its own route list, never
 * `useNavigation()`'s permission-scoped registry. A Client/Partner account
 * and a Supplier hold no navigation or session in common by construction,
 * not by convention this file could drift from. Search pages looks through
 * this same list, so it only ever offers the vendor's own pages.
 *
 * Operational entries (listings, products, rates, stock, payables, wallet,
 * payout methods, withdrawals) only appear once the Supplier is approved.
 * Hiding a link is a convenience — the server refuses the routes
 * regardless (`supplier.operational`).
 */
export default function SupplierLayout({
    children,
    breadcrumbs = [],
}: {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { t } = useTranslation();

    const page = usePage<{ supplierAccount?: SupplierAccount | null }>();
    const account = page.props.supplierAccount ?? null;

    // Suspended or closed: an applicant's menu, headed by the account's own
    // status. Every page but support leads there (D147, D148).
    const restricted = Boolean(page.props.panelRestriction);

    const unreadNotifications = account?.unread_notifications ?? 0;

    const operational = account?.operational === true;

    // A list's own pages (one listing, a new one, the wallet's movements) keep
    // its entry lit, as the Partner panel's lists do.
    const path = new URL(page.url ?? '/', 'http://localhost').pathname;
    const lit = (href: { url: string }) =>
        path === href.url || path.startsWith(`${href.url}/`);
    const entry = (
        title: string,
        href: { url: string; method: 'get' },
        icon?: NavItem['icon'],
    ): NavItem => ({ title, href, icon, isActive: lit(href) });

    /** A menu holding pages; with one page it is that page's own link. */
    const section = (
        title: string,
        icon: NavItem['icon'],
        items: NavItem[],
    ): NavItem[] => {
        if (items.length === 0) {
            return [];
        }

        // One page: a plain link that keeps the page's own name and icon.
        if (items.length === 1) {
            return [{ ...items[0], icon: items[0].icon ?? icon }];
        }

        return [{ title, href: items[0].href, icon, items }];
    };

    /*
     * Ordered as the Partner panel is (2026-12-25): the dashboard; then the
     * work, in the order it happens (products, the orders for them, the money
     * they earn, the business behind it all); and at the foot the Learning
     * Center and Settings. Notifications live behind the bell in the top bar.
     * Before approval only the application and Settings are open.
     */
    const groups: NavGroup[] = [
        {
            label: t('nav.groups.overview'),
            items: [
                restricted
                    ? entry(
                          t('account.panel_restricted.menu'),
                          accountStatus(),
                          ShieldAlert,
                      )
                    : entry(
                          t('supplier.nav.dashboard'),
                          dashboard(),
                          LayoutGrid,
                      ),
            ],
        },
        {
            label: t('nav.groups.workspace'),
            items: [
                ...section(
                    t('nav.groups.products'),
                    BookMarked,
                    operational
                        ? [
                              // One screen holds each product and its own rate.
                              entry(t('supplier.nav.products'), offers()),
                              entry(t('supplier.nav.listings'), listings()),
                              entry(
                                  t('supplier.nav.listing_lots'),
                                  listingLots(),
                              ),
                              entry(t('supplier.nav.stock'), stock()),
                          ]
                        : [],
                ),
                ...section(
                    t('nav.groups.orders'),
                    ClipboardList,
                    operational
                        ? [
                              entry(
                                  t('supplier.nav.allocations'),
                                  allocations(),
                              ),
                              entry(t('supplier.nav.fulfilment'), fulfilment()),
                          ]
                        : [],
                ),
                ...section(
                    t('nav.groups.finance'),
                    Wallet,
                    operational
                        ? [
                              entry(t('supplier.nav.wallet'), wallet()),
                              entry(t('supplier.nav.payables'), payables()),
                              entry(
                                  t('supplier.nav.purchase_invoices'),
                                  purchaseInvoices(),
                              ),
                              // Withdrawals hold the payout methods too, as the
                              // Partner panel's do: add one, then withdraw.
                              {
                                  ...entry(
                                      t('supplier.nav.withdrawals'),
                                      withdrawals(),
                                  ),
                                  isActive:
                                      lit(withdrawals()) ||
                                      lit(payoutMethods()),
                              },
                          ]
                        : [],
                ),
                ...section(t('nav.groups.business'), Building2, [
                    entry(t('supplier.nav.application'), kyc(), ShieldCheck),
                    ...(operational
                        ? [entry(t('supplier.nav.addresses'), addresses())]
                        : []),
                ]),
                // Support tickets with Banij, approved or not (D137).
                entry(t('nav.support'), supportTickets(), LifeBuoy),
            ],
        },
    ];

    const footer: NavItem[] = [
        // Videos from Banij for vendors, once approved (D112).
        ...(operational || restricted
            ? [entry(t('supplier.nav.learning'), learning(), GraduationCap)]
            : []),
        ...section(t('nav.groups.settings'), Settings, [
            entry(t('supplier.nav.profile'), profile()),
            entry(t('supplier.nav.security'), security()),
        ]),
    ];

    /*
     * A lock beside each entry whose page staff have restricted (D137). The
     * entry stays and still opens its page, which says what is restricted.
     */
    const lockRules: Array<[string, string[]]> = [
        [offers().url, ['price_modification', 'stock_management']],
        [listings().url, ['product_submission', 'product_modification']],
        [listingLots().url, ['product_submission', 'product_modification']],
        [stock().url, ['stock_management']],
        [withdrawals().url, ['withdrawal_requests']],
    ];
    const lockedFeatures = account?.restrictions ?? [];
    const lockedGroups: NavGroup[] = groups.map((group) => ({
        ...group,
        items: lockRestrictedEntries(group.items, lockedFeatures, lockRules),
    }));

    // Search finds the pinned entries too, under the group they belong to.
    const searchGroups: NavGroup[] = groups.map((group, index) =>
        index === groups.length - 1
            ? { ...group, items: [...group.items, ...footer] }
            : group,
    );

    /*
     * The bar has no cart; the bell goes straight to the notifications page
     * (vendor pages carry no list for a menu to show), with the same count.
     */
    return (
        <AppFrame
            breadcrumbs={breadcrumbs}
            mainId="supplier-main"
            skipLabel={t('supplier.nav.skip')}
            home={restricted ? accountStatus() : dashboard()}
            groups={lockedGroups}
            footer={footer}
            searchGroups={searchGroups}
            phoneTabs={[
                {
                    title: t('nav.tab_bar.home'),
                    icon: House,
                    pages: [dashboard(), accountStatus()],
                },
                {
                    title: t('nav.groups.orders'),
                    icon: ClipboardList,
                    pages: [allocations()],
                },
                {
                    title: t('nav.groups.products'),
                    icon: BookMarked,
                    pages: [offers()],
                },
                {
                    title: t('nav.groups.finance'),
                    icon: Wallet,
                    pages: [wallet()],
                },
            ]}
            accountCard={
                account ? <SupplierAccountBadge account={account} /> : null
            }
            tools={
                account?.operational ? (
                    <BalancePill
                        url={quickView.url()}
                        details={wallet()}
                        // Only where the bar has room for its words (owner, 2026-12-18).
                        className="hidden shrink-0 xl:block"
                    />
                ) : null
            }
            notifications={
                restricted ? null : (
                    <NotificationLink
                        href={notifications()}
                        unread={unreadNotifications}
                    />
                )
            }
            accountMenu={<SupplierAccountMenu account={account} />}
        >
            {children}
        </AppFrame>
    );
}
