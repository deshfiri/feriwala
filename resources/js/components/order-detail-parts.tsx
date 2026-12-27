import { CreditCard, PackageCheck, Truck, Wallet } from 'lucide-react';
import type { ReactNode } from 'react';
import MoneyAmount from '@/components/money-amount';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import type { PlatformFeeLine } from '@/types/orders';
import { cn } from '@/lib/utils';

/**
 * The four facts staff look for first on an order, in one row at the top:
 * what it comes to and how it is paid, where it stands, whether the money is
 * in, and where the parcel is. The same row on the admin and partner pages.
 */
export function OrderSummaryStrip({
    total,
    paymentMethod,
    stage,
    stageTone,
    status,
    payment,
    paymentTone,
    paymentHint,
    delivery,
    deliveryTone,
    deliveryHint,
}: {
    total: Money;
    paymentMethod: string | null;
    stage: string;
    stageTone: StatusTone;
    status?: string | null;
    payment: string | null;
    paymentTone: StatusTone;
    paymentHint?: string | null;
    delivery: string;
    deliveryTone: StatusTone;
    deliveryHint?: string | null;
}) {
    const { t } = useTranslation();
    // Every card the same shape: label, a value on one line, and a line under
    // it — blank where there is nothing to add — so the four stay one height.
    const line = (value: ReactNode) => (
        <span
            className="block truncate"
            title={typeof value === 'string' ? value : undefined}
        >
            {value}
        </span>
    );
    const under = (text: string | null | undefined) =>
        text && text.trim() !== '' ? text : '\u00a0';

    return (
        // Two to a row even on a phone, so the facts stay together at the top.
        <StatCardGrid className="grid-cols-2">
            <StatCard
                label={t('orders.view.total')}
                // The card's own figure size, not the money's small default.
                value={line(<MoneyAmount amount={total} size="inherit" />)}
                hint={under(paymentMethod)}
                icon={Wallet}
                tone="brand"
            />
            <StatCard
                label={t('orders.view.status')}
                value={line(stage)}
                hint={under(status && status !== stage ? status : null)}
                icon={PackageCheck}
                tone={stageTone}
            />
            <StatCard
                label={t('orders.view.payment')}
                value={line(payment ?? '—')}
                hint={under(paymentHint)}
                icon={CreditCard}
                tone={paymentTone}
            />
            <StatCard
                label={t('orders.view.delivery')}
                value={line(delivery)}
                hint={under(deliveryHint)}
                icon={Truck}
                tone={deliveryTone}
            />
        </StatCardGrid>
    );
}

/**
 * A payment status in the few words the summary row has room for. The full
 * wording stays on the Payment card.
 */
export function paymentShort(
    t: (key: string) => string,
    status: string | null | undefined,
): string | null {
    if (!status) {
        return null;
    }

    const short = `orders.view.payment_short.${status}`;
    const words = t(short);

    return words === short
        ? t(`orders.admin.payment_statuses.${status}`)
        : words;
}

/** A payment status as a tone, so the strip colours it the way a status pill would. */
export function paymentTone(status: string | null | undefined): StatusTone {
    switch (status) {
        case 'paid':
            return 'success';
        case 'failed':
        case 'cancelled':
        case 'reconciliation_required':
            return 'danger';
        case 'refunded':
        case 'partially_refunded':
            return 'neutral';
        case undefined:
        case null:
            return 'neutral';
        default:
            return 'warning';
    }
}

export type OrderTotalsData = {
    subtotal: Money;
    discount: Money | null;
    delivery: Money;
    /** A delivery-charge rule set it to zero on purpose. */
    delivery_free?: boolean;
    /** The area the charge was priced for, already translated. */
    delivery_area?: string | null;
    tax: Money | null;
    cod_fee?: Money | null;
    /** One additional charge on a wholesale order, by the name staff gave it (D71). */
    extra_charge?: { amount: Money; label: string } | null;
    platform_fee?: PlatformFeeLine | null;
    total: Money;
};

/** A delivery status as a tone, for the summary row. */
export function deliveryTone(status: string): StatusTone {
    if (['delivered'].includes(status)) {
        return 'success';
    }

    if (
        ['failed_delivery', 'returned', 'refunded', 'cancelled'].includes(
            status,
        )
    ) {
        return 'danger';
    }

    if (['not_shipped', 'on_hold'].includes(status)) {
        return 'neutral';
    }

    return 'info';
}

/**
 * What the order comes to, under its products, the way an invoice reads:
 * each charge on its own line and the total last, set apart.
 */
export function OrderTotals({
    totals,
    note,
}: {
    totals: OrderTotalsData;
    /** Beside the figures: the coupon, the invoice number. */
    note?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex w-full flex-col gap-4 py-2 sm:flex-row sm:items-start sm:justify-between">
            <div className="text-muted-foreground min-w-0 space-y-1 text-xs empty:hidden">
                {note}
            </div>
            <dl className="w-full space-y-2 text-sm sm:ms-auto sm:max-w-xs">
                <TotalRow label={t('orders.summary.subtotal')}>
                    <MoneyAmount amount={totals.subtotal} />
                </TotalRow>
                {totals.discount && (
                    <TotalRow label={t('orders.summary.discount')}>
                        <MoneyAmount
                            amount={totals.discount}
                            direction="debit"
                        />
                    </TotalRow>
                )}
                <TotalRow
                    label={
                        totals.delivery_area
                            ? `${t('orders.summary.delivery')} (${totals.delivery_area})`
                            : t('orders.summary.delivery')
                    }
                >
                    {totals.delivery_free ? (
                        t('delivery_charges.free')
                    ) : (
                        <MoneyAmount amount={totals.delivery} />
                    )}
                </TotalRow>
                {totals.tax && (
                    <TotalRow label={t('orders.summary.tax')}>
                        <MoneyAmount amount={totals.tax} />
                    </TotalRow>
                )}
                {totals.cod_fee && (
                    <TotalRow label={t('orders.summary.cod_fee')}>
                        <MoneyAmount amount={totals.cod_fee} />
                    </TotalRow>
                )}
                {totals.extra_charge && (
                    <TotalRow label={totals.extra_charge.label}>
                        <MoneyAmount amount={totals.extra_charge.amount} />
                    </TotalRow>
                )}
                {totals.platform_fee && (
                    <TotalRow
                        label={t('platform_fee.line', {
                            percent: totals.platform_fee.percent,
                        })}
                    >
                        <MoneyAmount amount={totals.platform_fee.amount} />
                    </TotalRow>
                )}
                <TotalRow label={t('orders.view.grand_total')} strong>
                    <MoneyAmount amount={totals.total} />
                </TotalRow>
            </dl>
        </div>
    );
}

function TotalRow({
    label,
    strong = false,
    children,
}: {
    label: string;
    strong?: boolean;
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'flex items-baseline justify-between gap-4',
                strong && 'border-t pt-2 text-base font-semibold',
            )}
        >
            <dt className={cn(!strong && 'text-muted-foreground')}>{label}</dt>
            <dd className="text-right tabular-nums">{children}</dd>
        </div>
    );
}
