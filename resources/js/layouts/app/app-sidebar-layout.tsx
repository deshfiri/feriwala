import { usePage } from '@inertiajs/react';
import {
    ClipboardList,
    House,
    LayoutGrid,
    BookMarked,
    Users,
    Wallet,
} from '@/components/icons';
import { AccountBadge } from '@/components/account-badge';
import { HeaderUserMenu } from '@/components/header/header-account-menu';
import NotificationMenu from '@/components/notification-menu';
import PartnerHeaderTools from '@/components/partner-header-tools';
import { useNavigation } from '@/hooks/use-navigation';
import { useTranslation } from '@/hooks/use-translation';
import { usePanelAccount } from '@/hooks/use-working-account';
import { AppFrame } from '@/layouts/app/app-frame';
import { dashboard } from '@/routes';
import { restricted as accountStatus } from '@/routes/account';
import { index as accountDirectory } from '@/routes/admin/accounts';
import { mine as myProducts } from '@/routes/catalog';
import { status as onboardingStatus } from '@/routes/onboarding';
import { index as wholesaleOrders } from '@/routes/wholesale/orders';
import { dashboard as adminDashboard } from '@/routes/admin';
import { index as productCatalogue } from '@/routes/admin/catalog/products';
import {
    index as adminOrders,
    storefront as adminStorefrontOrders,
    wholesale as adminWholesaleOrders,
} from '@/routes/admin/orders';
import { index as productsIndex } from '@/routes/catalog';
import {
    index as businessOrders,
    storefront as businessStorefrontOrders,
    wholesale as businessWholesaleOrders,
} from '@/routes/orders';
import { show as wallet } from '@/routes/wallet';
import type { AppLayoutProps } from '@/types';

/**
 * Banij's own panels, admin and Partner, in the shared frame
 * ({@see AppFrame}). The pages come from `useNavigation`, read once for the
 * rail and Search alike; the account card, the Partner's wallet and cart,
 * the notification list and the account menu from Banij's own session. An
 * administrator has no account, so no card, wallet or cart.
 */
export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const { t } = useTranslation();
    const { sidebarGroups, sidebarFooter, searchGroups } = useNavigation();
    const account = usePanelAccount();
    // Suspended or closed: neither the wallet nor the bell opens (D147, D148).
    const restricted = Boolean(usePage().props.panelRestriction);

    return (
        <AppFrame
            breadcrumbs={breadcrumbs}
            mainId="main-content"
            skipLabel={t('common.nav.skip')}
            home={restricted ? accountStatus() : dashboard()}
            groups={sidebarGroups}
            footer={sidebarFooter}
            searchGroups={searchGroups}
            phoneTabs={
                account
                    ? [
                          {
                              title: t('nav.tab_bar.home'),
                              icon: House,
                              pages: [
                                  dashboard(),
                                  onboardingStatus(),
                                  accountStatus(),
                              ],
                          },
                          {
                              title: t('nav.sections.orders'),
                              icon: ClipboardList,
                              pages: [
                                  businessOrders(),
                                  businessWholesaleOrders(),
                                  wholesaleOrders(),
                              ],
                              ownTabs: [
                                  businessStorefrontOrders(),
                                  businessWholesaleOrders(),
                              ],
                          },
                          {
                              title: t('nav.products'),
                              icon: BookMarked,
                              pages: [productsIndex(), myProducts()],
                          },
                          {
                              title: t('nav.wallet'),
                              icon: Wallet,
                              pages: [wallet()],
                              pageOnly: true,
                          },
                      ]
                    : [
                          {
                              title: t('nav.dashboard'),
                              icon: LayoutGrid,
                              pages: [adminDashboard()],
                          },
                          {
                              title: t('nav.sections.orders'),
                              icon: ClipboardList,
                              pages: [adminOrders()],
                              ownTabs: [
                                  adminStorefrontOrders(),
                                  adminWholesaleOrders(),
                              ],
                          },
                          {
                              title: t('nav.products'),
                              icon: BookMarked,
                              pages: [productCatalogue()],
                          },
                          {
                              title: t('nav.partners'),
                              icon: Users,
                              pages: [accountDirectory()],
                          },
                      ]
            }
            accountCard={account ? <AccountBadge /> : null}
            tools={restricted ? null : <PartnerHeaderTools />}
            notifications={restricted ? null : <NotificationMenu />}
            accountMenu={<HeaderUserMenu />}
        >
            {children}
        </AppFrame>
    );
}
