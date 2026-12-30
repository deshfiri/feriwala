// @vitest-environment jsdom

import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { page } = vi.hoisted(() => ({
    page: { props: {} as Record<string, unknown>, url: '/dashboard' },
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => page,
}));

const { useNavigation } = await import('./use-navigation');
import type { NavItem } from '@/types';

declare global {
    /** React reads this to decide whether `act` is being used correctly. */
    var IS_REACT_ACT_ENVIRONMENT: boolean | undefined;
}

let titles: string[] = [];
let sidebarTitles: string[] = [];
let sidebarItems: NavItem[] = [];
let footerTitles: string[] = [];
let listTitles: string[] = [];

function Harness() {
    const navigation = useNavigation();

    // Every page reachable from the sidebar, at any depth of section.
    const walk = (items: NavItem[]): NavItem[] =>
        items.flatMap((item) => [item, ...walk(item.items ?? [])]);
    sidebarItems = walk([
        ...navigation.sidebarGroups.flatMap((group) => group.items),
        ...navigation.sidebarFooter,
    ]);
    footerTitles = navigation.sidebarFooter.map((item) => item.title);
    listTitles = navigation.sidebarGroups
        .flatMap((group) => group.items)
        .map((item) => item.title);
    sidebarTitles = sidebarItems.map((item) => item.title);
    titles = navigation.searchGroups
        .flatMap((group) => group.items)
        .map((item) => item.title);

    return null;
}

const ADMIN_CATALOGUE = [
    'nav.products',
    'nav.product_categories',
    'nav.brands',
    'nav.attributes',
];

/**
 * Navigation must match what the endpoints allow (§12): the sidebar and the
 * command palette read the same shared contract the server computes from the
 * catalogue policy, so a partner is never shown a door that opens onto a
 * refusal.
 */
describe('catalogue navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('pins the Learning Center and Settings to the foot of the partner sidebar, and still finds them in search', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: true,
                managesStaff: false,
            },
        });

        expect(footerTitles).toEqual([
            'nav.learning_center',
            'nav.groups.settings',
        ]);
        expect(listTitles).not.toContain('nav.learning_center');
        expect(listTitles).not.toContain('nav.groups.settings');
        expect(titles).toContain('nav.learning_center');
        expect(titles).toContain('nav.profile');
    });

    it('shows a partner still being set up only setting up, the package, support and settings (D109)', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'payment_pending',
                isActivated: false,
                // Even with a package that grants them, nothing opens yet.
                allowsWholesale: true,
                allowsWebsites: true,
                viewsOrders: true,
                managesSupport: true,
                managesStaff: true,
            },
        });

        expect(sidebarTitles).toContain('nav.account_setup');
        expect(sidebarTitles).toContain('nav.subscription');
        expect(sidebarTitles).toContain('package.documents.title');
        expect(sidebarTitles).toContain('nav.support');
        expect(sidebarTitles).toContain('nav.profile');
        [
            'nav.dashboard',
            'nav.learning_center',
            'nav.browse_products',
            'nav.my_products',
            'nav.content_library',
            'nav.all_orders',
            'nav.wallet',
            'nav.staff',
            'nav.manage_websites',
        ].forEach((title) => expect(sidebarTitles).not.toContain(title));
    });

    it('keeps the setting-up menu for a suspended or closed partner, headed by Account status (D147, D148)', () => {
        for (const status of ['suspended', 'closed']) {
            renderFor({
                permissions: {},
                panelRestriction: status,
                account: {
                    status,
                    isActivated: status === 'suspended',
                    allowsWholesale: true,
                    allowsWebsites: true,
                    viewsOrders: true,
                    managesSupport: true,
                    managesStaff: true,
                },
            });

            expect(sidebarTitles).toEqual([
                'account.panel_restricted.menu',
                'nav.groups.business',
                'nav.subscription',
                'package.documents.title',
                'nav.support',
                'nav.learning_center',
                'nav.groups.settings',
                'nav.profile',
                'nav.security',
            ]);
        }
    });

    it('keeps the admin sidebar as it is, with nothing pinned to its foot', () => {
        renderFor({
            permissions: { 'learning_center.view': true },
            account: null,
        });

        expect(footerTitles).toEqual([]);
    });

    it('gives a partner one Products door and none of the administration', () => {
        renderFor({
            permissions: { 'catalog.view': false },
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: true,
                managesStaff: false,
            },
        });

        // "Browse Products" under "Products", beside "My Products": the menu
        // and its first page never share one name (2026-12-18).
        expect(
            titles.filter((title) => title === 'nav.browse_products'),
        ).toHaveLength(1);
        expect(titles).not.toContain('nav.wholesale_catalogue');
        expect(titles).not.toContain('nav.partner_selling_catalogue');
        ADMIN_CATALOGUE.forEach((title) => expect(titles).not.toContain(title));
    });

    it('gives a partner who may use products a Content Library of its own, outside Products (D90)', () => {
        const account = {
            status: 'active',
            allowsWholesale: false,
            allowsPartnerSelling: true,
            allowsContentLibrary: true,
            managesStaff: false,
        };

        renderFor({ permissions: {}, account });
        expect(listTitles).toContain('nav.content_library');
        expect(
            sidebarItems.find((item) => item.title === 'nav.content_library')
                ?.href,
        ).toMatchObject({ url: '/content-library' });

        renderFor({
            permissions: {},
            account: { ...account, allowsPartnerSelling: false },
        });
        expect(listTitles).not.toContain('nav.content_library');
    });

    it('keeps the staff Content Library marked while a product in it is open (D92)', () => {
        page.url = '/admin/content-library/products/12?status=draft';
        renderFor({
            permissions: { 'content_library.view': true },
            account: null,
        });
        page.url = '/dashboard';

        expect(
            sidebarItems.find((item) => item.title === 'nav.content_library')
                ?.isActive,
        ).toBe(true);
    });

    it('drops the Products door when the package includes neither way of using them', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: false,
                allowsPartnerSelling: false,
                managesStaff: false,
            },
        });

        expect(titles).not.toContain('nav.browse_products');
    });

    it('gives staff who may view the catalogue its administration, and no partner doors', () => {
        renderFor({ permissions: { 'catalog.view': true }, account: null });

        ADMIN_CATALOGUE.forEach((title) => expect(titles).toContain(title));
        expect(titles).not.toContain('nav.wholesale_catalogue');
    });

    it('gives staff without the catalogue nothing of it', () => {
        renderFor({ permissions: { 'sms.view': true }, account: null });

        ADMIN_CATALOGUE.forEach((title) => expect(titles).not.toContain(title));
    });
});

/**
 * The cart is a top-bar control (PartnerHeaderTools), never a sidebar entry.
 */
describe('wholesale cart navigation', () => {
    let root: Root;

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('keeps the cart out of the sidebar, whatever the account may buy', () => {
        page.props = {
            translations: {},
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: false,
                managesStaff: false,
                wholesaleCartLines: 3,
            },
        };
        act(() => root.render(<Harness />));

        expect(
            titles.some((title) => title.startsWith('nav.wholesale_cart')),
        ).toBe(false);
    });
});

/**
 * Wholesale orders (§10.2, P4-12): a door for an account that may buy
 * wholesale, kept while it has orders to follow, and none for platform staff.
 */
describe('wholesale order navigation', () => {
    let root: Root;

    const account = {
        status: 'active',
        allowsPartnerSelling: false,
        managesStaff: false,
        wholesaleCartLines: 0,
    };

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('offers the orders to an account that may buy wholesale', () => {
        renderFor({
            permissions: {},
            account: {
                ...account,
                allowsWholesale: true,
                hasWholesaleOrders: false,
            },
        });

        expect(titles).toContain('nav.wholesale_orders');
    });

    it('gives a business that only buys at wholesale its wholesale orders, and no All orders beside them', () => {
        const buyer = {
            ...account,
            allowsWholesale: true,
            hasWholesaleOrders: false,
            viewsOrders: true,
        };

        renderFor({
            permissions: {},
            account: { ...buyer, sellsToCustomers: false },
        });
        expect(sidebarTitles).not.toContain('nav.all_orders');
        expect(titles).not.toContain('nav.all_orders');
        expect(
            sidebarItems.find((item) => item.title === 'nav.wholesale_orders')
                ?.href,
        ).toMatchObject({ url: '/orders/wholesale' });

        renderFor({
            permissions: {},
            account: { ...buyer, sellsToCustomers: true },
        });
        expect(sidebarTitles).toContain('nav.all_orders');
        expect(sidebarTitles).toContain('nav.wholesale_orders');
    });

    it('keeps the orders door while there are orders to follow, after wholesale is no longer included', () => {
        renderFor({
            permissions: {},
            account: {
                ...account,
                allowsWholesale: false,
                hasWholesaleOrders: true,
            },
        });

        expect(titles).toContain('nav.wholesale_orders');
        expect(titles).not.toContain('nav.wholesale_cart');
    });

    it('offers no orders door to an account with neither, nor to platform staff', () => {
        renderFor({
            permissions: {},
            account: {
                ...account,
                allowsWholesale: false,
                hasWholesaleOrders: false,
            },
        });
        expect(titles).not.toContain('nav.wholesale_orders');

        act(() => root.unmount());
        root = createRoot(document.createElement('div'));

        renderFor({ permissions: {}, account: null });
        expect(titles).not.toContain('nav.wholesale_orders');
    });
});

/**
 * Order review (§18.4): staff who may view orders find every order; a partner
 * finds only their own wholesale orders, never the platform's review.
 */
describe('order review navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives staff who may view orders the order review', () => {
        renderFor({ permissions: { 'order.view': true }, account: null });

        expect(titles).toContain('nav.all_orders');
        // Store and wholesale orders each have their own section of the list.
        expect(titles).toContain('nav.store_orders');
        expect(titles).toContain('nav.wholesale_orders');
    });

    it('gives a partner their own orders and not the review, nor staff without the permission', () => {
        renderFor({
            permissions: { 'order.view': false },
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: false,
                managesStaff: false,
                hasWholesaleOrders: true,
            },
        });
        expect(titles).toContain('nav.wholesale_orders');
        expect(titles).not.toContain('nav.returns');

        act(() => root.unmount());
        root = createRoot(document.createElement('div'));

        renderFor({ permissions: { 'inventory.view': true }, account: null });
        expect(titles).not.toContain('nav.all_orders');
    });
});

/**
 * Allocated stock (§19, P3-30): staff who may view inventory find every
 * allocation; an account finds its own only while it holds some.
 */
describe('allocated stock navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives staff who may view inventory the allocations list', () => {
        renderFor({ permissions: { 'inventory.view': true }, account: null });

        expect(titles).toContain('nav.allocations');
        expect(titles).not.toContain('nav.allocated_stock');
    });

    it('shows an account its allocated stock only while it holds some', () => {
        const account = {
            status: 'active',
            allowsWholesale: true,
            allowsPartnerSelling: false,
            managesStaff: false,
        };

        renderFor({
            permissions: {},
            account: { ...account, holdsAllocatedStock: true },
        });
        expect(titles).toContain('nav.allocated_stock');
        expect(titles).not.toContain('nav.allocations');

        act(() => root.unmount());
        root = createRoot(document.createElement('div'));

        renderFor({
            permissions: {},
            account: { ...account, holdsAllocatedStock: false },
        });
        expect(titles).not.toContain('nav.allocated_stock');
    });
});

/**
 * A Client/Partner BusinessAccount's own withdrawal requests (§27): its own
 * self-service door, alongside the wallet and payout methods it depends on
 * -- never offered to platform staff, who reach the staff queue through its
 * own permission-gated door instead.
 */
describe('client withdrawal navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives an active account its own withdrawals door', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: false,
                managesStaff: false,
            },
        });

        expect(titles).toContain('withdrawal.erp.title');
    });

    it('offers it to no platform staff, whatever permissions they hold', () => {
        renderFor({
            permissions: { 'withdrawal.view': true },
            account: null,
        });

        expect(titles).not.toContain('withdrawal.erp.title');
    });
});

/**
 * The permission-filtered settings hub (commit-order item 4): shown whenever
 * at least one of the screens it links to would be, so the door is never
 * open onto an empty page, and never offered to a partner holding none of
 * these permissions at all.
 */
describe('settings hub navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives staff holding any one covered permission the hub door', () => {
        renderFor({
            permissions: { 'sms.view': true },
            account: null,
        });

        expect(titles).toContain('nav.settings_hub');
    });

    it('lists Packages once in the sidebar for staff who can view them', () => {
        renderFor({
            permissions: { 'package.view': true },
            account: null,
        });

        expect(sidebarTitles).toContain('nav.packages');
        expect(titles.filter((title) => title === 'nav.packages')).toHaveLength(
            1,
        );
    });

    it('keeps Sourcing groups out of navigation, even for staff who can view them', () => {
        renderFor({
            permissions: { 'catalog.view': true, 'sourcing_group.view': true },
            account: null,
        });

        expect(titles).not.toContain('nav.sourcing_groups');
    });

    it('keeps Coupons out of Finance: staff who may see them reach them through the hub (owner, 2026-12-25)', () => {
        renderFor({
            permissions: { 'coupon.view': true, 'payment.view': true },
            account: null,
        });

        expect(sidebarTitles).not.toContain('nav.coupons');
        expect(titles).toContain('nav.settings_hub');
    });

    it('hides Packages from staff without package.view', () => {
        renderFor({ permissions: { 'sms.view': true }, account: null });

        expect(sidebarTitles).not.toContain('nav.packages');
    });

    it('offers it neither to staff without any of them nor to a partner', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: false,
                managesStaff: false,
            },
        });

        expect(titles).not.toContain('nav.settings_hub');
    });
});

/**
 * The twenty-one PlatformRole cases and the staff directory that assigns
 * them (commit-order item 6): its own permission, never offered to a
 * partner.
 */
describe('roles and permissions navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives staff holding access.view the roles and platform-staff doors', () => {
        renderFor({
            permissions: { 'access.view': true },
            account: null,
        });

        expect(titles).toContain('nav.roles');
        expect(titles).toContain('nav.platform_staff');
    });

    it('offers neither door to staff without access.view nor to a partner', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: false,
                managesStaff: false,
            },
        });

        expect(titles).not.toContain('nav.roles');
        expect(titles).not.toContain('nav.platform_staff');
    });
});

/**
 * The referral configuration (D24): reached by seeing it, never offered to a
 * partner, whose own referrals live on their own page.
 */
describe('referral settings navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives staff who may see the configuration its screen', () => {
        renderFor({
            permissions: { 'referral.view_settings': true },
            account: null,
        });

        expect(titles).toContain('nav.referral_settings');
    });

    it('offers it neither to staff without the permission nor to a partner', () => {
        renderFor({
            permissions: { 'referral.view_settings': false },
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: true,
                managesStaff: false,
            },
        });

        expect(titles).not.toContain('nav.referral_settings');
    });
});

/**
 * The Supplier account domain's staff screens (D25): each its own permission,
 * so seeing the listing queue never implies seeing a Supplier Rate, and a
 * partner is offered none of it.
 */
describe('supplier administration navigation', () => {
    let root: Root;

    // Every supplier page, as the command palette lists it: the ones behind
    // tabs (Products & Offers, Payments) by their own names.
    const SUPPLIER_DOORS = [
        'nav.suppliers',
        'nav.supplier_tabs.listings',
        'nav.supplier_tabs.batches',
        'nav.supplier_tabs.offers',
        'nav.supplier_tabs.availability',
        'nav.allocations',
        'nav.supplier_tabs.payables',
        'nav.supplier_tabs.wallets',
        'nav.supplier_tabs.withdrawals',
    ];

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives a supplier manager every supplier screen', () => {
        renderFor({
            permissions: {
                'supplier.view': true,
                'supplier_listing.view': true,
                'supplier_pricing.view': true,
                'supplier_stock.view': true,
                'supplier_payable.view': true,
                'withdrawal.view': true,
            },
            account: null,
        });

        SUPPLIER_DOORS.forEach((title) => expect(titles).toContain(title));
        // Supplier Management holds the operations; the money sits under
        // Finance › Supplier Finance (D61), not a fourth Payments line.
        expect(sidebarTitles).toEqual(
            expect.arrayContaining([
                'nav.sections.supplier_management',
                'nav.suppliers',
                'nav.supplier_products',
                'nav.allocations',
                'nav.sections.finance',
                'nav.sections.supplier_finance',
                'nav.supplier_tabs.payables',
                'nav.supplier_tabs.wallets',
                'nav.supplier_tabs.withdrawals',
            ]),
        );
        expect(sidebarTitles).not.toContain('nav.supplier_payments');
        expect(sidebarTitles).not.toContain('nav.sections.supplier_operations');
    });

    it('gates each door on its own permission', () => {
        renderFor({
            permissions: {
                'supplier.view': false,
                'supplier_listing.view': true,
                'supplier_pricing.view': false,
                'supplier_stock.view': false,
                'supplier_payable.view': false,
                'withdrawal.view': false,
            },
            account: null,
        });

        expect(titles).toContain('nav.supplier_tabs.listings');
        expect(titles).toContain('nav.supplier_tabs.batches');
        // Seeing the queue does not open the confidential pricing screen —
        // allocations carry the same Supplier Rate an offer does, so it is
        // gated the same way.
        expect(titles).not.toContain('nav.supplier_tabs.offers');
        expect(titles).not.toContain('nav.allocations');
        expect(titles).not.toContain('nav.suppliers');
        expect(titles).not.toContain('nav.supplier_tabs.availability');
        expect(titles).not.toContain('nav.supplier_tabs.payables');
        expect(titles).not.toContain('nav.supplier_tabs.wallets');
        expect(titles).not.toContain('nav.supplier_tabs.withdrawals');
        expect(titles).not.toContain('nav.supplier_payments');
    });

    /*
     * Regression for 888a6a9 / P13-23-P13-24: supplier_payable.view and
     * withdrawal.view are independent gates — a role holding one and not
     * the other sees only the door its own permission opens.
     */
    it('gates the withdrawal queue on withdrawal.view, independent of supplier_payable.view', () => {
        renderFor({
            permissions: {
                'supplier_payable.view': true,
                'withdrawal.view': false,
            },
            account: null,
        });

        expect(titles).toContain('nav.supplier_tabs.payables');
        expect(titles).toContain('nav.supplier_tabs.wallets');
        expect(titles).not.toContain('nav.supplier_tabs.withdrawals');
    });

    it('gates the wallet screen on supplier_payable.view even when withdrawal.view is held', () => {
        renderFor({
            permissions: {
                'supplier_payable.view': false,
                'withdrawal.view': true,
            },
            account: null,
        });

        expect(titles).not.toContain('nav.supplier_tabs.payables');
        expect(titles).not.toContain('nav.supplier_tabs.wallets');
        expect(titles).toContain('nav.supplier_tabs.withdrawals');
    });

    it('offers a partner none of it', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: true,
                managesStaff: false,
            },
        });

        SUPPLIER_DOORS.forEach((title) => expect(titles).not.toContain(title));
    });
});

/**
 * Referral doors (D24): the owner's own page, and the platform's records for
 * staff who may see them — never each other's.
 */
describe('referral navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('gives an owner who may see referrals their own page and no platform records', () => {
        renderFor({
            permissions: { 'referral.view': false },
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: true,
                managesStaff: false,
                viewsReferrals: true,
            },
        });

        expect(titles).toContain('nav.referrals');
        expect(titles).not.toContain('nav.referral_commissions');
    });

    it('gives staff who may see the records the commissions, and no partner page', () => {
        renderFor({ permissions: { 'referral.view': true }, account: null });

        expect(titles).toContain('nav.referral_commissions');
        expect(titles).not.toContain('nav.referrals');
    });

    it('offers the owner page to no member without the permission', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: true,
                managesStaff: false,
                viewsReferrals: false,
            },
        });

        expect(titles).not.toContain('nav.referrals');
    });
});

/**
 * The Overview group's single Dashboard entry (§ shared navigation registry).
 * It used to point at the ERP `/dashboard` for everyone, which 403s for
 * platform staff — they have no business account (D23) and are sent
 * elsewhere by `business.activated`. It must resolve to each identity's own
 * dashboard instead.
 */
describe('the overview dashboard link', () => {
    let root: Root;
    let hrefs: string[] = [];

    function HrefHarness() {
        hrefs = useNavigation()
            .sidebarGroups.flatMap((group) => group.items)
            .map((item) =>
                typeof item.href === 'string' ? item.href : item.href.url,
            );

        return null;
    }

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<HrefHarness />));
    };

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        hrefs = [];
    });

    it('sends a business identity to the ERP dashboard', () => {
        renderFor({
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: false,
                allowsPartnerSelling: false,
                managesStaff: false,
            },
        });

        expect(hrefs).toContain('/dashboard');
        expect(hrefs).not.toContain('/admin/dashboard');
    });

    it('sends platform staff to the admin dashboard, not the ERP one', () => {
        renderFor({ permissions: {}, account: null });

        expect(hrefs).toContain('/admin/dashboard');
        expect(hrefs).not.toContain('/dashboard');
    });
});

/**
 * Returns, exchanges and damages (D35): one entry for staff who may see any kind
 * of case, and the Partner's own two doors, each only where it opens onto
 * something they may read.
 */
describe('returns, exchanges and damages navigation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    const partner = (over: Record<string, unknown> = {}) => ({
        status: 'active',
        allowsWholesale: false,
        allowsPartnerSelling: true,
        allowsWebsites: true,
        hasWebsites: false,
        viewsOrders: true,
        managesStaff: false,
        ...over,
    });

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
        sidebarTitles = [];
    });

    it('gives staff who may see any one kind of case the single entry, and no Partner doors', () => {
        for (const permission of [
            'return.view',
            'exchange.view',
            'damage.view',
        ]) {
            act(() => root.unmount());
            root = createRoot(document.createElement('div'));
            renderFor({ permissions: { [permission]: true }, account: null });

            // It sits under Orders, so it is read from the whole tree, not the top level.
            expect(titles).toContain('nav.cases');
            expect(titles).not.toContain('nav.returns_exchanges');
            expect(titles).not.toContain('nav.my_damages');
        }
    });

    it('offers it to no staff member without one of the three', () => {
        // That a Partner is never shared these permissions is the server's guarantee,
        // and is tested there (PartnerCaseScreensTest).
        renderFor({ permissions: { 'order.view': true }, account: null });
        expect(titles).not.toContain('nav.cases');
    });

    it('gives a Partner who may read orders on their stores Returns & Exchanges and My Damages', () => {
        renderFor({ permissions: {}, account: partner() });

        expect(sidebarTitles).toContain('nav.returns_exchanges');
        expect(sidebarTitles).toContain('nav.my_damages');
        expect(titles).not.toContain('nav.cases');
    });

    it('puts Unfinished orders last in Orders, after Returns & Exchanges (owner, 2026-12-22)', () => {
        renderFor({ permissions: {}, account: partner() });

        expect(sidebarTitles.indexOf('nav.unfinished_orders')).toBe(
            sidebarTitles.indexOf('nav.returns_exchanges') + 1,
        );
    });

    it('keeps both doors from a Partner who may not read orders, or who has no stores to have cases on', () => {
        renderFor({
            permissions: {},
            account: partner({ viewsOrders: false }),
        });
        expect(sidebarTitles).not.toContain('nav.returns_exchanges');
        expect(sidebarTitles).not.toContain('nav.my_damages');

        act(() => root.unmount());
        root = createRoot(document.createElement('div'));

        renderFor({
            permissions: {},
            account: partner({ allowsWebsites: false, hasWebsites: false }),
        });
        expect(sidebarTitles).not.toContain('nav.returns_exchanges');
        expect(sidebarTitles).not.toContain('nav.my_damages');
    });

    it('is searchable from the command palette wherever it is in the sidebar', () => {
        renderFor({ permissions: { 'damage.view': true }, account: null });

        expect(titles).toContain('nav.cases');
    });
});

/**
 * The admin sidebar layout of D61: Partner Management, Supplier Management,
 * one Finance section split by side, and KYC batches under Settings.
 */
describe('admin sidebar organisation', () => {
    let root: Root;

    const renderFor = (props: Record<string, unknown>) => {
        page.props = { translations: {}, ...props };
        act(() => root.render(<Harness />));
    };

    const section = (title: string) =>
        sidebarItems.find((item) => item.title === title);

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    it('groups the partner screens under Partner Management, with no Add Partner line', () => {
        renderFor({
            permissions: {
                'account.view': true,
                'account.create': true,
                'kyc.view': true,
            },
            account: null,
        });

        expect(
            section('nav.sections.partner_management')?.items?.map(
                (item) => item.title,
            ),
        ).toEqual([
            'nav.partners',
            'nav.activation_approvals',
            'nav.kyc_review',
        ]);
        expect(sidebarTitles).not.toContain('nav.add_account');
        expect(sidebarTitles).not.toContain('nav.sections.accounts');
        expect(sidebarTitles).not.toContain('nav.deletion_requests');
    });

    it('centralises partner and supplier money under one Finance section', () => {
        renderFor({
            permissions: {
                'payment.view': true,
                'wallet.view': true,
                'withdrawal.view': true,
                'supplier_payable.view': true,
            },
            account: null,
        });

        const finance = section('nav.sections.finance');
        expect(finance?.items?.map((item) => item.title)).toEqual([
            'nav.sections.partner_finance',
            'nav.sections.supplier_finance',
        ]);
        expect(finance?.items?.[0].items?.map((item) => item.title)).toEqual([
            'nav.payments',
            'refunds.nav',
            'nav.wallets_short',
            'payables.nav',
            'nav.withdrawals',
        ]);
        expect(finance?.items?.[1].items?.map((item) => item.title)).toEqual([
            'nav.supplier_tabs.payables',
            'nav.supplier_tabs.purchase_invoices',
            'nav.supplier_tabs.wallets',
            'nav.supplier_tabs.withdrawals',
        ]);
        // Each money page is listed once in the sidebar.
        ['nav.payments', 'nav.supplier_tabs.payables'].forEach((title) =>
            expect(
                sidebarTitles.filter((entry) => entry === title),
            ).toHaveLength(1),
        );
    });

    it('shows only the side of Finance a role may see', () => {
        renderFor({
            permissions: { 'supplier_payable.view': true },
            account: null,
        });

        expect(
            section('nav.sections.finance')?.items?.map((item) => item.title),
        ).toEqual(['nav.sections.supplier_finance']);
        expect(sidebarTitles).not.toContain('nav.sections.partner_finance');
    });

    it('keeps Settings one plain link, with Verification requirements on the hub and in search', () => {
        renderFor({
            permissions: { 'kyc_batch.view': true },
            account: null,
        });

        // No settings under Settings: the hub holds every screen.
        expect(section('nav.settings_hub')?.items).toBeUndefined();
        expect(sidebarTitles).not.toContain('nav.kyc_batches');
        expect(sidebarTitles).not.toContain('nav.all_settings');
        // Still found by name.
        expect(
            titles.filter((title) => title === 'nav.kyc_batches'),
        ).toHaveLength(1);
    });

    it('names the first page under Support Tickets All Tickets, never the section twice', () => {
        renderFor({
            permissions: { 'support.view': true, 'support.create': true },
            account: null,
        });

        expect(
            section('nav.support_tickets')?.items?.map((item) => item.title),
        ).toEqual([
            'nav.all_tickets',
            'nav.support_saved_replies',
            'nav.support_signature',
        ]);
        expect(
            sidebarTitles.filter((title) => title === 'nav.support_tickets'),
        ).toHaveLength(1);
    });

    it('offers no Verification requirements in search to staff who cannot see them', () => {
        renderFor({ permissions: { 'sms.view': true }, account: null });

        expect(section('nav.settings_hub')?.items).toBeUndefined();
        expect(titles).not.toContain('nav.kyc_batches');
    });
});

/** Every sidebar line, at any depth, carries an icon. */
describe('sidebar icons', () => {
    let root: Root;

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
    });

    const everything = new Proxy({}, { get: () => true });

    it.each([
        ['platform staff', null],
        [
            'a partner',
            {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: true,
                allowsWebsites: true,
                managesStaff: true,
                managesSupport: true,
                viewsOrders: true,
                viewsReferrals: true,
                holdsAllocatedStock: true,
            },
        ],
    ])('gives %s an icon on every line', (_who, account) => {
        page.props = { translations: {}, permissions: everything, account };
        act(() => root.render(<Harness />));

        expect(sidebarItems.length).toBeGreaterThan(5);
        expect(
            sidebarItems
                .filter((item) => item.icon === undefined)
                .map((item) => item.title),
        ).toEqual([]);
    });
});

/** Store and wholesale orders are the order list's sections, each lit by its own. */
describe('order list sections', () => {
    let root: Root;

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
        delete (page as { url?: string }).url;
    });

    const lit = () =>
        sidebarItems
            .filter((item) =>
                [
                    'nav.all_orders',
                    'nav.store_orders',
                    'nav.wholesale_orders',
                ].includes(item.title),
            )
            .filter((item) => item.isActive)
            .map((item) => item.title);

    it.each([
        ['/admin/orders', ['nav.all_orders']],
        ['/admin/orders/storefront', ['nav.store_orders']],
        ['/admin/orders/wholesale?status=pending', ['nav.wholesale_orders']],
    ])('lights only the matching line on %s', (url, expected) => {
        Object.assign(page, { url });
        page.props = {
            translations: {},
            permissions: { 'order.view': true },
            account: null,
        };
        act(() => root.render(<Harness />));

        expect(lit()).toEqual(expected);
    });
});

/** A Partner has all orders, and the storefront and wholesale lists each on a line of its own (D68). */
describe('partner order lists', () => {
    let root: Root;

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
        sidebarTitles = [];
        delete (page as { url?: string }).url;
    });

    const lit = () =>
        sidebarItems
            .filter((item) =>
                [
                    'nav.all_orders',
                    'nav.store_orders',
                    'nav.wholesale_orders',
                ].includes(item.title),
            )
            .filter((item) => item.isActive)
            .map((item) => item.title);

    it.each([
        ['/orders', ['nav.all_orders']],
        ['/orders/storefront', ['nav.store_orders']],
        ['/orders/storefront/01JABCDEFGHJKMNPQRSTVWXYZ0', ['nav.store_orders']],
        ['/orders/wholesale?status=pending', ['nav.wholesale_orders']],
        [
            '/orders/wholesale/01JABCDEFGHJKMNPQRSTVWXYZ0',
            ['nav.wholesale_orders'],
        ],
    ])('offers each list on its own line, lit on %s', (url, expected) => {
        Object.assign(page, { url });
        page.props = {
            translations: {},
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: false,
                allowsWebsites: true,
                viewsOrders: true,
                managesStaff: false,
            },
        };
        act(() => root.render(<Harness />));

        expect(sidebarTitles).toContain('nav.all_orders');
        expect(sidebarTitles).toContain('nav.store_orders');
        expect(sidebarTitles).toContain('nav.wholesale_orders');
        expect(lit()).toEqual(expected);
    });
});

/** Manage website opens the website itself, and is lit on its settings, not its day-to-day pages (D68). */
describe('partner manage website', () => {
    let root: Root;

    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        root = createRoot(document.createElement('div'));
    });

    afterEach(() => {
        act(() => root.unmount());
        titles = [];
        sidebarTitles = [];
        delete (page as { url?: string }).url;
    });

    it.each([
        ['/websites', true],
        ['/websites/01JABCDEFGHJKMNPQRSTVWXYZ0', true],
        ['/websites/01JABCDEFGHJKMNPQRSTVWXYZ0/settings?section=theme', true],
        ['/websites/01JABCDEFGHJKMNPQRSTVWXYZ0/products', false],
        ['/websites/01JABCDEFGHJKMNPQRSTVWXYZ0/coupons', false],
    ])('opens the website itself, lit on %s: %s', (url, expected) => {
        Object.assign(page, { url });
        page.props = {
            translations: {},
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: false,
                allowsPartnerSelling: false,
                allowsWebsites: true,
                hasWebsites: true,
                viewsOrders: true,
                managesStaff: false,
            },
        };
        act(() => root.render(<Harness />));

        const manage = sidebarItems.find(
            (item) => item.title === 'nav.manage_websites',
        );

        expect(
            typeof manage?.href === 'string' ? manage.href : manage?.href.url,
        ).toBe('/websites/go/manage');
        expect(Boolean(manage?.isActive)).toBe(expected);
        expect(manage?.locked).toBeUndefined();
        expect(manage?.badge).toBeUndefined();
    });

    // Only with a website in the package (D136), and alone until Banij has
    // set one up; a package without one shows no My Websites at all.
    it('shows Manage website alone when the package allows a website', () => {
        Object.assign(page, { url: '/websites' });
        page.props = {
            translations: {},
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: false,
                allowsPartnerSelling: false,
                allowsWebsites: true,
                hasWebsites: false,
                viewsOrders: true,
                managesStaff: false,
            },
        };
        act(() => root.render(<Harness />));

        const group = sidebarItems.find(
            (item) => item.title === 'nav.websites',
        );
        const manage = group?.items?.find(
            (item) => item.title === 'nav.manage_websites',
        );

        expect(group?.items).toHaveLength(1);
        expect(
            typeof manage?.href === 'string' ? manage.href : manage?.href.url,
        ).toBe('/websites');
        expect(manage?.locked).toBeUndefined();
        expect(manage?.badge).toBeUndefined();
        expect(Boolean(manage?.isActive)).toBe(true);
        expect(
            sidebarItems.some((item) => item.title === 'nav.website_products'),
        ).toBe(false);
    });

    it('shows no My Websites when the package has no website and the account none', () => {
        Object.assign(page, { url: '/dashboard' });
        page.props = {
            translations: {},
            permissions: {},
            account: {
                status: 'active',
                allowsWholesale: true,
                allowsPartnerSelling: false,
                allowsWebsites: false,
                hasWebsites: false,
                viewsOrders: true,
                managesStaff: false,
            },
        };
        act(() => root.render(<Harness />));

        expect(sidebarItems.some((item) => item.title === 'nav.websites')).toBe(
            false,
        );
        expect(
            sidebarItems.some((item) => item.title === 'nav.customers'),
        ).toBe(false);
        // Stock kept to sell from a website is Partner Selling's too.
        expect(sidebarTitles).toContain('nav.browse_products');
        expect(sidebarTitles).not.toContain('nav.my_products');
    });
});
