import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import { Check, TriangleAlert } from '@/components/icons';
import CourierHistory from '@/components/customer-history/courier-history';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import { send } from '@/components/customer-history/customer-history-drawer';
import type { CustomerHistory } from '@/components/customer-history/types';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

/**
 * The customer's fraud check inside the order drawer (D47): the couriers'
 * success rate out of a hundred, each courier's own rating, and how risky the
 * order looks — read from the same endpoint as "Check customer history", which
 * stays one click away for blocking, trusting or holding.
 *
 * Like that panel, the couriers are asked by themselves only while the order
 * is still to be decided on and their last answer is old.
 */
export default function OrderFraudCheck({ url }: { url: string }) {
    const { t } = useTranslation();
    const [history, setHistory] = useState<CustomerHistory | null>(null);
    const [failed, setFailed] = useState(false);
    const [asking, setAsking] = useState(false);
    const [problems, setProblems] = useState<string[]>([]);
    const [attempt, setAttempt] = useState(0);

    const ask = useCallback(
        async (checkUrl: string, signal?: AbortSignal) => {
            setAsking(true);

            const answer = await send(checkUrl, {}, signal);

            if (signal?.aborted) {
                return;
            }

            setAsking(false);

            if ('history' in answer) {
                setHistory(answer.history);
                setProblems(Object.values(answer.history.problems));
                // The list's success-rate column reads what was just asked.
                router.reload({ only: ['orders'] });
            } else {
                setProblems([t('fraud.history.failed')]);
            }
        },
        [t],
    );

    useEffect(() => {
        const controller = new AbortController();

        const load = async () => {
            setHistory(null);
            setFailed(false);

            const answer = await send(url, undefined, controller.signal);

            if (controller.signal.aborted) {
                return;
            }

            if ('error' in answer) {
                setFailed(true);

                return;
            }

            setHistory(answer.history);

            if (answer.history.couriers.ask_now && answer.history.urls.check) {
                await ask(answer.history.urls.check, controller.signal);
            }
        };

        void load();

        return () => controller.abort();
    }, [url, attempt, ask]);

    if (failed) {
        return (
            <div className="space-y-2 p-4" data-test="order-fraud-check">
                <Notice tone="danger" title={t('fraud.history.failed')} />
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => setAttempt((n) => n + 1)}
                >
                    {t('orders.admin.quick_view.retry')}
                </Button>
            </div>
        );
    }

    if (!history) {
        return (
            <div className="flex justify-center p-6">
                <Spinner />
            </div>
        );
    }

    const rate = history.couriers.summary?.success_rate ?? null;

    return (
        <div data-test="order-fraud-check">
            <section className="space-y-3 p-4">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="text-sm font-semibold">
                        {t('orders.admin.fraud.title')}
                    </h3>
                    <CustomerHistoryButton url={url} shortOnPhone />
                </div>

                {/* Two to a row on a phone, the orders figure across under them. */}
                <dl className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                    <div className="rounded-md border px-2.5 py-2">
                        <dt className="text-muted-foreground truncate text-xs">
                            {t('orders.admin.fraud.success_rate')}
                        </dt>
                        <dd
                            className="text-base font-semibold tabular-nums"
                            data-test="order-fraud-rate"
                        >
                            {rate === null ? (
                                '—'
                            ) : (
                                <StatusPill
                                    tone={history.couriers.summary_tone}
                                    label={t(
                                        'orders.admin.success_rate.score',
                                        {
                                            rate: String(rate),
                                        },
                                    )}
                                />
                            )}
                        </dd>
                    </div>
                    <div className="rounded-md border px-2.5 py-2">
                        <dt className="text-muted-foreground truncate text-xs">
                            {t('orders.admin.fraud.risk')}
                        </dt>
                        <dd className="text-base font-semibold">
                            {history.risk ? (
                                <StatusPill
                                    tone={history.risk.tone}
                                    label={`${history.risk.level_label} · ${history.risk.score}`}
                                />
                            ) : (
                                '—'
                            )}
                        </dd>
                    </div>
                    <div className="rounded-md border px-2.5 py-2 max-sm:col-span-2">
                        <dt className="text-muted-foreground truncate text-xs">
                            {t('orders.admin.fraud.banij_orders')}
                        </dt>
                        <dd className="text-base font-semibold tabular-nums">
                            {t('orders.admin.fraud.delivered_of', {
                                delivered: String(history.stats.delivered),
                                total: String(history.stats.total),
                            })}
                        </dd>
                    </div>
                </dl>

                {history.list.state === 'block' && (
                    <Notice
                        tone="danger"
                        title={t('orders.admin.fraud.blocked')}
                    >
                        {history.list.reason}
                    </Notice>
                )}

                {history.risk && history.risk.signals.length > 0 && (
                    <ul className="space-y-1 text-sm">
                        {history.risk.signals.map((signal) => (
                            <li
                                key={signal.label}
                                className="flex items-start gap-2"
                            >
                                {signal.good ? (
                                    <Check
                                        aria-hidden="true"
                                        className="text-success mt-0.5 size-4 shrink-0"
                                    />
                                ) : (
                                    <TriangleAlert
                                        aria-hidden="true"
                                        className="text-warning mt-0.5 size-4 shrink-0"
                                    />
                                )}
                                <span className="min-w-0 flex-1">
                                    {signal.label}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <CourierHistory
                couriers={history.couriers}
                problems={problems}
                asking={asking}
                checkUrl={history.urls.check}
                onCheck={(checkUrl) => void ask(checkUrl)}
            />
        </div>
    );
}
