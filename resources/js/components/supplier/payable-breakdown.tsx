import MoneyAmount from '@/components/money-amount';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';

/** What a vendor payable comes to, line by line, as the server worked it out. */
export type PayableBreakdown = {
    /** Where the money is: paid, waiting to be, or closed with nothing to pay. */
    state: 'paid' | 'waiting' | 'closed';
    goods: Money;
    taken_off: { label: string; quantity: number; amount: Money }[];
    /** Null when it has none, or one that comes to nothing. */
    platform_fee: { percent: string; base: Money; amount: Money } | null;
    net: Money;
};

/**
 * What Banij owes a vendor for the goods, from every unit asked for down to what the
 * vendor gets (D131, D140). The same list for the vendor and for staff; only the last
 * line is worded for its reader. Nothing here adds anything up.
 */
export function PayableBreakdownList({
    breakdown,
    quantity,
    rate,
    forStaff = false,
}: {
    breakdown: PayableBreakdown;
    quantity: number;
    rate: Money;
    forStaff?: boolean;
}) {
    const { t, locale } = useTranslation();
    const { state, platform_fee: fee } = breakdown;

    const row = (label: string, amount: Money, debit = false) => (
        <div key={label} className="flex justify-between gap-4">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="shrink-0">
                {debit ? '−' : ''}
                <MoneyAmount amount={amount} />
            </dd>
        </div>
    );

    return (
        <div className="text-sm">
            <dl className="space-y-1.5" data-test="payable-breakdown">
                {row(
                    t('supplier.payables.breakdown.goods', {
                        quantity: quantity.toLocaleString(locale),
                        rate: rate.formatted,
                    }),
                    breakdown.goods,
                )}
                {breakdown.taken_off.map((line) =>
                    row(
                        t('supplier.payables.breakdown.taken_off', {
                            reason: line.label,
                            quantity: line.quantity.toLocaleString(locale),
                        }),
                        line.amount,
                        true,
                    ),
                )}
                {fee &&
                    row(
                        t('supplier.payables.breakdown.platform_fee', {
                            percent: fee.percent,
                            amount: fee.base.formatted,
                        }),
                        fee.amount,
                        true,
                    )}
                <div className="border-border flex justify-between gap-4 border-t pt-2 font-semibold">
                    <dt>
                        {t(
                            `supplier.payables.breakdown.${forStaff ? 'staff' : 'vendor'}.${state}`,
                        )}
                    </dt>
                    <dd className="shrink-0">
                        <MoneyAmount amount={breakdown.net} />
                    </dd>
                </div>
            </dl>
            {fee && state === 'waiting' && !forStaff && (
                <p className="text-muted-foreground mt-2">
                    {t('supplier.payables.breakdown.rate_may_change')}
                </p>
            )}
        </div>
    );
}

/** How far a payable is on the way to being paid, by its own rule (D131). */
export function PayableProgress({
    payable,
    className,
}: {
    payable: {
        paid_on_approval: boolean;
        quantity: number;
        approved_quantity: number | null;
        eligible_at: string | null;
        delivered_at: string | null;
        payment_settled_at: string | null;
    };
    className?: string;
}) {
    const { t } = useTranslation();

    const [first, second] = payable.paid_on_approval
        ? [
              t('supplier.payables.paid_on_approval'),
              payable.eligible_at
                  ? t('supplier.payables.approved_units', {
                        approved: String(payable.approved_quantity),
                        quantity: String(payable.quantity),
                    })
                  : t('supplier.payables.awaiting_approval'),
          ]
        : [
              payable.delivered_at
                  ? t('supplier.payables.delivered')
                  : t('supplier.payables.awaiting_delivery'),
              payable.payment_settled_at
                  ? t('supplier.payables.payment_settled')
                  : t('supplier.payables.awaiting_payment'),
          ];

    return (
        <p className={cn('text-muted-foreground text-sm', className)}>
            {first}
            {' · '}
            {second}
        </p>
    );
}
