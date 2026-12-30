import { Head, router } from '@inertiajs/react';
import {
    ListChecks,
    MessageSquareLock,
    ShieldAlert,
    SlidersHorizontal,
    PackageSend,
} from '@/components/icons';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { index } from '@/routes/admin/fraud-protection';
import CourierServices from './courier-services';
import Lists from './lists';
import OrdersToCheck from './orders-to-check';
import Rules from './rules';
import type { FraudProtectionProps } from './types';
import WebsiteCodes from './website-codes';

const icons = {
    orders: ShieldAlert,
    lists: ListChecks,
    rules: SlidersHorizontal,
    couriers: PackageSend,
    websites: MessageSquareLock,
};

/**
 * Admin → Fraud protection (D47). Each tab is its own address and only its own
 * data is sent.
 */
export default function FraudProtection(props: FraudProtectionProps) {
    const { t } = useTranslation();
    const { tab, enabled, can } = props;

    return (
        <>
            <Head title={t('fraud.title')} />

            <PageContainer>
                <PageHeader
                    title={t('fraud.title')}
                    actions={
                        <StatusPill
                            tone={enabled ? 'success' : 'neutral'}
                            label={t(
                                enabled
                                    ? 'fraud.status.on'
                                    : 'fraud.status.off',
                            )}
                        />
                    }
                />

                <SectionTabs
                    items={(Object.keys(icons) as (keyof typeof icons)[]).map(
                        (key) => ({
                            key,
                            label:
                                key === 'orders' && props.held_count > 0
                                    ? `${t('fraud.tabs.orders')} (${props.held_count})`
                                    : t(`fraud.tabs.${key}`),
                            icon: icons[key],
                        }),
                    )}
                    active={tab}
                    onChange={(key) =>
                        router.get(
                            index({ query: { tab: key } }),
                            {},
                            { preserveScroll: true },
                        )
                    }
                />

                <SectionTabPanel tab={tab} active={tab}>
                    {!enabled && (tab === 'orders' || tab === 'rules') && (
                        <Notice tone="info">
                            {t('fraud.status.off_hint')}
                        </Notice>
                    )}

                    {props.orders && (
                        <OrdersToCheck
                            orders={props.orders}
                            view={props.view}
                        />
                    )}
                    {props.entries && (
                        <Lists entries={props.entries} canEdit={can.review} />
                    )}
                    {props.settings && props.rules && (
                        <Rules
                            settings={props.settings}
                            rules={props.rules}
                            canEdit={can.manage_settings}
                        />
                    )}
                    {props.couriers && (
                        <CourierServices
                            services={props.couriers}
                            canEdit={can.manage_couriers}
                        />
                    )}
                    {props.websites && (
                        <WebsiteCodes
                            websites={props.websites}
                            verification={props.verification}
                            canEdit={can.manage_settings}
                        />
                    )}
                </SectionTabPanel>
            </PageContainer>
        </>
    );
}

FraudProtection.layout = {
    breadcrumbs: [{ title: 'nav.fraud_protection', href: index() }],
};
