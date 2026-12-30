import { Link } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Ban, Check, ShieldCheck, TriangleAlert } from '@/components/icons';
import Bar from '@/components/skeleton/bar';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTranslation } from '@/hooks/use-translation';
import { xsrfToken } from '@/lib/xsrf';
import CourierHistory from './courier-history';
import CustomerHistoryActions from './customer-history-actions';
import {
    CustomerRestrictionsButton,
    CustomerRestrictionsNotice,
} from './customer-restrictions';
import { Figures, Section } from './parts';
import type { CustomerHistory } from './types';
import customerHistoryShape from '@/skeletons/customer-history.json';

type Props = {
    url: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** The order or a list was changed here. Called when the drawer closes. */
    onChanged?: () => void;
};

/** One answer from the server, or what it refused and why. */
export type Answer = { history: CustomerHistory } | { error: string | null };

export async function send(
    url: string,
    body?: Record<string, string>,
    signal?: AbortSignal,
): Promise<Answer> {
    try {
        const response = await fetch(url, {
            method: body ? 'POST' : 'GET',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(body
                    ? {
                          'Content-Type': 'application/json',
                          'X-XSRF-TOKEN': xsrfToken(),
                      }
                    : {}),
            },
            body: body ? JSON.stringify(body) : undefined,
            credentials: 'same-origin',
            signal,
        });
        const answer = await response.json();

        return response.ok
            ? { history: answer as CustomerHistory }
            : // Only a refusal made for the reader is worth showing.
              { error: response.status === 422 ? answer.message : null };
    } catch {
        return { error: null };
    }
}

/**
 * An order's customer: what they ordered before, how their parcels went, how
 * risky this order looks and why, and what can be done about it.
 *
 * The couriers are asked by themselves only while the order still has to be
 * decided on and their last answer is old; otherwise on "Check now".
 */
export default function CustomerHistoryDrawer({
    url,
    open,
    onOpenChange,
    onChanged,
}: Props) {
    const { t } = useTranslation();
    const [history, setHistory] = useState<CustomerHistory | null>(null);
    const [failed, setFailed] = useState(false);
    const [asking, setAsking] = useState(false);
    const [checkFailed, setCheckFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const changed = useRef(false);

    const askCouriers = useCallback(
        async (checkUrl: string, signal?: AbortSignal) => {
            setAsking(true);
            setCheckFailed(false);

            const answer = await send(checkUrl, {}, signal);

            if (signal?.aborted) {
                return;
            }

            setAsking(false);

            if ('history' in answer) {
                setHistory(answer.history);
            } else {
                setCheckFailed(true);
            }
        },
        [],
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        const controller = new AbortController();

        const load = async () => {
            setHistory(null);
            setFailed(false);
            setAsking(false);
            setCheckFailed(false);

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
                await askCouriers(answer.history.urls.check, controller.signal);
            }
        };

        void load();

        return () => controller.abort();
    }, [open, url, attempt, askCouriers]);

    const close = (next: boolean) => {
        onOpenChange(next);

        if (!next && changed.current) {
            changed.current = false;
            onChanged?.();
        }
    };

    /** The same answer again, quietly, after a change made elsewhere. */
    const refresh = async () => {
        const answer = await send(url);

        if ('history' in answer) {
            changed.current = true;
            setHistory(answer.history);
        }
    };

    /** Returns what to show when it was refused. */
    const act = async (
        actionUrl: string,
        body: Record<string, string>,
    ): Promise<string | null> => {
        const answer = await send(actionUrl, body);

        if ('error' in answer) {
            return answer.error ?? t('fraud.history.failed');
        }

        changed.current = true;
        setHistory(answer.history);

        return null;
    };

    return (
        <Sheet open={open} onOpenChange={close}>
            <SheetContent
                side="right"
                className="w-full gap-0 sm:max-w-lg"
                data-test="customer-history-drawer"
            >
                <SheetHeader className="border-b">
                    <SheetTitle>{t('fraud.history.title')}</SheetTitle>
                    <SheetDescription>
                        {history ? (
                            [history.customer.name, history.customer.phone]
                                .filter(Boolean)
                                .join(' · ') || '—'
                        ) : failed ? (
                            '—'
                        ) : (
                            <Bar
                                words={[5, 8]}
                                label={t('fraud.history.loading')}
                            />
                        )}
                    </SheetDescription>
                </SheetHeader>

                <div
                    className="min-h-0 flex-1 overflow-y-auto"
                    aria-live="polite"
                >
                    {failed && (
                        <div className="space-y-3 p-4">
                            <Notice
                                tone="danger"
                                title={t('fraud.history.failed')}
                            />
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setAttempt((n) => n + 1)}
                            >
                                {t('fraud.history.retry')}
                            </Button>
                        </div>
                    )}
                    {!failed && (
                        <FetchedSection
                            name="customer-history"
                            shape={customerHistoryShape as Shape}
                            content={history}
                        >
                            {history && (
                                <Body
                                    history={history}
                                    asking={asking}
                                    problems={
                                        checkFailed
                                            ? [t('fraud.history.failed')]
                                            : Object.values(history.problems)
                                    }
                                    onCheck={(checkUrl) =>
                                        void askCouriers(checkUrl)
                                    }
                                />
                            )}
                        </FetchedSection>
                    )}
                </div>

                {history && (
                    <SheetFooter className="border-t empty:hidden">
                        <CustomerHistoryActions
                            history={history}
                            act={act}
                            extra={
                                history.restriction_panel ? (
                                    <CustomerRestrictionsButton
                                        history={history}
                                        onSaved={() => void refresh()}
                                    />
                                ) : undefined
                            }
                        />
                    </SheetFooter>
                )}
            </SheetContent>
        </Sheet>
    );
}

function Body({
    history,
    asking,
    problems,
    onCheck,
}: {
    history: CustomerHistory;
    asking: boolean;
    problems: string[];
    onCheck: (url: string) => void;
}) {
    const { t, locale } = useTranslation();
    const { risk, verification, stats, hold } = history;
    const day = (value: string) => new Date(value).toLocaleDateString(locale);

    return (
        <div className="divide-y">
            {history.restrictions.length > 0 && (
                <div className="p-4">
                    <CustomerRestrictionsNotice
                        restrictions={history.restrictions}
                    />
                </div>
            )}
            {hold && (
                <div className="p-4">
                    {hold.state === 'held' ? (
                        <Notice
                            tone="warning"
                            title={t(
                                history.urls.release
                                    ? 'fraud.history.held'
                                    : 'fraud.history.held_partner',
                            )}
                        >
                            {hold.note}
                        </Notice>
                    ) : (
                        <Notice
                            tone={
                                hold.state === 'released'
                                    ? 'success'
                                    : 'neutral'
                            }
                            title={
                                hold.reviewed_by
                                    ? t(`fraud.history.${hold.state}`, {
                                          name: hold.reviewed_by,
                                      })
                                    : t(`fraud.hold.${hold.state}`)
                            }
                        >
                            {hold.note}
                        </Notice>
                    )}
                </div>
            )}

            <div className="grid grid-cols-2 divide-x">
                <div className="space-y-1.5 p-4">
                    <h3 className="text-muted-foreground text-xs">
                        {t('fraud.history.score')}
                    </h3>
                    {risk ? (
                        <>
                            <p className="text-2xl font-semibold tabular-nums">
                                {risk.score}
                                <span className="text-muted-foreground text-sm font-normal">
                                    {' / 100'}
                                </span>
                            </p>
                            <StatusPill
                                tone={risk.tone}
                                label={risk.level_label}
                            />
                        </>
                    ) : (
                        <>
                            <p className="font-medium">
                                {t('fraud.history.not_scored')}
                            </p>
                            <p className="text-muted-foreground text-xs">
                                {t('fraud.history.not_scored_hint')}
                            </p>
                        </>
                    )}
                </div>
                <div className="space-y-1.5 p-4">
                    <h3 className="text-muted-foreground text-xs">
                        {t('fraud.history.verification')}
                    </h3>
                    <StatusPill
                        tone={verification.tone}
                        label={verification.label}
                    />
                    {verification.times > 0 && (
                        <p className="text-muted-foreground text-xs">
                            {t('fraud.verification.times', {
                                count: String(verification.times),
                            })}
                        </p>
                    )}
                    {history.list.state && (
                        <StatusPill
                            tone={
                                history.list.state === 'block'
                                    ? 'danger'
                                    : 'success'
                            }
                            icon={
                                history.list.state === 'block'
                                    ? Ban
                                    : ShieldCheck
                            }
                            label={t(
                                history.list.state === 'block'
                                    ? 'fraud.history.blocked'
                                    : 'fraud.history.trusted',
                            )}
                        />
                    )}
                </div>
            </div>

            {risk && (
                <Section title={t('fraud.history.signals')}>
                    {risk.signals.length === 0 ? (
                        <Quiet>{t('fraud.history.no_signals')}</Quiet>
                    ) : (
                        <ul className="space-y-1 text-sm">
                            {risk.signals.map((signal) => (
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
                                    {signal.points !== null &&
                                        signal.points !== 0 && (
                                            <span className="text-muted-foreground tabular-nums">
                                                {signal.points > 0
                                                    ? `+${signal.points}`
                                                    : `−${-signal.points}`}
                                            </span>
                                        )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            )}

            {!history.customer.has_number ? (
                <div className="p-4">
                    <Notice tone="info" title={t('fraud.history.no_number')} />
                </div>
            ) : (
                <>
                    <Section title={t(`fraud.history.${history.scope}`)}>
                        <Figures
                            items={[
                                [t('fraud.history.total'), stats.total],
                                [t('fraud.history.delivered'), stats.delivered],
                                [t('fraud.history.returned'), stats.returned],
                                [t('fraud.history.cancelled'), stats.cancelled],
                                [
                                    t('fraud.history.incomplete'),
                                    stats.incomplete,
                                ],
                                [
                                    t('fraud.history.success'),
                                    stats.success_rate === null
                                        ? null
                                        : `${stats.success_rate}%`,
                                ],
                            ]}
                        />
                    </Section>

                    {(history.couriers.available ||
                        history.couriers.records.length > 0 ||
                        history.scope === 'banij') && (
                        <CourierHistory
                            couriers={history.couriers}
                            problems={problems}
                            asking={asking}
                            checkUrl={history.urls.check}
                            onCheck={onCheck}
                        />
                    )}

                    <Section title={t('fraud.history.orders')}>
                        {history.orders.length === 0 ? (
                            <Quiet>{t('fraud.history.no_orders')}</Quiet>
                        ) : (
                            <ul className="divide-y text-sm">
                                {history.orders.map((row) => (
                                    <li
                                        key={row.number}
                                        className="flex items-start justify-between gap-3 py-2 first:pt-0 last:pb-0"
                                    >
                                        <div className="min-w-0">
                                            {row.href && !row.current ? (
                                                <Link
                                                    href={row.href}
                                                    className="font-mono text-xs font-medium underline-offset-4 hover:underline"
                                                >
                                                    {row.number}
                                                </Link>
                                            ) : (
                                                <span className="font-mono text-xs font-medium">
                                                    {row.number}
                                                </span>
                                            )}
                                            <div className="text-muted-foreground truncate text-xs">
                                                {[
                                                    row.current
                                                        ? t(
                                                              'fraud.history.this_order',
                                                          )
                                                        : null,
                                                    day(row.placed_at),
                                                    row.shop,
                                                    row.partner,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </div>
                                        </div>
                                        <div className="flex shrink-0 flex-col items-end gap-1">
                                            <MoneyAmount
                                                amount={row.total}
                                                size="small"
                                            />
                                            <StatusPill
                                                tone={row.status_tone}
                                                label={row.status_label}
                                            />
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>
                </>
            )}

            {history.origin &&
                (history.origin.ip ||
                    history.origin.browser ||
                    history.origin.device) && (
                    <Section title={t('fraud.history.origin')}>
                        <p className="text-sm">
                            {[
                                history.origin.ip,
                                history.origin.browser,
                                history.origin.device,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </Section>
                )}
        </div>
    );
}

function Quiet({ children }: { children: ReactNode }) {
    return <p className="text-muted-foreground text-sm">{children}</p>;
}
