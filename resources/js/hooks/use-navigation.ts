import { index as storeOrders } from '@/routes/store-orders';
import { index as unfinishedOrders } from '@/routes/store-orders/unfinished';
import { index as partnerSupport } from '@/routes/support';
import { index as adminSupport } from '@/routes/admin/support';
import { index as adminSupportSettings } from '@/routes/admin/support/settings';
import { index as adminSupportSavedReplies } from '@/routes/admin/support/saved-replies';
import { edit as adminSupportSignature } from '@/routes/admin/support/signature';
import { usePage } from '@inertiajs/react';
import {
    Activity,
    BadgeCheck,
    Banknote,
    BookMarked,
    Boxes,
    Bug,
    Building2,
    CalendarClock,
    ChartColumn,
    ClipboardList,
    Coins,
    Contact,
    Container,
    CreditCard,
    DatabaseBackup,
    Factory,
    Film,
    FolderTree,
    Gauge,
    GraduationCap,
    HandCoins,
    Handshake,
    HardDrive,
    History,
    Inbox,
    KeyRound,
    Landmark,
    Layers,
    LayoutGrid,
    Library,
    LifeBuoy,
    ListChecks,
    Mail,
    MapPin,
    Megaphone,
    MessageSquare,
    MessageSquareQuote,
    MonitorSmartphone,
    Network,
    Package,
    PackageCheck,
    PackageOpen,
    PackageReturn,
    PackageSearch,
    PackageSend,
    PackageX,
    Palette,
    PenLine,
    Percent,
    Receipt,
    ReceiptText,
    RefreshCw,
    Settings,
    ShieldAlert,
    ShieldCheck,
    ShoppingCart,
    SlidersHorizontal,
    Split,
    StockBoxes,
    Store,
    Tags,
    TicketPercent,
    Trash2,
    Undo2,
    UserCog,
    UserRound,
    Users,
    UsersRound,
    Wallet as WalletIcon,
    Warehouse,
    Weight,
} from '@/components/icons';

import { useTranslation } from '@/hooks/use-translation';
import { usePanelAccount } from '@/hooks/use-working-account';
import { lockRestrictedEntries } from '@/lib/restrictions';
import { dashboard } from '@/routes';
import { restricted as accountStatus } from '@/routes/account';
import { index as addresses } from '@/routes/addresses';
import { index as allocatedStock } from '@/routes/allocated-stock';
import {
    dashboard as adminDashboard,
    settings as settingsHub,
} from '@/routes/admin';
import { index as accountDirectory } from '@/routes/admin/accounts';
import { index as activationQueue } from '@/routes/admin/activations';
import { index as accountVerificationSettings } from '@/routes/admin/account-verification-settings';
import { index as contentLibrary } from '@/routes/admin/content-library';
import { index as partnerContentLibrary } from '@/routes/content-library';
import { index as productDeletionSettings } from '@/routes/admin/product-deletion-settings';
import { index as accountWithdrawals } from '@/routes/admin/account-withdrawals';
import { index as backups } from '@/routes/admin/backups';
import { edit as brandingSettings } from '@/routes/admin/branding';
import { edit as companyProfileSettings } from '@/routes/admin/company-profile';
import { index as systemHealth } from '@/routes/admin/system-health';
import { index as billingRules } from '@/routes/admin/billing';
import { index as productAttributes } from '@/routes/admin/catalog/attributes';
import { index as productBrands } from '@/routes/admin/catalog/brands';
import { index as productCategories } from '@/routes/admin/catalog/categories';
import { index as productCatalogue } from '@/routes/admin/catalog/products';
import { index as deliverySettings } from '@/routes/admin/delivery-settings';
import { index as depositRules } from '@/routes/admin/deposit-rules';
import { switches as paymentGateways } from '@/routes/admin/gateways';
import { index as activityLog } from '@/routes/admin/activity-log';
import { index as errorReports } from '@/routes/admin/error-reports';
import { index as stockAllocations } from '@/routes/admin/inventory/allocations';
import { index as stockAvailability } from '@/routes/admin/inventory/availability';
import { index as partnerStock } from '@/routes/admin/inventory/partner-stock';
import { index as stockReservations } from '@/routes/admin/inventory/reservations';
import { index as stockLevels } from '@/routes/admin/inventory/stock';
import { index as warehouses } from '@/routes/admin/inventory/warehouses';
import { index as kycQueue } from '@/routes/admin/kyc';
import { index as kycBatches } from '@/routes/admin/kyc/batch-builder';
import { index as fraudProtection } from '@/routes/admin/fraud-protection';
import {
    index as adminOrders,
    storefront as adminStorefrontOrders,
    wholesale as adminWholesaleOrders,
} from '@/routes/admin/orders';
import { index as undeliveredOrders } from '@/routes/admin/orders/undelivered';
import { index as adminPartnerPayables } from '@/routes/admin/partner-payables';
import { index as platformFees } from '@/routes/admin/platform-fees';
import { index as adminStorefrontProfits } from '@/routes/admin/storefront-profits';
import { index as packageCatalogue } from '@/routes/admin/packages';
import { index as paymentLog } from '@/routes/admin/payments';
import { index as adminRefunds } from '@/routes/admin/refunds';
import { index as referralCommissions } from '@/routes/admin/referral-commissions';
import { index as referralSettings } from '@/routes/admin/referral-settings';
import { index as adminCases } from '@/routes/admin/cases';
import { index as partnerCases } from '@/routes/cases';
import { index as myDamages } from '@/routes/damages';
import { index as roles } from '@/routes/admin/roles';
import { index as shipments } from '@/routes/admin/shipments';
import { index as courierSettings } from '@/routes/admin/courier';
import { analytics as learningAnalytics } from '@/routes/admin/learning-center';
import { index as learningCategories } from '@/routes/admin/learning-center/categories';
import { index as learningVideos } from '@/routes/admin/learning-center/videos';
import { index as notificationsIndex } from '@/routes/admin/notifications';
import { index as learningCenter } from '@/routes/learning';
import { index as smsSettings } from '@/routes/admin/sms';
import { index as platformStaffIndex } from '@/routes/admin/staff';
import { index as storageSettings } from '@/routes/admin/storage-settings';
import { index as supplierAllocations } from '@/routes/admin/supplier-allocations';
import { index as supplierApplications } from '@/routes/admin/suppliers';
import {
    supplierPagesFor,
    type SupplierPageSet,
} from '@/components/suppliers/supplier-page-tabs';
import { index as accountWallets } from '@/routes/admin/wallets';
import { index as storeUpdates } from '@/routes/admin/store-updates';
import { index as adminWebsites } from '@/routes/admin/websites';
import { index as websitePricing } from '@/routes/admin/website-pricing';
import { index as productsIndex, mine as myProducts } from '@/routes/catalog';
import { index as invoices } from '@/routes/subscription/invoices';
import { index as receipts } from '@/routes/subscription/receipts';
import { history as kycHistory } from '@/routes/kyc';
import { index as payoutMethods } from '@/routes/payout-methods';
import { edit as profileSettings } from '@/routes/profile';
import { index as businessCustomers } from '@/routes/customers';
import {
    index as businessOrders,
    storefront as businessStorefrontOrders,
    wholesale as businessWholesaleOrders,
} from '@/routes/orders';
import { index as referrals } from '@/routes/referrals';
import { edit as securitySettings } from '@/routes/security';
import { index as staffDirectory } from '@/routes/staff';
import { status as onboardingStatus } from '@/routes/onboarding';
import { show as subscription } from '@/routes/subscription';
import { show as wallet } from '@/routes/wallet';
import { go as websiteGo, index as websites } from '@/routes/websites';
import { index as wholesaleOrders } from '@/routes/wholesale/orders';
import { index as clientWithdrawals } from '@/routes/withdrawals';
import type { NavGroup, NavItem } from '@/types';

/** The icon each Vendor Finance page carries in the sidebar. */
const SUPPLIER_FINANCE_ICONS: Record<string, NavItem['icon']> = {
    payables: Coins,
    purchase_invoices: ReceiptText,
    wallets: WalletIcon,
    withdrawals: Banknote,
};

/**
 * Flatten nested sidebar branches for command-palette search.
 * The sidebar can stay grouped while every real destination remains searchable;
 * each page keeps the entry it sits under, which Search names beside it.
 */
function flattenNavItems(items: NavItem[]): NavItem[] {
    return items.flatMap((item) => {
        if (!item.items || item.items.length === 0) {
            return [item];
        }

        const menu = { title: item.title, icon: item.icon };

        return item.items.flatMap((child) =>
            child.items && child.items.length > 0
                ? flattenNavItems([child])
                : [{ ...child, menu }],
        );
    });
}

export function useNavigation(): {
    sidebarGroups: NavGroup[];
    /** Entries pinned to the foot of the sidebar (the Partner panel's Learning Center and Settings). */
    sidebarFooter: NavItem[];
    searchGroups: NavGroup[];
} {
    const page = usePage();
    const { t } = useTranslation();

    const permissions = page.props.permissions ?? {};
    const account = usePanelAccount();
    // Suspended or closed: the menu of setting up, headed by the account's own
    // status. Every page but support leads there (D147, D148).
    const restricted = Boolean(page.props.panelRestriction);

    // The one Returns, Exchanges & Damages workspace is for whoever may see any
    // of the three kinds of case (D35).
    // Prices are the billing permission's; the rest is delivery settings'.
    const canSeeDelivery = Boolean(
        permissions['delivery_settings.view'] || permissions['payment.view'],
    );
    const canWorkCases = Boolean(
        permissions['return.view'] ||
        permissions['exchange.view'] ||
        permissions['damage.view'],
    );

    const active = account?.status === 'active';
    const buys = Boolean(
        account?.allowsWholesale || account?.allowsPartnerSelling,
    );

    /*
     * The Partner sidebar, laid out like the admin panel's: a few sections,
     * each with its icon, opening onto the pages inside it. Every page is still
     * one real, authorised destination; a section with nothing in it is not
     * shown, and a section with one page is a plain link to it. The cart is
     * not here — it sits in the top bar beside the wallet quick view.
     */
    const section = (
        title: string,
        icon: NavItem['icon'],
        items: NavItem[],
    ): NavItem[] => {
        if (items.length === 0) {
            return [];
        }

        // One page: a plain link that keeps the page's own, more specific name.
        if (items.length === 1) {
            return [{ ...items[0], icon: items[0].icon ?? icon }];
        }

        return [
            {
                title,
                href: items[0].href,
                icon,
                items: items.map(
                    ({
                        title: label,
                        href,
                        icon: own,
                        isActive,
                        badge,
                        locked,
                    }) => ({
                        title: label,
                        href,
                        icon: own,
                        ...(isActive !== undefined ? { isActive } : {}),
                        ...(badge !== undefined ? { badge } : {}),
                        ...(locked !== undefined ? { locked } : {}),
                    }),
                ),
            },
        ];
    };

    // Where the Partner is, for the entries that are sections of one page.
    const partnerHere = new URL(page.url ?? '/', 'http://localhost');
    const partnerPath = partnerHere.pathname;
    // Each order list has its own address, and an order opens beneath it.
    const onPartnerList = (href: string) =>
        partnerPath === href || partnerPath.startsWith(`${href}/`);
    const onStoreOrders = onPartnerList(businessStorefrontOrders().url);
    const onWholesaleOrders = onPartnerList(businessWholesaleOrders().url);
    const wholesaleOnly = account?.sellsToCustomers === false;

    const partnerItems = (from: NavItem[], drop: string[] = []): NavItem[] =>
        from.filter((item) => !drop.includes(item.title));

    /*
     * Until the business is activated only setting up is open (D109): the
     * stepper, the package and its invoices, support and the person's own
     * settings. The routes refuse everything else either way; this keeps the
     * sidebar from offering doors that only lead back to the stepper.
     */
    const settingUp = restricted || account?.isActivated === false;
    const settingsItems: NavItem[] = [
        {
            title: t('nav.profile'),
            href: profileSettings(),
            icon: UserRound,
        },
        {
            title: t('nav.security'),
            href: securitySettings(),
            icon: ShieldCheck,
        },
        // Appearance is in the top bar on every page (owner, 2026-12-27).
    ];
    const setupGroups: NavGroup[] =
        account === null || account === undefined
            ? []
            : [
                  {
                      label: t('nav.groups.workspace'),
                      items: [
                          ...section(t('nav.groups.business'), Building2, [
                              {
                                  title: t('nav.subscription'),
                                  href: subscription(),
                                  icon: CreditCard,
                              },
                              {
                                  title: t('package.documents.title'),
                                  href: invoices(),
                                  icon: Receipt,
                              },
                          ]),
                          ...(account.managesSupport
                              ? [
                                    {
                                        title: t('nav.support'),
                                        href: partnerSupport(),
                                        icon: LifeBuoy,
                                    },
                                ]
                              : []),
                          ...(restricted
                              ? [
                                    {
                                        title: t('nav.learning_center'),
                                        href: learningCenter(),
                                        icon: GraduationCap,
                                        footer: true,
                                    },
                                ]
                              : []),
                          ...section(
                              t('nav.groups.settings'),
                              Settings,
                              settingsItems,
                          ).map((item) => ({ ...item, footer: true })),
                      ],
                  },
              ];

    const tradingGroups: NavGroup[] =
        account === null || account === undefined
            ? []
            : [
                  {
                      label: t('nav.groups.workspace'),
                      items: [
                          ...section(t('nav.groups.products'), BookMarked, [
                              ...(buys
                                  ? [
                                        {
                                            title: t('nav.browse_products'),
                                            href: productsIndex(),
                                            icon: BookMarked,
                                        },
                                        // Stock kept to sell from a website: only
                                        // with Partner Selling (D136).
                                        ...(account.allowsPartnerSelling
                                            ? [
                                                  {
                                                      title: t(
                                                          'nav.my_products',
                                                      ),
                                                      href: myProducts(),
                                                      icon: BookMarked,
                                                  },
                                              ]
                                            : []),
                                    ]
                                  : []),
                              // The damaged items this Partner bears the loss for (D35).
                              ...(account.viewsOrders &&
                              (account.allowsWebsites || account.hasWebsites)
                                  ? [
                                        {
                                            title: t('nav.my_damages'),
                                            href: myDamages(),
                                            icon: PackageX,
                                        },
                                    ]
                                  : []),
                              ...(account.holdsAllocatedStock
                                  ? [
                                        {
                                            title: t('nav.allocated_stock'),
                                            href: allocatedStock(),
                                            icon: PackageCheck,
                                        },
                                    ]
                                  : []),
                          ]),
                          // What Banij released for the products it may use (D90),
                          // only with the Content Library in the package (D136).
                          ...(buys && account.allowsContentLibrary
                              ? [
                                    {
                                        title: t('nav.content_library'),
                                        href: partnerContentLibrary(),
                                        icon: Library,
                                        isActive: onPartnerList(
                                            partnerContentLibrary().url,
                                        ),
                                    },
                                ]
                              : []),
                          ...section(
                              t('nav.groups.orders'),
                              ClipboardList,
                              partnerItems(
                                  [
                                      // Every order from every source, and the people who
                                      // placed them (D29).
                                      ...(account.viewsOrders
                                          ? [
                                                // As in the admin panel: one list, its two sections beside it.
                                                // Not for a business that only buys at wholesale (owner,
                                                // 2026-12-30): its wholesale orders are all it has.
                                                ...(!wholesaleOnly
                                                    ? [
                                                          {
                                                              title: t(
                                                                  'nav.all_orders',
                                                              ),
                                                              href: businessOrders(),
                                                              icon: ClipboardList,
                                                              isActive:
                                                                  partnerPath ===
                                                                  businessOrders()
                                                                      .url,
                                                          },
                                                      ]
                                                    : []),
                                                ...(account.allowsWebsites ||
                                                account.hasWebsites
                                                    ? [
                                                          {
                                                              title: t(
                                                                  'nav.store_orders',
                                                              ),
                                                              href: businessStorefrontOrders(),
                                                              icon: Store,
                                                              isActive:
                                                                  onStoreOrders,
                                                          },
                                                      ]
                                                    : []),
                                                ...(account.allowsWholesale ||
                                                account.hasWholesaleOrders ||
                                                wholesaleOnly
                                                    ? [
                                                          {
                                                              title: t(
                                                                  'nav.wholesale_orders',
                                                              ),
                                                              href: businessWholesaleOrders(),
                                                              icon: PackageOpen,
                                                              isActive:
                                                                  onWholesaleOrders,
                                                          },
                                                      ]
                                                    : []),
                                            ]
                                          : []),
                                      // Without the one order list, the wholesale orders' own page.
                                      ...((account.allowsWholesale ||
                                          account.hasWholesaleOrders) &&
                                      !account.viewsOrders
                                          ? [
                                                {
                                                    title: t(
                                                        'nav.wholesale_orders',
                                                    ),
                                                    href: wholesaleOrders(),
                                                    icon: PackageOpen,
                                                },
                                            ]
                                          : []),
                                      ...(account.allowsWebsites ||
                                      account.hasWebsites
                                          ? [
                                                {
                                                    title: t('nav.websites'),
                                                    href: websites(),
                                                    icon: MonitorSmartphone,
                                                },
                                                // Without the one order list, the storefront orders' own page.
                                                ...(!account.viewsOrders
                                                    ? [
                                                          {
                                                              title: t(
                                                                  'nav.store_orders',
                                                              ),
                                                              href: storeOrders(),
                                                              icon: Store,
                                                          },
                                                      ]
                                                    : []),
                                            ]
                                          : []),
                                      // Returns and exchanges the Partner asked for (D35).
                                      ...(account.viewsOrders &&
                                      (account.allowsWebsites ||
                                          account.hasWebsites)
                                          ? [
                                                {
                                                    title: t(
                                                        'nav.returns_exchanges',
                                                    ),
                                                    href: partnerCases(),
                                                    icon: PackageReturn,
                                                },
                                            ]
                                          : []),
                                      // Carts left at checkout, last in Orders (owner, 2026-12-22).
                                      ...(account.allowsWebsites ||
                                      account.hasWebsites
                                          ? [
                                                {
                                                    title: t(
                                                        'nav.unfinished_orders',
                                                    ),
                                                    href: unfinishedOrders(),
                                                    icon: ShoppingCart,
                                                },
                                            ]
                                          : []),
                                      // No Connected stores entry: owners no longer connect
                                      // stores themselves (D30). My Websites is the one
                                      // place they manage websites.
                                  ],
                                  [t('nav.websites')],
                              ),
                          ),
                          // The people who placed the orders: a section of its own, after Orders.
                          // Website customers, so only with Partner Selling or a website (D136).
                          ...(account.viewsOrders &&
                          (account.allowsPartnerSelling || account.hasWebsites)
                              ? [
                                    {
                                        title: t('nav.customers'),
                                        href: businessCustomers(),
                                        icon: Contact,
                                    },
                                ]
                              : []),
                          // Websites: managing each one (its settings), and the
                          // day-to-day pages kept out of Manage website (D68).
                          // Manage website is here when the package includes a
                          // website (D125); a package without one shows nothing of
                          // it (D136). The day-to-day pages join it once Banij has
                          // set one up, and a website already there stays.
                          ...(!account.hasWebsites && !account.allowsWebsites
                              ? []
                              : !account.hasWebsites
                                ? [
                                      // My Websites with Manage website inside,
                                      // as always, even with only the one page.
                                      {
                                          title: t('nav.websites'),
                                          href: websites(),
                                          icon: MonitorSmartphone,
                                          items: [
                                              {
                                                  title: t(
                                                      'nav.manage_websites',
                                                  ),
                                                  href: websites(),
                                                  icon: MonitorSmartphone,
                                                  isActive:
                                                      partnerPath ===
                                                      websites().url,
                                              },
                                          ],
                                      },
                                  ]
                                : section(
                                      t('nav.websites'),
                                      MonitorSmartphone,
                                      [
                                          {
                                              title: t('nav.manage_websites'),
                                              // Straight into the website last worked
                                              // on; its page switches websites and
                                              // leads to the full list.
                                              href: websiteGo('manage'),
                                              icon: MonitorSmartphone,
                                              isActive:
                                                  partnerPath ===
                                                      websites().url ||
                                                  (/^\/websites\/[^/]+/.test(
                                                      partnerPath,
                                                  ) &&
                                                      !/^\/websites\/[^/]+\/(products|coupons|messages)/.test(
                                                          partnerPath,
                                                      )),
                                          },
                                          {
                                              title: t('nav.website_products'),
                                              href: websiteGo('products'),
                                              icon: BookMarked,
                                              isActive:
                                                  /^\/websites\/[^/]+\/products/.test(
                                                      partnerPath,
                                                  ),
                                          },
                                          {
                                              title: t('nav.website_coupons'),
                                              href: websiteGo('coupons'),
                                              icon: TicketPercent,
                                              isActive:
                                                  /^\/websites\/[^/]+\/coupons/.test(
                                                      partnerPath,
                                                  ),
                                          },
                                          {
                                              title: t('nav.website_messages'),
                                              href: websiteGo('messages'),
                                              icon: Mail,
                                              isActive:
                                                  /^\/websites\/[^/]+\/messages/.test(
                                                      partnerPath,
                                                  ),
                                          },
                                      ],
                                  )),
                          ...section(t('nav.groups.finance'), WalletIcon, [
                              ...(active
                                  ? [
                                        {
                                            title: t('nav.wallet'),
                                            href: wallet(),
                                            icon: WalletIcon,
                                            // Its top-ups, movements and payables are pages of it.
                                            isActive:
                                                partnerPath === wallet().url ||
                                                partnerPath.startsWith(
                                                    `${wallet().url}/`,
                                                ),
                                        },
                                        // Withdrawals hold the payout methods too: add one, then withdraw.
                                        {
                                            title: t('withdrawal.erp.title'),
                                            href: clientWithdrawals(),
                                            icon: Banknote,
                                            isActive:
                                                partnerPath ===
                                                    clientWithdrawals().url ||
                                                partnerPath.startsWith(
                                                    `${clientWithdrawals().url}/`,
                                                ) ||
                                                partnerPath ===
                                                    payoutMethods().url,
                                        },
                                    ]
                                  : []),
                              // Invoices and receipts, one page with a tab each (D68).
                              {
                                  title: t('package.documents.title'),
                                  href: invoices(),
                                  icon: Receipt,
                                  isActive: [
                                      invoices().url,
                                      receipts().url,
                                  ].some(
                                      (href) =>
                                          partnerPath === href ||
                                          partnerPath.startsWith(`${href}/`),
                                  ),
                              },
                          ]),
                          ...section(t('nav.groups.business'), Building2, [
                              {
                                  title: t('nav.verification'),
                                  href: kycHistory(),
                                  icon: ShieldCheck,
                              },
                              {
                                  title: t('nav.subscription'),
                                  href: subscription(),
                                  icon: CreditCard,
                              },
                              ...(account.viewsReferrals
                                  ? [
                                        {
                                            title: t('nav.referrals'),
                                            href: referrals(),
                                            icon: Network,
                                        },
                                    ]
                                  : []),
                              ...(account.managesStaff
                                  ? [
                                        {
                                            title: t('nav.staff'),
                                            href: staffDirectory(),
                                            icon: Users,
                                        },
                                    ]
                                  : []),
                              ...(active
                                  ? [
                                        {
                                            title: t('nav.addresses'),
                                            href: addresses(),
                                            icon: MapPin,
                                        },
                                    ]
                                  : []),
                          ]),
                          ...(account.managesSupport
                              ? [
                                    {
                                        title: t('nav.support'),
                                        href: partnerSupport(),
                                        icon: LifeBuoy,
                                    },
                                ]
                              : []),
                          /*
                           * Learning videos from Banij, for every member of every
                           * account, and Settings: both pinned to the foot of the
                           * Partner sidebar (decided 2026-12-15).
                           */
                          {
                              title: t('nav.learning_center'),
                              href: learningCenter(),
                              icon: GraduationCap,
                              footer: true,
                          },
                          ...section(
                              t('nav.groups.settings'),
                              Settings,
                              partnerItems(
                                  [
                                      {
                                          title: t('nav.profile'),
                                          href: profileSettings(),
                                          icon: UserRound,
                                      },
                                      {
                                          title: t('nav.security'),
                                          href: securitySettings(),
                                          icon: ShieldCheck,
                                      },
                                      // One Support entry: the partner's tickets with Banij.
                                      ...(account.managesSupport
                                          ? [
                                                {
                                                    title: t('nav.support'),
                                                    href: partnerSupport(),
                                                    icon: LifeBuoy,
                                                },
                                            ]
                                          : []),
                                  ],
                                  [t('nav.support')],
                              ),
                          ).map((item) => ({ ...item, footer: true })),
                      ],
                  },
              ];
    const partnerGroups: NavGroup[] = settingUp ? setupGroups : tradingGroups;

    /*
     * Supplier Management's lines. "Products & Offers" and "Payments" each
     * stand for several pages, reached by tabs on the page
     * (components/suppliers/supplier-page-tabs.tsx); the line stays lit on
     * any of them and opens the first this person may see.
     */
    const currentLocation = new URL(page.url ?? '/', 'http://localhost');
    const currentPath = currentLocation.pathname;
    // The order list and each of its two lists, each at its own address.
    const onOrderList = currentPath === adminOrders().url;
    const supplierSet = (
        set: SupplierPageSet,
        title: string,
        icon: NavItem['icon'],
    ): NavItem[] => {
        const pages = supplierPagesFor(set, permissions);

        return pages.length === 0
            ? []
            : [
                  {
                      title,
                      href: pages[0].href,
                      icon,
                      isActive: pages.some(
                          (candidate) =>
                              currentPath === candidate.href ||
                              currentPath.startsWith(`${candidate.href}/`),
                      ),
                  },
              ];
    };
    const supplierChildren: NavItem[] = [
        ...(permissions['supplier.view']
            ? [
                  {
                      title: t('nav.suppliers'),
                      href: supplierApplications(),
                      icon: UsersRound,
                  },
              ]
            : []),
        ...supplierSet('products', t('nav.supplier_products'), PackageSearch),
        ...(permissions['supplier_pricing.view']
            ? [
                  {
                      title: t('nav.allocations'),
                      href: supplierAllocations(),
                      icon: Split,
                  },
              ]
            : []),
    ];

    /*
     * Finance, in one place (D61): what Partners pay and are paid, and what
     * Suppliers are owed and paid, each its own section. Every page is one
     * real destination, lit on its own pages and the pages beneath them.
     */
    const lit = (href: string) =>
        currentPath === href || currentPath.startsWith(`${href}/`);
    const partnerFinance: NavItem[] = [
        ...(permissions['payment.view']
            ? [
                  {
                      title: t('nav.payments'),
                      href: paymentLog(),
                      icon: CreditCard,
                  },
                  {
                      title: t('refunds.nav'),
                      href: adminRefunds(),
                      icon: Undo2,
                  },
              ]
            : []),
        ...(permissions['wallet.view']
            ? [
                  {
                      title: t('nav.wallets_short'),
                      href: accountWallets(),
                      icon: WalletIcon,
                  },
                  {
                      title: t('payables.nav'),
                      href: adminPartnerPayables(),
                      icon: Coins,
                  },
              ]
            : []),
        ...(permissions['withdrawal.view']
            ? [
                  {
                      title: t('nav.withdrawals'),
                      href: accountWithdrawals(),
                      icon: Banknote,
                  },
              ]
            : []),
    ];
    const supplierFinance: NavItem[] = supplierPagesFor(
        'payments',
        permissions,
    ).map((tab) => ({
        title: t(`nav.supplier_tabs.${tab.key}`),
        href: tab.href,
        icon: SUPPLIER_FINANCE_ICONS[tab.key],
        isActive: lit(tab.href),
    }));
    const financeSections: NavItem[] = [
        ...(partnerFinance.length > 0
            ? [
                  {
                      title: t('nav.sections.partner_finance'),
                      href: partnerFinance[0].href,
                      items: partnerFinance,
                      icon: Handshake,
                  },
              ]
            : []),
        ...(supplierFinance.length > 0
            ? [
                  {
                      title: t('nav.sections.supplier_finance'),
                      href: supplierFinance[0].href,
                      items: supplierFinance,
                      icon: Landmark,
                  },
              ]
            : []),
        // From partners and vendors both, so in neither section.
        ...(permissions['report.view']
            ? [
                  {
                      title: t('platform_fee.report.title'),
                      href: platformFees(),
                      icon: Percent,
                  },
              ]
            : []),
    ];

    const sidebarGroups: NavGroup[] = [
        {
            label: t('nav.groups.overview'),
            items: [
                restricted
                    ? {
                          title: t('account.panel_restricted.menu'),
                          href: accountStatus(),
                          icon: ShieldAlert,
                      }
                    : settingUp
                      ? {
                            title: t('nav.account_setup'),
                            href: onboardingStatus(),
                            icon: ListChecks,
                        }
                      : {
                            title: t('nav.dashboard'),
                            href: account ? dashboard() : adminDashboard(),
                            icon: LayoutGrid,
                        },
            ],
        },
        ...partnerGroups,
        /*
         * Administration, in sections a person scans by what they are doing:
         * selling, products, partners, support, money, suppliers, the system.
         * A section with nothing this person may open is left out.
         */
        {
            label: t('nav.groups.sales'),
            items: [
                ...(permissions['order.view'] || canWorkCases
                    ? [
                          {
                              title: t('nav.sections.orders'),
                              href: permissions['order.view']
                                  ? adminOrders()
                                  : adminCases(),
                              icon: ClipboardList,
                              items: [
                                  ...(permissions['order.view']
                                      ? [
                                            // One list for every order, in two sections:
                                            // storefront orders and wholesale orders.
                                            {
                                                title: t('nav.all_orders'),
                                                href: adminOrders(),
                                                icon: ClipboardList,
                                                isActive: onOrderList,
                                            },
                                            {
                                                title: t('nav.store_orders'),
                                                href: adminStorefrontOrders(),
                                                icon: Store,
                                                isActive:
                                                    currentPath.startsWith(
                                                        adminStorefrontOrders()
                                                            .url,
                                                    ),
                                            },
                                            {
                                                title: t(
                                                    'nav.wholesale_orders',
                                                ),
                                                href: adminWholesaleOrders(),
                                                icon: PackageOpen,
                                                isActive:
                                                    currentPath.startsWith(
                                                        adminWholesaleOrders()
                                                            .url,
                                                    ),
                                            },
                                            // Every order that did not reach its customer (D56).
                                            {
                                                title: t(
                                                    'nav.undelivered_orders',
                                                ),
                                                href: undeliveredOrders(),
                                                icon: PackageX,
                                            },
                                        ]
                                      : []),
                                  // One entry for returns, exchanges and damages (D35):
                                  // the queue itself shows only the kinds this person may see.
                                  ...(canWorkCases
                                      ? [
                                            {
                                                title: t('nav.cases'),
                                                href: adminCases(),
                                                icon: PackageReturn,
                                            },
                                        ]
                                      : []),
                              ],
                          },
                      ]
                    : []),

                ...(permissions['courier.view'] || canSeeDelivery
                    ? [
                          {
                              title: t('nav.sections.shipments_delivery'),
                              href: permissions['courier.view']
                                  ? shipments()
                                  : deliverySettings(),
                              icon: PackageSend,
                              items: [
                                  ...(permissions['courier.view']
                                      ? [
                                            {
                                                title: t('nav.shipments'),
                                                href: shipments(),
                                                icon: PackageSend,
                                            },
                                        ]
                                      : []),
                                  ...(canSeeDelivery
                                      ? [
                                            {
                                                title: t(
                                                    'nav.delivery_settings',
                                                ),
                                                href: deliverySettings(),
                                                icon: Weight,
                                            },
                                        ]
                                      : []),
                              ],
                          },
                      ]
                    : []),

                ...(permissions['website.view']
                    ? [
                          {
                              title: t('nav.sections.websites'),
                              href: adminWebsites(),
                              icon: MonitorSmartphone,
                              items: [
                                  {
                                      title: t('nav.partner_websites'),
                                      href: adminWebsites(),
                                      icon: MonitorSmartphone,
                                  },
                                  {
                                      title: t('nav.store_updates'),
                                      href: storeUpdates(),
                                      icon: RefreshCw,
                                  },
                              ],
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.groups.products_stock'),
            items: [
                ...(permissions['catalog.view']
                    ? [
                          {
                              title: t('nav.sections.catalogue'),
                              href: productCatalogue(),
                              icon: BookMarked,
                              items: [
                                  {
                                      title: t('nav.products'),
                                      href: productCatalogue(),
                                      icon: BookMarked,
                                  },
                                  {
                                      title: t('nav.product_categories'),
                                      href: productCategories(),
                                      icon: FolderTree,
                                  },
                                  {
                                      title: t('nav.brands'),
                                      href: productBrands(),
                                      icon: Tags,
                                  },
                                  {
                                      title: t('nav.attributes'),
                                      href: productAttributes(),
                                      icon: SlidersHorizontal,
                                  },
                              ],
                          },
                      ]
                    : []),

                ...(permissions['inventory.view']
                    ? [
                          {
                              title: t('nav.sections.inventory'),
                              href: stockLevels(),
                              icon: StockBoxes,
                              items: [
                                  {
                                      title: t('nav.stock'),
                                      href: stockLevels(),
                                      icon: Boxes,
                                  },
                                  {
                                      title: t('nav.warehouses'),
                                      href: warehouses(),
                                      icon: Warehouse,
                                  },
                                  {
                                      title: t('nav.partner_stock'),
                                      href: partnerStock(),
                                      icon: Container,
                                  },
                                  {
                                      title: t('nav.reservations'),
                                      href: stockReservations(),
                                      icon: CalendarClock,
                                  },
                                  {
                                      title: t('nav.availability'),
                                      href: stockAvailability(),
                                      icon: Gauge,
                                  },
                                  {
                                      title: t('nav.allocations'),
                                      href: stockAllocations(),
                                      icon: Split,
                                  },
                              ],
                          },
                      ]
                    : []),

                // Its own entry: content is released to Products from here, but
                // it is a library of its own, not part of the catalogue.
                ...(permissions['content_library.view']
                    ? [
                          {
                              title: t('nav.content_library'),
                              href: contentLibrary(),
                              icon: Library,
                              // A product and the upload form open beneath it.
                              isActive:
                                  currentPath === contentLibrary().url ||
                                  currentPath.startsWith(
                                      `${contentLibrary().url}/`,
                                  ),
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.groups.partners'),
            items: [
                // Partner Management (D61): the directory, activation approvals
                // and KYC review. Adding a Partner is a button on the Partners
                // page; KYC batches are settings; deletion requests are no
                // longer offered here, though their pages still work.
                ...(permissions['account.view'] || permissions['kyc.view']
                    ? [
                          {
                              title: t('nav.sections.partner_management'),
                              href: permissions['account.view']
                                  ? accountDirectory()
                                  : kycQueue(),
                              icon: Building2,
                              items: [
                                  ...(permissions['account.view']
                                      ? [
                                            {
                                                title: t('nav.partners'),
                                                href: accountDirectory(),
                                                icon: Users,
                                            },
                                            {
                                                title: t(
                                                    'nav.activation_approvals',
                                                ),
                                                href: activationQueue(),
                                                icon: BadgeCheck,
                                            },
                                        ]
                                      : []),
                                  ...(permissions['kyc.view']
                                      ? [
                                            {
                                                title: t('nav.kyc_review'),
                                                href: kycQueue(),
                                                icon: ShieldCheck,
                                            },
                                        ]
                                      : []),
                              ],
                          },
                      ]
                    : []),

                // Everything about suppliers under one entry, beside Partners.
                // Pages that belong together share a line here and tabs on the page.
                ...(supplierChildren.length > 0
                    ? [
                          {
                              title: t('nav.sections.supplier_management'),
                              href: supplierChildren[0].href,
                              icon: Factory,
                              items: supplierChildren,
                          },
                      ]
                    : []),

                ...(financeSections.length > 0
                    ? [
                          {
                              title: t('nav.sections.finance'),
                              href: financeSections[0].href,
                              icon: WalletIcon,
                              items: financeSections,
                          },
                      ]
                    : []),

                // Subscription packages are sold and assigned day to day, so
                // they keep a door of their own beside the Settings hub.
                ...(permissions['package.view']
                    ? [
                          {
                              title: t('nav.packages'),
                              href: packageCatalogue(),
                              icon: Package,
                          },
                      ]
                    : []),

                // One page: a plain link, not a section holding one line.
                ...(permissions['referral.view']
                    ? [
                          {
                              title: t('nav.referral_commissions'),
                              href: referralCommissions(),
                              icon: Network,
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.groups.support'),
            items: [
                // Partner support tickets: the queue, an agent's own email
                // signature, and (for supervisors) the settings.
                ...(permissions['support.view']
                    ? [
                          {
                              title: t('nav.support_tickets'),
                              href: adminSupport(),
                              icon: LifeBuoy,
                              ...(permissions['support.create'] ||
                              permissions['support.manage_settings']
                                  ? {
                                        items: [
                                            {
                                                // Not "Support tickets" twice: the
                                                // section and its first page never
                                                // share one name (2026-12-18).
                                                title: t('nav.all_tickets'),
                                                href: adminSupport(),
                                                icon: Inbox,
                                            },
                                            ...(permissions['support.create']
                                                ? [
                                                      {
                                                          title: t(
                                                              'nav.support_saved_replies',
                                                          ),
                                                          href: adminSupportSavedReplies(),
                                                          icon: MessageSquareQuote,
                                                      },
                                                      {
                                                          title: t(
                                                              'nav.support_signature',
                                                          ),
                                                          href: adminSupportSignature(),
                                                          icon: PenLine,
                                                      },
                                                  ]
                                                : []),
                                            ...(permissions[
                                                'support.manage_settings'
                                            ]
                                                ? [
                                                      {
                                                          title: t(
                                                              'nav.support_settings',
                                                          ),
                                                          href: adminSupportSettings(),
                                                          icon: Settings,
                                                      },
                                                  ]
                                                : []),
                                        ],
                                    }
                                  : {}),
                          },
                      ]
                    : []),

                // What Banij tells its partners and its vendors by email, SMS
                // and the bell, each list managed on its own (2026-12-18).
                ...(permissions['notification.view']
                    ? [
                          {
                              title: t('nav.notifications_menu'),
                              href: notificationsIndex('partners'),
                              icon: Megaphone,
                              items: [
                                  // Each stays chosen while one of its notifications is open.
                                  {
                                      title: t('nav.partner_notifications'),
                                      href: notificationsIndex('partners'),
                                      icon: Megaphone,
                                      isActive: onPartnerList(
                                          notificationsIndex('partners').url,
                                      ),
                                  },
                                  {
                                      title: t('nav.vendor_notifications'),
                                      href: notificationsIndex('vendors'),
                                      icon: Megaphone,
                                      isActive: onPartnerList(
                                          notificationsIndex('vendors').url,
                                      ),
                                  },
                              ],
                          },
                      ]
                    : []),

                // Learning videos for every Partner: videos, categories, analytics.
                ...(permissions['learning_center.view']
                    ? [
                          {
                              title: t('nav.learning_center'),
                              href: learningVideos(),
                              icon: GraduationCap,
                              items: [
                                  {
                                      title: t('nav.learning_videos'),
                                      href: learningVideos(),
                                      icon: Film,
                                  },
                                  {
                                      title: t('nav.learning_categories'),
                                      href: learningCategories(),
                                      icon: FolderTree,
                                  },
                                  {
                                      title: t('nav.learning_analytics'),
                                      href: learningAnalytics(),
                                      icon: ChartColumn,
                                  },
                              ],
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.groups.system'),
            items: [
                // Every configuration screen lives behind this one entry (and is
                // searchable from the command palette), so none of them is
                // repeated in a group below. Gated on every permission the hub
                // itself filters its cards by.
                ...(permissions['kyc_batch.view'] ||
                permissions['payment.view'] ||
                permissions['wallet.view'] ||
                permissions['withdrawal.view'] ||
                permissions['website.manage_settings'] ||
                permissions['referral.view_settings'] ||
                permissions['package.view'] ||
                // Coupons are a card on the hub, not a finance entry (owner, 2026-12-25).
                permissions['coupon.view'] ||
                permissions['account.manage_settings'] ||
                permissions['catalog.view'] ||
                permissions['sms.view'] ||
                permissions['courier.manage_integrations'] ||
                permissions['system.manage_settings'] ||
                permissions['integration.view'] ||
                permissions['backup.view'] ||
                permissions['audit.view_audit_logs'] ||
                permissions['fraud_protection.view'] ||
                permissions['order.view'] ||
                permissions['wholesale.view']
                    ? [
                          {
                              // One plain link: every screen, Verification
                              // requirements included, is a card on the hub
                              // (Project Owner, 2026-12-18: no settings under
                              // Settings).
                              title: t('nav.settings_hub'),
                              href: settingsHub(),
                              icon: Settings,
                          },
                      ]
                    : []),

                // Who can do what on the platform. KYC review is an account
                // queue and lives under Accounts; packages and KYC
                // requirements are settings and live in the Settings hub.
                // The activity log (§36.2) is read with its own permission, so
                // it can be granted without the right to manage roles.
                ...(permissions['access.view'] ||
                permissions['audit.view_audit_logs']
                    ? [
                          {
                              title: t('nav.sections.access'),
                              href: permissions['access.view']
                                  ? roles()
                                  : activityLog(),
                              icon: ShieldCheck,
                              items: [
                                  ...(permissions['access.view']
                                      ? [
                                            {
                                                title: t('nav.roles'),
                                                href: roles(),
                                                icon: KeyRound,
                                            },
                                            {
                                                title: t('nav.platform_staff'),
                                                href: platformStaffIndex(),
                                                icon: UserCog,
                                            },
                                        ]
                                      : []),
                                  ...(permissions['audit.view_audit_logs']
                                      ? [
                                            {
                                                title: t('nav.activity_log'),
                                                href: activityLog(),
                                                icon: History,
                                            },
                                            {
                                                title: t('nav.error_reports'),
                                                href: errorReports(),
                                                icon: Bug,
                                            },
                                        ]
                                      : []),
                              ],
                          },
                      ]
                    : []),
            ],
        },
    ];

    /*
     * The admin entries are kept in the order above (selling, products,
     * partners, support, money, suppliers, the system) but under one
     * "Administration" heading, as before: the order is for easy access, not
     * for more headings.
     */
    const adminSections = new Set([
        t('nav.groups.sales'),
        t('nav.groups.products_stock'),
        t('nav.groups.partners'),
        t('nav.groups.support'),
        t('nav.groups.system'),
    ]);
    const administration: NavGroup = {
        label: t('nav.groups.administration'),
        items: sidebarGroups
            .filter((group) => adminSections.has(group.label))
            .flatMap((group) => group.items),
    };
    const visibleSidebarGroups = sidebarGroups
        .flatMap((group) => {
            if (!adminSections.has(group.label)) {
                return [group];
            }

            // The merged section takes the place of the first admin section.
            return group.label === t('nav.groups.sales')
                ? [administration]
                : [];
        })
        .filter((group) => group.items.length > 0);

    const searchGroups: NavGroup[] = [
        ...visibleSidebarGroups.map((group) => ({
            ...group,
            items: flattenNavItems(group.items),
        })),
        {
            // Each supplier page behind a tab, found by its own name.
            label: t('nav.sections.supplier_management'),
            items: (['products'] as const).flatMap((set) =>
                supplierPagesFor(set, permissions).map((tab) => ({
                    title: t(`nav.supplier_tabs.${tab.key}`),
                    href: tab.href,
                    icon: Factory,
                })),
            ),
        },
        {
            // The configuration screens: reached from the sidebar through the
            // Settings hub, and found here by name.
            label: t('nav.groups.platform_settings'),
            items: [
                ...(permissions['payment.view']
                    ? [
                          {
                              title: t('nav.billing_rules'),
                              href: billingRules(),
                              icon: Receipt,
                          },
                          {
                              title: t('nav.payment_gateways'),
                              href: paymentGateways(),
                              icon: CreditCard,
                          },
                      ]
                    : []),
                ...(permissions['wallet.view']
                    ? [
                          {
                              title: t('nav.deposit_rules'),
                              href: depositRules(),
                              icon: WalletIcon,
                          },
                      ]
                    : []),
                ...(permissions['website.manage_settings']
                    ? [
                          {
                              title: t('nav.website_pricing'),
                              href: websitePricing(),
                              icon: MonitorSmartphone,
                          },
                      ]
                    : []),
                ...(permissions['referral.view_settings']
                    ? [
                          {
                              title: t('nav.referral_settings'),
                              href: referralSettings(),
                              icon: Network,
                          },
                      ]
                    : []),
                ...(permissions['kyc_batch.view']
                    ? [
                          {
                              title: t('nav.kyc_batches'),
                              href: kycBatches(),
                              icon: Layers,
                          },
                      ]
                    : []),
                ...(permissions['account.manage_settings']
                    ? [
                          {
                              title: t('nav.account_verification_settings'),
                              href: accountVerificationSettings(),
                              icon: ShieldCheck,
                          },
                      ]
                    : []),
                ...(permissions['catalog.view']
                    ? [
                          {
                              title: t('nav.product_deletion_settings'),
                              href: productDeletionSettings(),
                              icon: Trash2,
                          },
                      ]
                    : []),
                // Fraud protection and Partner profit on Storefront orders are
                // settings an administrator sets up, not order work: they live
                // here, not in the Orders menu.
                ...(permissions['fraud_protection.view']
                    ? [
                          {
                              title: t('nav.fraud_protection'),
                              href: fraudProtection(),
                              icon: ShieldAlert,
                          },
                      ]
                    : []),
                ...(permissions['order.view']
                    ? [
                          {
                              title: t('storefront_profit.admin_title'),
                              href: adminStorefrontProfits(),
                              icon: HandCoins,
                          },
                      ]
                    : []),
                ...(permissions['sms.view']
                    ? [
                          {
                              title: t('nav.sms'),
                              href: smsSettings(),
                              icon: MessageSquare,
                          },
                      ]
                    : []),
                ...(permissions['courier.manage_integrations']
                    ? [
                          {
                              title: t('nav.couriers'),
                              href: courierSettings(),
                              icon: PackageSend,
                          },
                      ]
                    : []),
                ...(permissions['system.manage_settings']
                    ? [
                          {
                              title: t('nav.branding'),
                              href: brandingSettings(),
                              icon: Palette,
                          },
                          {
                              title: t('nav.company_profile'),
                              href: companyProfileSettings(),
                              icon: Building2,
                          },
                          {
                              title: t('nav.system_health'),
                              href: systemHealth(),
                              icon: Activity,
                          },
                      ]
                    : []),
                ...(permissions['integration.view']
                    ? [
                          {
                              title: t('nav.storage_settings'),
                              href: storageSettings(),
                              icon: HardDrive,
                          },
                      ]
                    : []),
                ...(permissions['backup.view']
                    ? [
                          {
                              title: t('nav.backups'),
                              href: backups(),
                              icon: DatabaseBackup,
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.groups.settings'),
            items: account
                ? []
                : [
                      {
                          title: t('nav.profile'),
                          href: profileSettings(),
                          icon: UserRound,
                      },
                      {
                          title: t('nav.security'),
                          href: securitySettings(),
                          icon: ShieldCheck,
                      },
                  ],
        },
    ];

    // The entries pinned to the foot leave the list above it; search still finds them.
    const sidebarFooter = visibleSidebarGroups.flatMap((group) =>
        group.items.filter((item) => item.footer),
    );

    /*
     * A lock beside each entry whose page staff have restricted (D137). The
     * entry stays and still opens its page, which says what is restricted.
     */
    const lockRules: Array<[string, string[]]> = [
        [myProducts().url, ['my_products']],
        [partnerContentLibrary().url, ['content_library']],
        [websiteGo('manage').url, ['website_management']],
        [
            websiteGo('products').url,
            ['product_management', 'product_publishing', 'partner_selling'],
        ],
        [websiteGo('coupons').url, ['coupon_management']],
        [clientWithdrawals().url, ['wallet_withdrawal']],
        [staffDirectory().url, ['team_management']],
    ];
    const lock = (items: NavItem[]) =>
        lockRestrictedEntries(items, account?.restrictions ?? [], lockRules);

    return {
        sidebarGroups: visibleSidebarGroups
            .map((group) => ({
                ...group,
                items: lock(group.items.filter((item) => !item.footer)),
            }))
            .filter((group) => group.items.length > 0),
        sidebarFooter: lock(sidebarFooter),
        searchGroups: searchGroups.filter((group) => group.items.length > 0),
    };
}
