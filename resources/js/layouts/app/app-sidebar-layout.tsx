import { AccountBadge } from '@/components/account-badge';
import { HeaderUserMenu } from '@/components/header/header-account-menu';
import NotificationMenu from '@/components/notification-menu';
import PartnerHeaderTools from '@/components/partner-header-tools';
import { useNavigation } from '@/hooks/use-navigation';
import { useTranslation } from '@/hooks/use-translation';
import { useWorkingAccount } from '@/hooks/use-working-account';
import { AppFrame } from '@/layouts/app/app-frame';
import { dashboard } from '@/routes';
import { dashboard as adminDashboard } from '@/routes/admin';
import { index as productCatalogue } from '@/routes/admin/catalog/products';
import { index as adminOrders } from '@/routes/admin/orders';
import { index as shipments } from '@/routes/admin/shipments';
import { index as productsIndex } from '@/routes/catalog';
import { index as businessOrders } from '@/routes/orders';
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
    const account = useWorkingAccount();

    return (
        <AppFrame
            breadcrumbs={breadcrumbs}
            mainId="main-content"
            skipLabel={t('common.nav.skip')}
            home={dashboard()}
            groups={sidebarGroups}
            footer={sidebarFooter}
            searchGroups={searchGroups}
            phoneTabs={
                account
                    ? [dashboard(), productsIndex(), businessOrders(), wallet()]
                    : [
                          adminDashboard(),
                          adminOrders(),
                          shipments(),
                          productCatalogue(),
                      ]
            }
            accountCard={account ? <AccountBadge /> : null}
            tools={<PartnerHeaderTools />}
            notifications={<NotificationMenu />}
            accountMenu={<HeaderUserMenu />}
        >
            {children}
        </AppFrame>
    );
}
