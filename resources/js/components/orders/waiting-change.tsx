import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import {
    SettlementSummary,
    type ChangeSettlement,
} from '@/components/orders/change-settlement';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { PlatformFeeLine } from '@/types/orders';

/** A change waiting for money (App\Domain\Order\Queries\WholesaleChangePanel). */
export type WaitingChangeData = {
    id: string;
    status: 'saved' | 'awaiting_payment';
    method: string;
    expires_at: string | null;
    amount_due: Money;
    wallet_amount: Money;
    online_amount: Money;
    /** The gateway is deciding: nothing to press until it answers. */
    confirming: boolean;
    /** A saved change worked out again against today's prices, stock and wallet. */
    preview:
        | {
              ok: true;
              totals: { total: Money; platform_fee?: PlatformFeeLine | null };
              settlement: ChangeSettlement;
          }
        | { ok: false; message: string }
        | null;
    urls: {
        finish: string | null;
        pay: string | null;
        cancel: string | null;
        top_up: string | null;
    };
};

/**
 * The change a business asked for and has not paid for yet, on its order's page:
 * what it comes to now, and how to finish it or let it go. The order itself is
 * still as it was, and says so.
 */
export default function WaitingChange({
    change,
}: {
    change: WaitingChangeData;
}) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const preview = change.preview;
    const ready = preview?.ok === true && preview.settlement.shortfall === null;

    const send = (url: string, data: Record<string, string> = {}) =>
        router.post(url, data, {
            preserveScroll: true,
            onStart: () => {
                setBusy(true);
                setError(null);
            },
            onFinish: () => setBusy(false),
            onError: (errors) => setError(Object.values(errors)[0] ?? null),
        });

    const finish = async () => {
        if (!preview?.ok || !change.urls.finish || busy) {
            return;
        }

        const amount = preview.settlement.additional;

        if (
            amount &&
            !(await confirm({
                title: t('orders.changes.confirm_more_title', {
                    amount: amount.formatted,
                }),
                description: t('orders.changes.finish_confirm', {
                    amount: amount.formatted,
                }),
                confirmLabel: t('orders.changes.finish'),
                destructive: false,
            }))
        ) {
            return;
        }

        send(change.urls.finish, {
            expected_total: preview.totals.total.amount,
        });
    };

    const cancel = async () => {
        if (
            change.urls.cancel &&
            !busy &&
            (await confirm({
                title: t('orders.changes.cancel'),
                description: t('orders.changes.cancel_confirm'),
                confirmLabel: t('orders.changes.cancel'),
            }))
        ) {
            send(change.urls.cancel);
        }
    };

    return (
        <SectionCard title={t('orders.changes.title')}>
            <div className="space-y-4 text-sm" data-test="waiting-change">
                <p className="text-muted-foreground">
                    {change.confirming
                        ? t('orders.changes.confirming_body')
                        : change.status === 'saved'
                          ? t('orders.changes.saved_body')
                          : t('orders.changes.paying_body', {
                                amount: change.online_amount.formatted,
                            })}
                </p>
                {preview?.ok && (
                    <>
                        <dl className="space-y-1.5">
                            <div className="flex items-baseline justify-between gap-3">
                                <dt className="text-muted-foreground">
                                    {t('orders.changes.now_total')}
                                </dt>
                                <dd className="font-semibold">
                                    <MoneyAmount
                                        amount={preview.totals.total}
                                    />
                                </dd>
                            </div>
                            {preview.totals.platform_fee && (
                                <div className="flex items-baseline justify-between gap-3">
                                    <dt className="text-muted-foreground">
                                        {t('platform_fee.included')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={
                                                preview.totals.platform_fee
                                                    .amount
                                            }
                                        />
                                    </dd>
                                </div>
                            )}
                        </dl>
                        <SettlementSummary settlement={preview.settlement} />
                    </>
                )}
                {preview !== null && !preview.ok && (
                    <p className="text-danger" role="alert">
                        {preview.message}
                    </p>
                )}
                {error && (
                    <p className="text-danger" role="alert">
                        {error}
                    </p>
                )}
                {change.expires_at && !change.confirming && (
                    <p className="text-muted-foreground text-xs">
                        {t('orders.changes.until', {
                            time: new Date(change.expires_at).toLocaleString(
                                locale,
                            ),
                        })}
                    </p>
                )}
                <div className="flex flex-wrap gap-2 max-sm:*:flex-1">
                    {change.urls.finish && ready && (
                        <Button
                            type="button"
                            disabled={busy}
                            onClick={() => void finish()}
                            data-test="finish-change"
                        >
                            {busy && <Spinner />}
                            {t('orders.changes.finish')}
                        </Button>
                    )}
                    {change.urls.top_up && preview?.ok && !ready && (
                        <Button asChild>
                            <Link href={change.urls.top_up}>
                                {t('orders.changes.top_up')}
                            </Link>
                        </Button>
                    )}
                    {change.urls.pay && (
                        <Button
                            type="button"
                            disabled={busy}
                            onClick={() => send(change.urls.pay as string)}
                        >
                            {busy && <Spinner />}
                            {t('orders.changes.pay', {
                                amount: change.online_amount.formatted,
                            })}
                        </Button>
                    )}
                    {change.urls.cancel && (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => void cancel()}
                        >
                            {t('orders.changes.cancel')}
                        </Button>
                    )}
                </div>
            </div>
        </SectionCard>
    );
}
