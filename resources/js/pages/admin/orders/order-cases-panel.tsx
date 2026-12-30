import { Link } from '@inertiajs/react';
import { PackageReturn } from '@/components/icons';
import { Button } from '@/components/ui/button';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';

/** One return or exchange on the order, as staff read it from the order (D35). */
export type AdminOrderCase = {
    id: string;
    reference: string;
    exchange_number: string | null;
    kind: 'return' | 'exchange';
    kind_label: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    reason: string;
    initiator: string | null;
    responsibility: string | null;
    quantity: number;
    charges: Money | null;
    refund: Money | null;
    exchange_order: { reference: string; url: string } | null;
    previous_exchange: string | null;
    requested_at: string | null;
    updated_at: string | null;
    url: string;
};

/**
 * The order's returns and exchanges: who asked and why, who bears it, what it
 * costs, the replacement it sent and when — each opening on its case page,
 * where the case is worked. Nothing is shown when there are none.
 */
export default function OrderCasesPanel({
    cases,
    openUrl = null,
}: {
    cases: AdminOrderCase[];
    /** Where staff open a new return or exchange on this order; null when they may not. */
    openUrl?: string | null;
}) {
    const { t, locale } = useTranslation();

    if (cases.length === 0 && openUrl === null) {
        return null;
    }

    const when = (value: string | null) =>
        value === null ? '—' : new Date(value).toLocaleString(locale);

    return (
        <SectionCard
            title={t('orders.admin.order_cases.title')}
            description={t('orders.admin.order_cases.description')}
            actions={
                openUrl ? (
                    <Button asChild size="sm" variant="outline">
                        <Link href={openUrl} data-test="open-case">
                            <PackageReturn
                                className="size-4"
                                aria-hidden="true"
                            />
                            {t('orders.admin.order_cases.open')}
                        </Link>
                    </Button>
                ) : undefined
            }
        >
            {cases.length === 0 && (
                <p className="text-muted-foreground text-sm">
                    {t('orders.admin.order_cases.none')}
                </p>
            )}
            <ul className="divide-y" data-test="order-cases">
                {cases.map((item) => (
                    <li
                        key={item.id}
                        className="space-y-2 py-3 first:pt-0 last:pb-0"
                        data-test="order-case"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex flex-wrap items-center gap-2">
                                <Link
                                    href={item.url}
                                    className="font-mono text-sm font-medium underline-offset-4 hover:underline"
                                >
                                    {item.exchange_number ?? item.reference}
                                </Link>
                                <span className="text-muted-foreground text-xs">
                                    {item.kind_label}
                                </span>
                                <StatusPill
                                    tone={item.status_tone}
                                    label={item.status_label}
                                />
                            </div>
                            <span className="text-muted-foreground text-xs">
                                {when(item.requested_at)}
                            </span>
                        </div>
                        <dl className="text-muted-foreground grid grid-cols-2 gap-x-4 gap-y-1 text-xs sm:grid-cols-3">
                            <Fact label={t('orders.admin.order_cases.reason')}>
                                {item.reason}
                            </Fact>
                            <Fact
                                label={t('orders.admin.order_cases.initiator')}
                            >
                                {item.initiator ?? '—'}
                            </Fact>
                            <Fact
                                label={t(
                                    'orders.admin.order_cases.responsibility',
                                )}
                            >
                                {item.responsibility ?? '—'}
                            </Fact>
                            <Fact
                                label={t('orders.admin.order_cases.quantity')}
                            >
                                {item.quantity}
                            </Fact>
                            <Fact label={t('orders.admin.order_cases.charges')}>
                                {item.charges ? (
                                    <MoneyAmount amount={item.charges} />
                                ) : (
                                    '—'
                                )}
                            </Fact>
                            <Fact label={t('orders.admin.order_cases.refund')}>
                                {item.refund ? (
                                    <MoneyAmount amount={item.refund} />
                                ) : (
                                    '—'
                                )}
                            </Fact>
                            {item.exchange_order && (
                                <Fact
                                    label={t(
                                        'orders.admin.order_cases.replacement',
                                    )}
                                >
                                    <Link
                                        href={item.exchange_order.url}
                                        className="text-foreground font-mono underline-offset-4 hover:underline"
                                    >
                                        {item.exchange_order.reference}
                                    </Link>
                                </Fact>
                            )}
                            {item.previous_exchange && (
                                <Fact
                                    label={t(
                                        'orders.admin.order_cases.previous',
                                    )}
                                >
                                    <span className="font-mono">
                                        {item.previous_exchange}
                                    </span>
                                </Fact>
                            )}
                            <Fact label={t('orders.admin.order_cases.updated')}>
                                {when(item.updated_at)}
                            </Fact>
                        </dl>
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

function Fact({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="min-w-0">
            <dt>{label}</dt>
            <dd className="text-foreground truncate">{children}</dd>
        </div>
    );
}
