import { index as storeOrders } from '@/routes/store-orders';
import { index as partnerSupport } from '@/routes/support';
import { index as adminSupport } from '@/routes/admin/support';
import { index as adminSupportSettings } from '@/routes/admin/support/settings';
import { edit as adminSupportSignature } from '@/routes/admin/support/signature';
import { usePage } from '@inertiajs/react';
import {
    Activity,
    Banknote,
    LifeBuoy,
    Boxes,
    Building2,
    ClipboardList,
    Contact,
    CreditCard,
    Globe,
    HardDrive,
    LayoutGrid,
    Library,
    ListOrdered,
    MapPin,
    MonitorSmartphone,
    Network,
    Package,
    PackageCheck,
    PackageX,
    Palette,
    Settings,
    Receipt,
    ReceiptText,
    Share2,
    ListChecks,
    ShieldCheck,
    ShoppingBag,
    Truck,
    Undo2,
    UserRound,
    Users,
    Wallet as WalletIcon,
    Weight,
    Megaphone,
} from 'lucide-react';

import { useTranslation } from '@/hooks/use-translation';
import { dashboard } from '@/routes';
import { index as addresses } from '@/routes/addresses';
import { index as allocatedStock } from '@/routes/allocated-stock';
import {
    dashboard as adminDashboard,
    settings as settingsHub,
} from '@/routes/admin';
import {
    create as createAccount,
    index as accountDirectory,
} from '@/routes/admin/accounts';
import { index as activationQueue } from '@/routes/admin/activations';
import { index as accountVerificationSettings } from '@/routes/admin/account-verification-settings';
import { index as contentLibrary } from '@/routes/admin/content-library';
import { index as productDeletionSettings } from '@/routes/admin/product-deletion-settings';
import { index as accountWithdrawals } from '@/routes/admin/account-withdrawals';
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
import { index as stockAllocations } from '@/routes/admin/inventory/allocations';
import { index as stockAvailability } from '@/routes/admin/inventory/availability';
import { index as stockReservations } from '@/routes/admin/inventory/reservations';
import { index as stockLevels } from '@/routes/admin/inventory/stock';
import { index as warehouses } from '@/routes/admin/inventory/warehouses';
import { index as kycQueue } from '@/routes/admin/kyc';
import { index as deletionRequests } from '@/routes/admin/deletions';
import { index as kycBatches } from '@/routes/admin/kyc/batch-builder';
import { index as kycRequirements } from '@/routes/admin/kyc/document-types';
import { index as fraudProtection } from '@/routes/admin/fraud-protection';
import { index as adminOrders } from '@/routes/admin/orders';
import { index as adminStorefrontProfits } from '@/routes/admin/storefront-profits';
import { index as packageCatalogue } from '@/routes/admin/packages';
import { index as paymentLog } from '@/routes/admin/payments';
import { index as referralCommissions } from '@/routes/admin/referral-commissions';
import { index as referralSettings } from '@/routes/admin/referral-settings';
import { index as adminCases } from '@/routes/admin/cases';
import { index as partnerCases } from '@/routes/cases';
import { index as myDamages } from '@/routes/damages';
import { index as roles } from '@/routes/admin/roles';
import { index as shipments } from '@/routes/admin/shipments';
import { index as courierSettings } from '@/routes/admin/courier';
import { index as partnerUpdates } from '@/routes/admin/partner-updates';
import { index as smsSettings } from '@/routes/admin/sms';
import { index as platformStaffIndex } from '@/routes/admin/staff';
import { index as storageSettings } from '@/routes/admin/storage-settings';
import { index as supplierAllocations } from '@/routes/admin/supplier-allocations';
import { index as supplierListingLots } from '@/routes/admin/supplier-listing-lots';
import { index as supplierListings } from '@/routes/admin/supplier-listings';
import { index as supplierOffers } from '@/routes/admin/supplier-offers';
import { index as supplierPayables } from '@/routes/admin/supplier-payables';
import { index as supplierStock } from '@/routes/admin/supplier-stock';
import { index as supplierApplications } from '@/routes/admin/suppliers';
import { index as supplierWallets } from '@/routes/admin/supplier-wallets';
import { index as supplierWithdrawals } from '@/routes/admin/supplier-withdrawals';
import { index as accountWallets } from '@/routes/admin/wallets';
import { index as storeUpdates } from '@/routes/admin/store-updates';
import { index as adminWebsites } from '@/routes/admin/websites';
import { index as websitePricing } from '@/routes/admin/website-pricing';
import { index as productsIndex, mine as myProducts } from '@/routes/catalog';
import { edit as appearanceSettings } from '@/routes/appearance';
import { index as invoices } from '@/routes/subscription/invoices';
import { index as receipts } from '@/routes/subscription/receipts';
import { history as kycHistory } from '@/routes/kyc';
import { index as payoutMethods } from '@/routes/payout-methods';
import { edit as profileSettings } from '@/routes/profile';
import { index as businessCustomers } from '@/routes/customers';
import { index as businessOrders } from '@/routes/orders';
import { index as referrals } from '@/routes/referrals';
import { edit as securitySettings } from '@/routes/security';
import { index as staffDirectory } from '@/routes/staff';
import { show as subscription } from '@/routes/subscription';
import { show as wallet } from '@/routes/wallet';
import { index as websites } from '@/routes/websites';
import { index as wholesaleOrders } from '@/routes/wholesale/orders';
import { index as clientWithdrawals } from '@/routes/withdrawals';
import type { NavGroup, NavItem } from '@/types';

/**
 * Flatten nested sidebar branches for command-palette search.
 * The sidebar can stay grouped while every real destination remains searchable.
 */
function flattenNavItems(items: NavItem[]): NavItem[] {
    return items.flatMap((item) => {
        if (!item.items || item.items.length === 0) {
            return [item];
        }

        return item.items.flatMap((child) =>
            child.items && child.items.length > 0
                ? flattenNavItems([child])
                : [child],
        );
    });
}

export function useNavigation(): {
    sidebarGroups: NavGroup[];
    searchGroups: NavGroup[];
} {
    const page = usePage();
    const { t } = useTranslation();

    const permissions = page.props.permissions ?? {};
    const account = page.props.account;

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
        account?.allowsWholesale || account?.allowsDropshipping,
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
                items: items.map(({ title: label, href }) => ({
                    title: label,
                    href,
                })),
            },
        ];
    };

    const partnerItems = (from: NavItem[], drop: string[] = []): NavItem[] =>
        from.filter((item) => !drop.includes(item.title));

    const partnerGroups: NavGroup[] =
        account === null || account === undefined
            ? []
            : [
                  {
                      label: t('nav.groups.workspace'),
                      items: [
                          ...section(t('nav.groups.products'), ShoppingBag, [
                              ...(buys
                                  ? [
                                        {
                                            title: t('nav.products'),
                                            href: productsIndex(),
                                            icon: ShoppingBag,
                                        },
                                        {
                                            title: t('nav.my_products'),
                                            href: myProducts(),
                                            icon: Package,
                                        },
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
                          ...section(
                              t('nav.groups.orders'),
                              ClipboardList,
                              partnerItems(
                                  [
                                      // Every order from every source, and the people who
                                      // placed them (D29).
                                      ...(account.viewsOrders
                                          ? [
                                                {
                                                    title: t('nav.all_orders'),
                                                    href: businessOrders(),
                                                    icon: ListOrdered,
                                                },
                                                {
                                                    title: t('nav.customers'),
                                                    href: businessCustomers(),
                                                    icon: Contact,
                                                },
                                            ]
                                          : []),
                                      ...(account.allowsWholesale ||
                                      account.hasWholesaleOrders
                                          ? [
                                                // Store orders and wholesale orders stay apart:
                                                // each has its own list and its own brand.
                                                {
                                                    title: t(
                                                        'nav.wholesale_orders',
                                                    ),
                                                    href: wholesaleOrders(),
                                                    icon: ClipboardList,
                                                },
                                            ]
                                          : []),
                                      ...(account.allowsWebsites ||
                                      account.hasWebsites
                                          ? [
                                                {
                                                    title: t('nav.websites'),
                                                    href: websites(),
                                                    icon: Globe,
                                                },
                                                {
                                                    title: t(
                                                        'nav.store_orders',
                                                    ),
                                                    href: storeOrders(),
                                                    icon: ClipboardList,
                                                },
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
                                                    icon: Undo2,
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
                          ...(account.allowsWebsites || account.hasWebsites
                              ? [
                                    {
                                        title: t('nav.websites'),
                                        href: websites(),
                                        icon: Globe,
                                    },
                                ]
                              : []),
                          ...section(t('nav.groups.finance'), WalletIcon, [
                              ...(active
                                  ? [
                                        {
                                            title: t('nav.wallet'),
                                            href: wallet(),
                                            icon: WalletIcon,
                                        },
                                        {
                                            title: t('withdrawal.erp.title'),
                                            href: clientWithdrawals(),
                                            icon: Banknote,
                                        },
                                        {
                                            title: t(
                                                'payout.nav.payout_methods',
                                            ),
                                            href: payoutMethods(),
                                            icon: CreditCard,
                                        },
                                    ]
                                  : []),
                              {
                                  title: t('common.settings.nav.invoices'),
                                  href: invoices(),
                                  icon: Receipt,
                              },
                              {
                                  title: t('common.settings.nav.receipts'),
                                  href: receipts(),
                                  icon: ReceiptText,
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
                                            icon: Share2,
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
                                      {
                                          title: t('nav.appearance'),
                                          href: appearanceSettings(),
                                          icon: Palette,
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
                          ),
                      ],
                  },
              ];

    const sidebarGroups: NavGroup[] = [
        {
            label: t('nav.groups.overview'),
            items: [
                {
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
                                                title: t('nav.orders'),
                                                href: adminOrders(),
                                            },
                                            {
                                                title: t('nav.store_orders'),
                                                href: adminOrders({
                                                    query: { section: 'store' },
                                                }),
                                            },
                                            {
                                                title: t(
                                                    'nav.wholesale_orders',
                                                ),
                                                href: adminOrders({
                                                    query: {
                                                        section: 'wholesale',
                                                    },
                                                }),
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
                              icon: PackageCheck,
                              items: [
                                  ...(permissions['courier.view']
                                      ? [
                                            {
                                                title: t('nav.shipments'),
                                                href: shipments(),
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
                                  },
                                  {
                                      title: t('nav.store_updates'),
                                      href: storeUpdates(),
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
                              icon: ShoppingBag,
                              items: [
                                  {
                                      title: t('nav.products'),
                                      href: productCatalogue(),
                                  },
                                  {
                                      title: t('nav.product_categories'),
                                      href: productCategories(),
                                  },
                                  {
                                      title: t('nav.brands'),
                                      href: productBrands(),
                                  },
                                  {
                                      title: t('nav.attributes'),
                                      href: productAttributes(),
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
                              icon: Boxes,
                              items: [
                                  {
                                      title: t('nav.stock'),
                                      href: stockLevels(),
                                  },
                                  {
                                      title: t('nav.warehouses'),
                                      href: warehouses(),
                                  },
                                  {
                                      title: t('nav.reservations'),
                                      href: stockReservations(),
                                  },
                                  {
                                      title: t('nav.availability'),
                                      href: stockAvailability(),
                                  },
                                  {
                                      title: t('nav.allocations'),
                                      href: stockAllocations(),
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
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.groups.partners'),
            items: [
                // The account queues: the directory, new accounts, activation
                // approvals and KYC review. Verification rules are settings.
                ...(permissions['account.view'] ||
                permissions['kyc.view'] ||
                permissions['kyc_batch.view'] ||
                permissions['account.delete'] ||
                permissions['supplier.delete']
                    ? [
                          {
                              title: t('nav.sections.accounts'),
                              href: permissions['account.view']
                                  ? accountDirectory()
                                  : permissions['kyc.view']
                                    ? kycQueue()
                                    : permissions['kyc_batch.view']
                                      ? kycBatches()
                                      : deletionRequests(),
                              icon: Building2,
                              items: [
                                  ...(permissions['account.view']
                                      ? [
                                            {
                                                title: t('nav.accounts'),
                                                href: accountDirectory(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['account.create']
                                      ? [
                                            {
                                                title: t('nav.add_account'),
                                                href: createAccount(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['account.view']
                                      ? [
                                            {
                                                title: t(
                                                    'nav.activation_approvals',
                                                ),
                                                href: activationQueue(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['kyc.view']
                                      ? [
                                            {
                                                title: t('nav.kyc_review'),
                                                href: kycQueue(),
                                            },
                                        ]
                                      : []),
                                  // The reusable verification forms: batches, their
                                  // groups, options and evidence slots (D30).
                                  ...(permissions['kyc_batch.view']
                                      ? [
                                            {
                                                title: t('nav.kyc_batches'),
                                                href: kycBatches(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['account.delete'] ||
                                  permissions['supplier.delete']
                                      ? [
                                            {
                                                title: t(
                                                    'nav.deletion_requests',
                                                ),
                                                href: deletionRequests(),
                                            },
                                        ]
                                      : []),
                              ],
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
                              icon: Boxes,
                          },
                      ]
                    : []),

                ...(permissions['referral.view']
                    ? [
                          {
                              title: t('nav.sections.partner_network'),
                              href: referralCommissions(),
                              icon: Network,
                              items: [
                                  {
                                      title: t('nav.referral_commissions'),
                                      href: referralCommissions(),
                                  },
                              ],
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
                                                title: t('nav.support_tickets'),
                                                href: adminSupport(),
                                            },
                                            ...(permissions['support.create']
                                                ? [
                                                      {
                                                          title: t(
                                                              'nav.support_signature',
                                                          ),
                                                          href: adminSupportSignature(),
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
                                                      },
                                                  ]
                                                : []),
                                        ],
                                    }
                                  : {}),
                          },
                      ]
                    : []),

                // News Banij sends its partners by email, SMS and the bell.
                ...(permissions['notification.view']
                    ? [
                          {
                              title: t('nav.partner_updates'),
                              href: partnerUpdates(),
                              icon: Megaphone,
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.groups.finance'),
            items:
                permissions['payment.view'] ||
                permissions['wallet.view'] ||
                permissions['withdrawal.view']
                    ? [
                          {
                              title: t('nav.sections.finance'),
                              href: permissions['payment.view']
                                  ? paymentLog()
                                  : permissions['wallet.view']
                                    ? accountWallets()
                                    : accountWithdrawals(),
                              icon: Banknote,
                              items: [
                                  ...(permissions['payment.view']
                                      ? [
                                            {
                                                title: t('nav.payments'),
                                                href: paymentLog(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['wallet.view']
                                      ? [
                                            {
                                                title: t('nav.wallets'),
                                                href: accountWallets(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['withdrawal.view']
                                      ? [
                                            {
                                                title: t(
                                                    'nav.account_withdrawals',
                                                ),
                                                href: accountWithdrawals(),
                                            },
                                        ]
                                      : []),
                              ],
                          },
                      ]
                    : [],
        },
        {
            label: t('nav.groups.suppliers'),
            items: [
                ...(permissions['supplier.view'] ||
                permissions['supplier_listing.view']
                    ? [
                          {
                              title: t('nav.sections.supplier_management'),
                              href: permissions['supplier.view']
                                  ? supplierApplications()
                                  : supplierListings(),
                              icon: Truck,
                              items: [
                                  ...(permissions['supplier.view']
                                      ? [
                                            {
                                                title: t('nav.suppliers'),
                                                href: supplierApplications(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['supplier_listing.view']
                                      ? [
                                            {
                                                title: t(
                                                    'nav.supplier_listings',
                                                ),
                                                href: supplierListings(),
                                            },
                                            {
                                                title: t(
                                                    'nav.supplier_listing_lots',
                                                ),
                                                href: supplierListingLots(),
                                            },
                                        ]
                                      : []),
                              ],
                          },
                      ]
                    : []),

                ...(permissions['supplier_pricing.view'] ||
                permissions['supplier_stock.view']
                    ? [
                          {
                              title: t('nav.sections.supplier_operations'),
                              href: permissions['supplier_pricing.view']
                                  ? supplierAllocations()
                                  : supplierStock(),
                              icon: Truck,
                              items: [
                                  ...(permissions['supplier_pricing.view']
                                      ? [
                                            {
                                                title: t(
                                                    'nav.supplier_allocations',
                                                ),
                                                href: supplierAllocations(),
                                            },
                                            {
                                                title: t('nav.supplier_offers'),
                                                href: supplierOffers(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['supplier_stock.view']
                                      ? [
                                            {
                                                title: t('nav.supplier_stock'),
                                                href: supplierStock(),
                                            },
                                        ]
                                      : []),
                              ],
                          },
                      ]
                    : []),

                ...(permissions['supplier_payable.view'] ||
                permissions['withdrawal.view']
                    ? [
                          {
                              title: t('nav.sections.supplier_finance'),
                              href: permissions['supplier_payable.view']
                                  ? supplierPayables()
                                  : supplierWithdrawals(),
                              icon: Truck,
                              items: [
                                  ...(permissions['supplier_payable.view']
                                      ? [
                                            {
                                                title: t(
                                                    'nav.supplier_payables',
                                                ),
                                                href: supplierPayables(),
                                            },
                                            {
                                                title: t(
                                                    'nav.supplier_wallets',
                                                ),
                                                href: supplierWallets(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['withdrawal.view']
                                      ? [
                                            {
                                                title: t(
                                                    'nav.supplier_withdrawals',
                                                ),
                                                href: supplierWithdrawals(),
                                            },
                                        ]
                                      : []),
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
                ...(permissions['payment.view'] ||
                permissions['wallet.view'] ||
                permissions['withdrawal.view'] ||
                permissions['website.manage_settings'] ||
                permissions['referral.view_settings'] ||
                permissions['package.view'] ||
                permissions['kyc.manage_settings'] ||
                permissions['account.manage_settings'] ||
                permissions['catalog.view'] ||
                permissions['sms.view'] ||
                permissions['courier.manage_integrations'] ||
                permissions['system.manage_settings'] ||
                permissions['integration.view'] ||
                permissions['audit.view_audit_logs'] ||
                permissions['fraud_protection.view'] ||
                permissions['order.view']
                    ? [
                          {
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
                                            },
                                            {
                                                title: t('nav.platform_staff'),
                                                href: platformStaffIndex(),
                                            },
                                        ]
                                      : []),
                                  ...(permissions['audit.view_audit_logs']
                                      ? [
                                            {
                                                title: t('nav.activity_log'),
                                                href: activityLog(),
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

    const visibleSidebarGroups = sidebarGroups.filter(
        (group) => group.items.length > 0,
    );

    const searchGroups: NavGroup[] = [
        ...visibleSidebarGroups.map((group) => ({
            ...group,
            items: flattenNavItems(group.items),
        })),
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
                              icon: Settings,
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
                ...(permissions['kyc.manage_settings']
                    ? [
                          {
                              title: t('nav.kyc_requirements'),
                              href: kycRequirements(),
                              icon: ShieldCheck,
                          },
                      ]
                    : []),
                ...(permissions['kyc_batch.view']
                    ? [
                          {
                              title: t('nav.kyc_batches'),
                              href: kycBatches(),
                              icon: ListChecks,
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
                              icon: ShoppingBag,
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
                              icon: ShieldCheck,
                          },
                      ]
                    : []),
                ...(permissions['order.view']
                    ? [
                          {
                              title: t('storefront_profit.admin_title'),
                              href: adminStorefrontProfits(),
                              icon: Banknote,
                          },
                      ]
                    : []),
                ...(permissions['sms.view']
                    ? [
                          {
                              title: t('nav.sms'),
                              href: smsSettings(),
                              icon: Settings,
                          },
                      ]
                    : []),
                ...(permissions['courier.manage_integrations']
                    ? [
                          {
                              title: t('nav.couriers'),
                              href: courierSettings(),
                              icon: Settings,
                          },
                      ]
                    : []),
                ...(permissions['system.manage_settings']
                    ? [
                          {
                              title: t('nav.branding'),
                              href: brandingSettings(),
                              icon: Settings,
                          },
                          {
                              title: t('nav.company_profile'),
                              href: companyProfileSettings(),
                              icon: Settings,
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
                          icon: Settings,
                      },
                      {
                          title: t('nav.security'),
                          href: securitySettings(),
                          icon: ShieldCheck,
                      },
                  ],
        },
    ];

    return {
        sidebarGroups: visibleSidebarGroups,
        searchGroups: searchGroups.filter((group) => group.items.length > 0),
    };
}
