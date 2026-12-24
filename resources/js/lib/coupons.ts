import type { CouponState } from '@/components/coupon-form';
import type { StatusTone } from '@/lib/status';

/** Each coupon state's pill (D124). The label always says it in words. */
export const COUPON_TONES: Record<CouponState, StatusTone> = {
    on: 'success',
    off: 'neutral',
    scheduled: 'info',
    expired: 'neutral',
    used_up: 'warning',
    archived: 'neutral',
};

/** A day, as the coupon pages write dates. */
export function couponDay(value: string): string {
    return new Date(value).toLocaleDateString(undefined, {
        dateStyle: 'medium',
    });
}
