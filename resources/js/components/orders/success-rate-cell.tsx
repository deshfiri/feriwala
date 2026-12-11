import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';

export type SuccessRate = {
    rate: number | null;
    parcels: number | null;
    tone: StatusTone;
} | null;

/**
 * The customer's courier record in an order list (D47): delivered parcels out
 * of a hundred, and how many parcels that is. The same on every order list.
 */
export default function SuccessRateCell({
    rate,
    checkable = true,
}: {
    rate: SuccessRate | undefined;
    /** Whether the couriers could be asked about this order's customer at all. */
    checkable?: boolean;
}) {
    const { t } = useTranslation();

    if (rate && rate.rate !== null) {
        return (
            <div
                className="flex flex-col items-start gap-0.5"
                data-test="order-success-rate"
            >
                <StatusPill
                    tone={rate.tone}
                    label={t('orders.admin.success_rate.score', {
                        rate: String(rate.rate),
                    })}
                />
                {rate.parcels !== null && (
                    <span className="text-muted-foreground text-xs tabular-nums">
                        {t('orders.admin.success_rate.parcels', {
                            count: String(rate.parcels),
                        })}
                    </span>
                )}
            </div>
        );
    }

    return (
        <span className="text-muted-foreground text-xs">
            {checkable ? t('orders.admin.success_rate.unchecked') : '—'}
        </span>
    );
}
