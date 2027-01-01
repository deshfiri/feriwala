// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';

// `useIsMobile` (behind the shared Sidebar this layout now renders) reads
// `window.matchMedia` once at module load time, not per render -- this has
// to be in place before `./supplier-layout` is ever imported below, not in
// a `beforeEach`.
window.matchMedia = vi.fn().mockReturnValue({
    matches: false,
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
});

const english = {
    account: { panel_restricted: { menu: 'Account status' } },
    common: { nav: { skip: 'Skip to content' } },
    nav: {
        notifications: { unread: ':count unread' },
        groups: {
            overview: 'Overview',
            workspace: 'Workspace',
            products: 'Products',
            orders: 'Orders',
            finance: 'Finance',
            business: 'Business',
            settings: 'Settings',
        },
    },
    supplier: {
        portal_name: 'Supplier portal',
        nav: {
            dashboard: 'Dashboard',
            application: 'Application & KYC',
            learning: 'Learning Center',
            listings: 'Product listings',
            listing_lots: 'Listing batches',
            products: 'My Products',
            stock: 'Stock & availability',
            allocations: 'Allocated orders',
            fulfilment: 'Fulfilment',
            addresses: 'Addresses',
            payables: 'Payables',
            wallet: 'Wallet',
            payout_methods: 'Payout methods',
            withdrawals: 'Withdrawals',
            notifications: 'Notifications',
            profile: 'Profile',
            security: 'Security',
            sign_out: 'Sign out',
            skip: 'Skip to content',
        },
    },
};

const bangla = {
    common: { nav: { skip: 'মূল অংশে যান' } },
    nav: {
        groups: {
            overview: 'সংক্ষিপ্ত চিত্র',
            workspace: 'কাজের জায়গা',
            products: 'পণ্য',
            orders: 'অর্ডার',
            finance: 'অর্থ',
            business: 'ব্যবসা',
            settings: 'সেটিংস',
        },
    },
    supplier: {
        portal_name: 'ভেন্ডর পোর্টাল',
        nav: {
            dashboard: 'ড্যাশবোর্ড',
            application: 'আবেদন ও কেওয়াইসি',
            learning: 'লার্নিং সেন্টার',
            listings: 'পণ্য তালিকাভুক্তি',
            listing_lots: 'তালিকাভুক্তির ব্যাচ',
            products: 'আমার পণ্য',
            stock: 'মজুত ও প্রাপ্যতা',
            allocations: 'বরাদ্দকৃত অর্ডার',
            fulfilment: 'সরবরাহ',
            addresses: 'ঠিকানা',
            payables: 'পাওনা',
            wallet: 'ওয়ালেট',
            payout_methods: 'পরিশোধ পদ্ধতি',
            withdrawals: 'উত্তোলন',
            notifications: 'বিজ্ঞপ্তি',
            profile: 'প্রোফাইল',
            security: 'নিরাপত্তা',
            sign_out: 'সাইন আউট',
            skip: 'মূল অংশে যান',
        },
    },
};

const page = {
    url: '/vendor/dashboard',
    props: {
        translations: english as unknown,
        supplierAccount: null as unknown,
        panelRestriction: null as string | null,
        sidebarOpen: true,
        name: 'Banij',
    },
};

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Link: ({
            href,
            children,
            ...rest
        }: {
            href: string | { url: string };
            children?: unknown;
        }) =>
            createElement(
                'a',
                { href: typeof href === 'string' ? href : href.url, ...rest },
                children as never,
            ),
        router: { post: vi.fn(), on: vi.fn(() => () => {}) },
        usePage: () => page,
    };
});

vi.mock('@/components/branding-head', () => ({ default: () => null }));
vi.mock('@/components/language-switcher', () => ({ default: () => null }));
vi.mock('@/components/appearance-tabs', () => ({ default: () => null }));
vi.mock('@/components/app-logo-icon', () => ({ default: () => null }));

const { default: SupplierLayout } = await import('./supplier-layout');

const account = (overrides: Record<string, unknown> = {}) => ({
    business_name: 'Zulu Traders Ltd',
    reference: 'SUP-260921-ABCD',
    status: 'kyc_pending',
    status_label: 'KYC pending',
    operational: false,
    unread_notifications: 0,
    ...overrides,
});

/**
 * `NavMain`'s collapsed-sidebar tooltips are real Radix `Tooltip`s, which
 * throw without a `TooltipProvider` ancestor — the same wrapper `app.tsx`
 * already provides around the whole app in production.
 */
function renderLayout(children: ReactNode = 'content') {
    return render(
        <TooltipProvider>
            <SupplierLayout>{children}</SupplierLayout>
        </TooltipProvider>,
    );
}

// What only an approved vendor is offered: the work's menus, and the Learning Center.
const OPERATIONAL_MENUS = ['Products', 'Orders', 'Finance'];

// As the sidebar writes them: each word capitalised, joining words not.
const MENU_PAGES: Record<string, string[]> = {
    Products: [
        'My Products',
        'Product Listings',
        'Listing Batches',
        'Stock & Availability',
    ],
    Orders: ['Allocated Orders', 'Fulfilment'],
    // Payout methods live on the Withdrawals page, as the Partner panel's do.
    Finance: ['Wallet', 'Payables', 'Withdrawals'],
    Business: ['Application & KYC', 'Addresses'],
    Settings: ['Profile', 'Security'],
};

const approved = () =>
    account({
        status: 'approved',
        status_label: 'Approved',
        operational: true,
    });

/** A menu of the rail, found by its name. */
const menu = (name: string) =>
    within(
        document.querySelector('[data-slot="sidebar"]') as HTMLElement,
    ).getByRole('button', { name });

afterEach(() => {
    page.url = '/vendor/dashboard';
    page.props.translations = english;
    page.props.supplierAccount = null;
    page.props.panelRestriction = null;
});

/**
 * The Supplier portal shell (D25): its own navigation, drawn in the same
 * frame the Admin/Client ERP uses (`AppFrame`: top bar, rail, page), but
 * reading from the Supplier's own guard session, not `useNavigation()`'s
 * permission-scoped registry. Hiding a link is only a convenience — the
 * server refuses the routes regardless — but the shell must not offer doors
 * that open onto a refusal.
 */
describe('the supplier portal navigation', () => {
    it("keeps an applicant's menu, headed by Account status, while the account is suspended or closed (D147, D148)", () => {
        for (const restriction of ['suspended', 'closed']) {
            page.url = '/vendor/account-status';
            page.props.supplierAccount = account({ status: restriction });
            page.props.panelRestriction = restriction;

            const { container, unmount } = renderLayout('The page itself');
            const rail = within(
                container.querySelector('[data-slot="sidebar"]') as HTMLElement,
            );

            expect(screen.getByText('The page itself')).toBeInTheDocument();
            expect(rail.getAllByRole('link')[0]).toHaveTextContent(
                'Account Status',
            );
            expect(
                rail
                    .getAllByRole('link')
                    .map((link) => link.getAttribute('href')),
            ).toEqual([
                '/vendor/account-status',
                '/vendor/kyc',
                '/vendor/support',
                '/vendor/learning',
            ]);
            expect(
                rail.getByRole('button', { name: 'Settings' }),
            ).toBeVisible();
            expect(rail.queryByText('Dashboard')).toBeNull();
            // The bell's page does not open, so there is no bell.
            expect(
                container.querySelector('a[href="/vendor/notifications"]'),
            ).toBeNull();
            unmount();
        }
    });

    it('gives an applicant the application and Settings, and no door to the work', () => {
        page.props.supplierAccount = account();

        renderLayout();

        for (const name of ['Dashboard', 'Application & KYC']) {
            expect(screen.getByRole('link', { name })).toBeInTheDocument();
        }

        // Notifications live behind the bell in the top bar, not in the rail (owner, 2026-12-26).
        const rail = within(
            document.querySelector('[data-slot="sidebar"]') as HTMLElement,
        );
        expect(
            rail.queryByRole('link', { name: /Notifications/ }),
        ).not.toBeInTheDocument();
        expect(menu('Settings')).toBeInTheDocument();

        for (const name of [...OPERATIONAL_MENUS, 'Business']) {
            expect(
                screen.queryByRole('button', { name }),
            ).not.toBeInTheDocument();
        }
        expect(
            screen.queryByRole('link', { name: 'Learning Center' }),
        ).not.toBeInTheDocument();
    });

    it("orders an approved vendor's pages into menus, as the Partner panel does", () => {
        page.props.supplierAccount = approved();

        renderLayout();

        for (const label of ['Overview', 'Workspace']) {
            expect(screen.getByText(label)).toBeInTheDocument();
        }
        expect(
            screen.getByRole('link', { name: 'Learning Center' }),
        ).toBeInTheDocument();

        for (const [name, pages] of Object.entries(MENU_PAGES)) {
            fireEvent.click(menu(name));

            for (const page of pages) {
                expect(
                    screen.getByRole('link', { name: page }),
                ).toBeInTheDocument();
            }
        }
    });

    it("keeps a list's menu open and its entry lit on the list's own pages", () => {
        page.props.supplierAccount = approved();
        page.url = '/vendor/listings/01JLISTING';

        renderLayout();

        expect(
            screen.getByRole('link', { name: 'Product Listings' }),
        ).toHaveAttribute('aria-current', 'page');
        expect(
            screen.getByRole('link', { name: 'My Products' }),
        ).not.toHaveAttribute('aria-current');
    });

    it('shows whose portal this is', () => {
        page.props.supplierAccount = account({ unread_notifications: 3 });

        renderLayout();

        /*
         * The business is named at the head of the rail; the top bar's
         * account button carries the name too, so look in the rail.
         */
        const rail = within(
            document.querySelector('[data-slot="sidebar"]') as HTMLElement,
        );

        expect(rail.getByText('Zulu Traders Ltd')).toBeInTheDocument();
        expect(rail.getByText('SUP-260921-ABCD')).toBeInTheDocument();
    });

    it('renders every label in Bangla and none in English', () => {
        page.props.translations = bangla;
        page.props.supplierAccount = account({ operational: true });
        page.url = '/vendor/wallet';

        renderLayout();

        const rail = within(
            document.querySelector('[data-slot="sidebar"]') as HTMLElement,
        );
        // The same pages as tabs on the page itself, which only a phone shows.
        const tabs = within(screen.getByRole('navigation', { name: 'অর্থ' }));

        expect(tabs.getByRole('link', { name: 'ওয়ালেট' })).toBeInTheDocument();

        for (const name of [
            'ড্যাশবোর্ড',
            'লার্নিং সেন্টার',
            'ওয়ালেট',
            'পাওনা',
            'উত্তোলন',
        ]) {
            expect(rail.getByRole('link', { name })).toBeInTheDocument();
        }
        for (const name of ['পণ্য', 'অর্ডার', 'অর্থ', 'ব্যবসা', 'সেটিংস']) {
            expect(menu(name)).toBeInTheDocument();
        }

        expect(
            screen.queryByRole('link', { name: 'Dashboard' }),
        ).not.toBeInTheDocument();
        expect(screen.getByText('সংক্ষিপ্ত চিত্র')).toBeInTheDocument();
    });

    it('offers a skip link to the main content', () => {
        page.props.supplierAccount = account();

        renderLayout();

        expect(
            screen.getByRole('link', { name: 'Skip to content' }),
        ).toHaveAttribute('href', '#supplier-main');
        expect(screen.getByRole('main')).toHaveAttribute('id', 'supplier-main');
    });

    /*
     * The top bar's account button, like the account picture on Banij's own
     * bar: the business's initials in a circle (mobile redesign, 2026-12-15),
     * named for the business so a screen reader says whose portal it opens.
     */
    it("puts the business's initials on the account button", () => {
        page.props.supplierAccount = account();

        renderLayout();

        expect(
            within(
                screen.getByRole('button', { name: 'Zulu Traders Ltd' }),
            ).getByText('ZL'),
        ).toBeInTheDocument();
    });

    /*
     * The same bell as Banij's own bar, with the vendor's own count; vendor
     * pages carry no notification list, so it opens the notifications page.
     */
    it('puts a bell in the top bar that counts the unread and opens the notifications page', () => {
        page.props.supplierAccount = account({ unread_notifications: 3 });

        renderLayout();

        const bell = screen.getByRole('link', { name: '3 unread' });

        expect(bell).toHaveAttribute('href', '/vendor/notifications');
        expect(within(bell).getByText('3')).toBeInTheDocument();
    });

    /*
     * Search pages looks through the portal's own list — never Banij's —
     * under the rail's own section names, and offers no section the vendor
     * cannot open yet.
     */
    it("searches only the vendor's own pages, each naming the rail's section", async () => {
        page.props.supplierAccount = account();

        renderLayout();

        fireEvent.keyDown(document, { key: 'k', ctrlKey: true });

        const results = await screen.findByRole('listbox');

        expect(
            new Set(
                within(results)
                    .getAllByRole('option')
                    .map(
                        (option) =>
                            option.querySelector('[data-menu]')?.textContent,
                    ),
            ),
        ).toEqual(new Set(['Workspace', 'Settings']));
        expect(
            within(results).getByRole('option', { name: 'Application & KYC' }),
        ).toBeInTheDocument();

        for (const name of ['My Products', 'Wallet', 'Learning Center']) {
            expect(
                within(results).queryByRole('option', { name }),
            ).not.toBeInTheDocument();
        }
    });

    /*
     * Reads the current path from Inertia's own shared page.url, not
     * `window.location` — the latter is empty during SSR and only real once
     * hydrated, which made React log a hydration mismatch on every load of
     * this page (caught in browser verification, not by an earlier version
     * of this test suite, which never asserted on the active state at all).
     * The shared `NavMain` marks the active row both visually
     * (`data-active`, which `SidebarMenuButton` styles from) and for
     * assistive tech (`aria-current="page"`, the same on every portal's
     * sidebar since they all render through `NavMain`).
     */
    it('marks the current page active from the page URL, not window.location', () => {
        page.props.supplierAccount = account();
        page.url = '/vendor/dashboard';

        renderLayout();

        const active = screen.getByRole('link', { name: 'Dashboard' });
        const inactive = screen.getByRole('link', {
            name: 'Application & KYC',
        });

        expect(active).toHaveAttribute('data-active', 'true');
        expect(active).toHaveAttribute('aria-current', 'page');
        expect(inactive).toHaveAttribute('data-active', 'false');
        expect(inactive).not.toHaveAttribute('aria-current');
    });
});
