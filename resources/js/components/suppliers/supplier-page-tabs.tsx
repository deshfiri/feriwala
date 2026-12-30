import { Link, usePage } from '@inertiajs/react';
import { useRef } from 'react';
import { useKeepInView } from '@/components/section-tabs';
import { EDGE_TAB, TAB_ROW, tabLook } from '@/components/tab-look';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useOpeningPath } from '@/hooks/use-opening-path';
import { useSlidingLine } from '@/hooks/use-sliding-line';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { index as supplierListingLots } from '@/routes/admin/supplier-listing-lots';
import { index as supplierListings } from '@/routes/admin/supplier-listings';
import { index as supplierOffers } from '@/routes/admin/supplier-offers';
import { index as supplierPayables } from '@/routes/admin/supplier-payables';
import { index as supplierPurchaseInvoices } from '@/routes/admin/supplier-purchase-invoices';
import { index as supplierStock } from '@/routes/admin/supplier-stock';
import { index as supplierStockOrders } from '@/routes/admin/supplier-stock-orders';
import { index as supplierWallets } from '@/routes/admin/supplier-wallets';
import { index as supplierWithdrawals } from '@/routes/admin/supplier-withdrawals';

export type SupplierPageSet = 'products' | 'payments';

type Tab = { key: string; href: string; permission: string };

/**
 * The supplier pages that share one entry under Supplier Management, in the
 * order their tabs show. Each needs its own permission, as its route does.
 */
export const SUPPLIER_PAGE_SETS: Record<SupplierPageSet, () => Tab[]> = {
    products: () => [
        {
            key: 'listings',
            href: supplierListings().url,
            permission: 'supplier_listing.view',
        },
        {
            key: 'batches',
            href: supplierListingLots().url,
            permission: 'supplier_listing.view',
        },
        {
            key: 'offers',
            href: supplierOffers().url,
            permission: 'supplier_pricing.view',
        },
        {
            key: 'availability',
            href: supplierStock().url,
            permission: 'supplier_stock.view',
        },
        {
            key: 'stock_orders',
            href: supplierStockOrders().url,
            permission: 'supplier_stock.view',
        },
    ],
    payments: () => [
        {
            key: 'payables',
            href: supplierPayables().url,
            permission: 'supplier_payable.view',
        },
        {
            key: 'purchase_invoices',
            href: supplierPurchaseInvoices().url,
            permission: 'supplier_payable.view',
        },
        {
            key: 'wallets',
            href: supplierWallets().url,
            permission: 'supplier_payable.view',
        },
        {
            key: 'withdrawals',
            href: supplierWithdrawals().url,
            permission: 'withdrawal.view',
        },
    ],
};

/** The pages of one set this person may open. */
export function supplierPagesFor(
    set: SupplierPageSet,
    permissions: Record<string, boolean>,
): Tab[] {
    return SUPPLIER_PAGE_SETS[set]().filter(
        (tab) => permissions[tab.permission],
    );
}

/**
 * Links across the supplier pages that share one menu entry (Products &
 * Offers), so moving between them is one click on the page itself
 * rather than another line in the sidebar. Real links, so each page keeps its
 * own address, history and permission check.
 */
export default function SupplierPageTabs({ set }: { set: SupplierPageSet }) {
    const { t } = useTranslation();
    const { isCurrentUrl } = useCurrentUrl();
    const permissions = usePage().props.permissions ?? {};
    const tabs = supplierPagesFor(set, permissions);
    const rowRef = useRef<HTMLElement>(null);
    const opening = useOpeningPath();
    const activeKey = (
        tabs.find((tab) => tab.href === opening) ??
        tabs.find((tab) => isCurrentUrl(tab.href))
    )?.key;

    useKeepInView(rowRef, `[data-tab-key="${activeKey}"]`);
    useSlidingLine(rowRef, `vendor-tabs-${set}`, activeKey);

    if (tabs.length < 2) {
        return null;
    }

    return (
        <nav
            ref={rowRef}
            data-stays={`vendor-tabs-${set}`}
            aria-label={t('nav.supplier_tabs.label')}
            className={cn(
                TAB_ROW,
                'max-w-full snap-x scrollbar-none gap-1 overflow-x-auto',
            )}
        >
            {tabs.map((tab) => {
                const active = tab.key === activeKey;

                return (
                    <Link
                        key={tab.key}
                        data-tab-key={tab.key}
                        href={tab.href}
                        prefetch
                        cacheFor="5s"
                        aria-current={active ? 'page' : undefined}
                        className={cn(
                            'focus-visible:ring-ring flex shrink-0 grow snap-start items-center justify-center text-sm focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset sm:grow-0',
                            EDGE_TAB,
                            tabLook(active),
                        )}
                    >
                        {t(`nav.supplier_tabs.${tab.key}`)}
                    </Link>
                );
            })}
        </nav>
    );
}
