import { Head } from '@inertiajs/react';
import { MapPin, MapPinned, PackageCheck, Truck } from 'lucide-react';
import { useState } from 'react';
import ReturnChargeRateController from '@/actions/App/Http/Controllers/Admin/ReturnChargeRateController';
import PageContainer from '@/components/page-container';
import ReturnChargeRateCard, {
    type ReturnChargeSettings,
} from '@/components/payment/return-charge-rate-card';
import PageHeader from '@/components/page-header';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import { useTranslation } from '@/hooks/use-translation';
import AreaList from './area-list';
import DeliveryCharges, { type ChargesProps } from './delivery-charges';
import DistrictList from './district-list';
import ShipmentSettings, {
    type ShipmentRule,
    type ShipmentValues,
} from './shipment-settings';
import type { Zones } from './zones';

type Props = {
    /** Left out for someone who may not see prices. */
    charges: ChargesProps['charges'] | null;
    /** These three left out for someone who may only see prices. */
    zones: Zones | null;
    settings: ShipmentValues | null;
    rules: ShipmentRule[];
    courier_providers: { id: number; label: string }[];
    /** What a parcel coming back costs (D55); left out for someone who may not see prices. */
    return_charge?: ReturnChargeSettings | null;
    can: { edit: boolean; manage_settings: boolean; manage_charges: boolean };
};

const TABS = ['charges', 'areas', 'districts', 'shipments'] as const;
type Tab = (typeof TABS)[number];

/**
 * Admin → Delivery settings (D46): everything about delivery on one page — what
 * each zone costs, which zone every district and area is in, and what shipments
 * cost.
 */
export default function DeliverySettingsIndex({
    charges,
    zones,
    settings,
    rules,
    courier_providers: courierProviders,
    return_charge: returnCharge = null,
    can,
}: Props) {
    const { t } = useTranslation();

    const shown: Record<Tab, boolean> = {
        charges: charges !== null,
        areas: zones !== null,
        districts: zones !== null,
        shipments: settings !== null,
    };
    const icons = {
        charges: Truck,
        areas: MapPin,
        districts: MapPinned,
        shipments: PackageCheck,
    };
    const tabs = TABS.filter((tab) => shown[tab]);
    const [active, setActive] = useState<Tab>(() => {
        const asked = new URLSearchParams(window.location.search).get('tab');

        return tabs.find((tab) => tab === asked) ?? tabs[0];
    });

    return (
        <>
            <Head title={t('delivery_zones.title')} />

            <PageContainer>
                <PageHeader title={t('delivery_zones.title')} />

                <SectionTabs
                    items={tabs.map((tab) => ({
                        key: tab,
                        label: t(`delivery_zones.tabs.${tab}`),
                        icon: icons[tab],
                        hasError: tab === 'charges' && charges?.ready === false,
                    }))}
                    active={active}
                    onChange={(tab) => setActive(tab as Tab)}
                />

                {charges && (
                    <SectionTabPanel tab="charges" active={active}>
                        <div className="space-y-4 sm:space-y-6">
                            <DeliveryCharges
                                charges={charges}
                                areas={zones?.areas ?? null}
                                canManage={can.manage_charges}
                            />
                            {returnCharge && (
                                <ReturnChargeRateCard
                                    rate={returnCharge}
                                    canManage={can.manage_charges}
                                    form={ReturnChargeRateController.update.form()}
                                />
                            )}
                        </div>
                    </SectionTabPanel>
                )}

                {zones && (
                    <>
                        <SectionTabPanel tab="areas" active={active}>
                            <AreaList zones={zones} canEdit={can.edit} />
                        </SectionTabPanel>
                        <SectionTabPanel tab="districts" active={active}>
                            <DistrictList zones={zones} canEdit={can.edit} />
                        </SectionTabPanel>
                    </>
                )}

                {settings && (
                    <SectionTabPanel tab="shipments" active={active}>
                        <ShipmentSettings
                            settings={settings}
                            rules={rules}
                            courier_providers={courierProviders}
                            can={can}
                        />
                    </SectionTabPanel>
                )}
            </PageContainer>
        </>
    );
}
