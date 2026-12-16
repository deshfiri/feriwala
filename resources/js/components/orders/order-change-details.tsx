import MoneyAmount from '@/components/money-amount';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

export type OrderChangeLine = {
    name: string;
    sku: string;
    change: string;
    quantity_before: number | null;
    quantity_after: number | null;
    price_before: Money | null;
    price_after: Money | null;
};

export type OrderChangeMoney = {
    kind: string;
    amount: Money | null;
    method: string | null;
    payment: string | null;
    reference: string | null;
};

/** Each product a change touched: what it was, and what it became. */
export function OrderChangeLines({ lines }: { lines: OrderChangeLine[] }) {
    const { t } = useTranslation();

    if (lines.length === 0) {
        return null;
    }

    const became = (line: OrderChangeLine): string => {
        if (line.change === 'added') {
            return t('orders.changes.line_added', {
                quantity: String(line.quantity_after ?? 0),
            });
        }

        if (line.change === 'removed') {
            return t('orders.changes.line_removed', {
                quantity: String(line.quantity_before ?? 0),
            });
        }

        return t('orders.changes.line_quantity', {
            before: String(line.quantity_before ?? 0),
            after: String(line.quantity_after ?? 0),
        });
    };

    return (
        <ul className="divide-border divide-y rounded-lg border">
            {lines.map((line, index) => (
                <li
                    key={`${line.sku}-${index}`}
                    className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-3 py-2 text-sm"
                >
                    <span className="min-w-0 break-words">{line.name}</span>
                    <span className="text-muted-foreground tabular-nums">
                        {became(line)}
                        {line.price_before &&
                            line.price_after &&
                            line.price_before.amount !==
                                line.price_after.amount && (
                                <span className="ms-2">
                                    {t('orders.changes.line_price', {
                                        before: line.price_before.formatted,
                                        after: line.price_after.formatted,
                                    })}
                                </span>
                            )}
                    </span>
                </li>
            ))}
        </ul>
    );
}

/** Where a change's money went, with the reference it can be traced by. */
export function OrderChangeMoneyList({ money }: { money: OrderChangeMoney[] }) {
    const { t } = useTranslation();

    if (money.length === 0) {
        return null;
    }

    const label: Record<string, string> = {
        wallet_debit: t('orders.changes.charged_wallet'),
        wallet_credit: t('orders.changes.refunded_wallet'),
        balance_due_payment: t('orders.changes.paid_online'),
    };

    return (
        <dl className="space-y-1.5 text-sm">
            {money.map((entry, index) => (
                <div
                    key={`${entry.reference ?? entry.payment ?? ''}-${index}`}
                    className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5"
                >
                    <dt className="text-muted-foreground min-w-0">
                        {label[entry.kind] ?? entry.kind}
                        {(entry.reference ?? entry.payment) && (
                            <span className="block font-mono text-xs break-all">
                                {t('orders.changes.reference', {
                                    reference:
                                        entry.reference ?? entry.payment ?? '',
                                })}
                            </span>
                        )}
                    </dt>
                    <dd className="tabular-nums">
                        {entry.amount && <MoneyAmount amount={entry.amount} />}
                    </dd>
                </div>
            ))}
        </dl>
    );
}
