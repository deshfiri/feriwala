import { router } from '@inertiajs/react';
import SectionTabs from '@/components/section-tabs';

export type CouponTab = { value: string; label: string; url: string };

/**
 * The tabs of the Coupons page (D124, D156): Banij's coupons by module, and the
 * discounts on packages. Each opens an address of its own.
 */
export default function CouponTabs({
    tabs,
    active,
}: {
    tabs: CouponTab[];
    active: string;
}) {
    if (tabs.length < 2) {
        return null;
    }

    return (
        <SectionTabs
            items={tabs.map((tab) => ({ key: tab.value, label: tab.label }))}
            active={active}
            onChange={(key) => {
                const tab = tabs.find((one) => one.value === key);

                if (tab) {
                    router.get(tab.url, {}, { preserveScroll: true });
                }
            }}
        />
    );
}
