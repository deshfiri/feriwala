import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import {
    OrderChangeLines,
    OrderChangeMoneyList,
    type OrderChangeLine,
    type OrderChangeMoney,
} from '@/components/orders/order-change-details';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

/** One change made to a wholesale order, as its business reads it. */
export type OrderChangeEntry = {
    id: string;
    number: number;
    at: string | null;
    by_you: boolean;
    reason: string | null;
    total_before: Money;
    total_after: Money;
    difference: Money;
    lines: OrderChangeLine[];
    money: OrderChangeMoney[];
};

/**
 * Every change made to a wholesale order since it was placed, newest first:
 * what changed, what it came to, and where the money went. Nothing on an order
 * nobody has changed.
 */
export default function OrderChangesCard({
    changes,
}: {
    changes: OrderChangeEntry[];
}) {
    const { t, locale } = useTranslation();

    if (changes.length === 0) {
        return null;
    }

    return (
        <SectionCard title={t('orders.changes.history_title')}>
            <ol className="divide-border divide-y" data-test="order-changes">
                {changes.map((change) => (
                    <li
                        key={change.id}
                        className="space-y-3 py-4 first:pt-0 last:pb-0"
                    >
                        <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <p className="text-sm font-medium">
                                {t(
                                    change.by_you
                                        ? 'orders.changes.by_you'
                                        : 'orders.changes.by_banij',
                                )}
                            </p>
                            <p className="text-muted-foreground text-xs">
                                {change.at
                                    ? new Date(change.at).toLocaleString(locale)
                                    : '—'}
                            </p>
                        </div>
                        {change.reason && (
                            <p className="text-muted-foreground text-sm">
                                {change.reason}
                            </p>
                        )}
                        <OrderChangeLines lines={change.lines} />
                        <OrderChangeMoneyList money={change.money} />
                        <dl className="flex items-baseline justify-between gap-3 text-sm">
                            <dt className="text-muted-foreground">
                                {t('orders.changes.now_total')}
                            </dt>
                            <dd className="font-medium">
                                <MoneyAmount amount={change.total_after} />
                            </dd>
                        </dl>
                    </li>
                ))}
            </ol>
        </SectionCard>
    );
}
