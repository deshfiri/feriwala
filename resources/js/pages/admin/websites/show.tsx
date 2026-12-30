import { Head, Link } from '@inertiajs/react';
import { ClipboardList } from '@/components/icons';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import WebsiteStatusHistory from '@/components/website-status-history';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { index as adminOrders } from '@/routes/admin/orders';
import { index } from '@/routes/admin/websites';
import type { WebsiteDetail } from '@/types/website';

type Props = {
    website: WebsiteDetail;
    can: { view_orders: boolean };
};

/**
 * A partner storefront for staff who may only look: its status and the moves
 * it has made. Those who may change it have both on its Banij Link instead
 * (owner, 2026-12-21), and are sent there.
 */
export default function AdminWebsiteShow({ website, can }: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={website.name} />

            <WebsiteWorkspace
                website={website}
                scope="admin"
                current="history"
                canManage={false}
            >
                <PageHeader
                    title={t('website.menu.history')}
                    actions={
                        can.view_orders && (
                            <Button size="sm" variant="outline" asChild>
                                <Link
                                    href={adminOrders({
                                        query: {
                                            website: website.id,
                                            source: 'website',
                                        },
                                    })}
                                >
                                    <ClipboardList aria-hidden="true" />
                                    {t('website.admin.manage_orders')}
                                </Link>
                            </Button>
                        )
                    }
                />

                <SectionCard title={t('website.show.history')}>
                    <WebsiteStatusHistory history={website.history} />
                </SectionCard>
            </WebsiteWorkspace>
        </>
    );
}

AdminWebsiteShow.layout = {
    breadcrumbs: [
        {
            title: 'nav.partner_websites',
            href: index(),
        },
    ],
};
