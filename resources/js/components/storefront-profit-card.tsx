import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';

export type StorefrontProfitBreakdown = {
    selling: Money | null;
    delivery: Money | null;
    customer_collection: Money | null;
    cost: Money | null;
    cod_charge: Money | null;
    cod_charge_percent: string;
    /** On an order paid online: the payment gateway fee the Partner covered (D54). */
    gateway_fee?: Money | null;
    gateway_fee_percent?: string | null;
    /** `partner` or `customer`; null on cash on delivery and before D54. */
    gateway_fee_payer?: 'partner' | 'customer' | null;
    formula_version: number;
};

export type StorefrontProfitSummary = {
    id?: string;
    order?: { id: string; reference: string };
    status: string;
    status_label: string;
    status_tone: string;
    /** `awaiting_payment` (the 24-hour hold) or `paid`; null in any other state. */
    settlement?: 'awaiting_payment' | 'paid' | null;
    description?: string | null;
    reason: string | null;
    profit: Money | null;
    credited: Money;
    reversed: Money;
    delivered_at?: string | null;
    release_at: string | null;
    released_at: string | null;
    reported_only: boolean;
    payment_method?: 'cod' | 'online';
    /** What the sale left owing, below its wholesale price (D72). */
    payable?: {
        id: string;
        reference: string;
        status_label: string;
        status_tone: string;
        remaining: Money;
        /** Null for staff who may not open it. */
        url: string | null;
    } | null;
    /** Null while what the customer kept is not recorded (D74). */
    breakdown?: StorefrontProfitBreakdown | null;
};

/**
 * The calculation, line by line, as the server froze it: selling price,
 * delivery charge, total customer payment, then what comes off it — product
 * cost, delivery charge and, on a cash-on-delivery order, the COD charge.
 */
export function StorefrontProfitBreakdownList({
    profit,
}: {
    profit: StorefrontProfitSummary;
}) {
    const { t } = useTranslation();
    const b = profit.breakdown;

    if (!b) {
        return null;
    }

    const cod = profit.payment_method === 'cod';
    const row = (
        label: string,
        amount: Money | null,
        direction: 'neutral' | 'debit' = 'neutral',
        strong = false,
    ) =>
        amount && (
            <div
                className={`flex justify-between gap-4 ${strong ? 'border-t pt-2 font-semibold' : ''}`}
            >
                <dt className={strong ? '' : 'text-muted-foreground'}>
                    {label}
                </dt>
                <dd>
                    {direction === 'debit' ? '−' : ''}
                    <MoneyAmount amount={amount} />
                </dd>
            </div>
        );

    return (
        <dl className="space-y-1.5" data-test="profit-breakdown">
            {row(t('storefront_profit.partner.fields.selling'), b.selling)}
            {row(t('storefront_profit.partner.fields.delivery'), b.delivery)}
            {row(
                t('storefront_profit.partner.fields.customer_collection'),
                b.customer_collection,
            )}
            {row(t('storefront_profit.partner.fields.cost'), b.cost, 'debit')}
            {row(
                t('storefront_profit.partner.fields.delivery'),
                b.delivery,
                'debit',
            )}
            {/* Cash on delivery carries the COD charge; an order paid online the
                payment gateway fee instead (D54), and never a COD line. */}
            {cod &&
                (b.cod_charge ? (
                    row(
                        b.customer_collection
                            ? t(
                                  'storefront_profit.partner.fields.cod_charge_of',
                                  {
                                      percent: b.cod_charge_percent,
                                      amount: b.customer_collection.formatted,
                                  },
                              )
                            : t('storefront_profit.partner.fields.cod_charge'),
                        b.cod_charge,
                        'debit',
                    )
                ) : (
                    <div className="flex justify-between gap-4">
                        <dt className="text-muted-foreground">
                            {t('storefront_profit.partner.fields.cod_charge')}
                        </dt>
                        <dd className="text-muted-foreground">
                            {t('storefront_profit.partner.not_applicable')}
                        </dd>
                    </div>
                ))}
            {!cod && b.gateway_fee_payer === 'partner' && b.gateway_fee
                ? row(
                      b.gateway_fee_percent
                          ? t(
                                'storefront_profit.partner.fields.gateway_fee_of',
                                {
                                    percent: b.gateway_fee_percent,
                                },
                            )
                          : t('storefront_profit.partner.fields.gateway_fee'),
                      b.gateway_fee,
                      'debit',
                  )
                : null}
            {!cod && b.gateway_fee_payer === 'customer' && (
                <div className="flex justify-between gap-4">
                    <dt className="text-muted-foreground">
                        {t('storefront_profit.partner.fields.gateway_fee')}
                    </dt>
                    <dd className="text-muted-foreground">
                        {t('storefront_profit.partner.gateway_fee_customer')}
                    </dd>
                </div>
            )}
            {row(
                t('storefront_profit.partner.fields.profit'),
                profit.profit,
                'neutral',
                true,
            )}
        </dl>
    );
}

export type PendingStorefrontProfit = {
    amount: Money;
    count: number;
    next_release_at: string | null;
};

/**
 * A Partner's profit on one Storefront order, as the server worked it out:
 * where it stands, how much, and when it reaches the withdrawable balance.
 * Nothing here adds anything up.
 */
export function StorefrontProfitCard({
    profit,
    actions,
}: {
    profit: StorefrontProfitSummary | null | undefined;
    /** Shown in the card's header, such as staff's link to the profit's own page. */
    actions?: ReactNode;
}) {
    const { t, locale } = useTranslation();

    if (!profit) {
        return null;
    }

    const when = (value: string) => new Date(value).toLocaleString(locale);

    return (
        <SectionCard title={t('storefront_profit.title')} actions={actions}>
            <div className="space-y-3 text-sm">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <StatusPill
                        tone={profit.status_tone as StatusTone}
                        label={profit.status_label}
                    />
                    {profit.profit && (
                        <MoneyAmount
                            amount={profit.profit}
                            className="text-base font-semibold"
                        />
                    )}
                </div>

                {profit.description && (
                    <p className="text-muted-foreground">
                        {profit.description}
                    </p>
                )}

                {profit.reason && (
                    <p className="text-muted-foreground">{profit.reason}</p>
                )}

                {profit.payment_method && (
                    <p>
                        {t('storefront_profit.partner.fields.payment_method')}:{' '}
                        {t(
                            `storefront_profit.partner.payment_methods.${profit.payment_method}`,
                        )}
                        {profit.delivered_at && (
                            <>
                                {' · '}
                                {t(
                                    'storefront_profit.partner.fields.delivered_at',
                                )}
                                : {when(profit.delivered_at)}
                            </>
                        )}
                    </p>
                )}

                <StorefrontProfitBreakdownList profit={profit} />

                {profit.payable && (
                    <div className="border-border flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3">
                        <div className="min-w-0">
                            {profit.payable.url ? (
                                <Link
                                    href={profit.payable.url}
                                    className="font-medium underline-offset-4 hover:underline"
                                >
                                    {profit.payable.reference}
                                </Link>
                            ) : (
                                <span className="font-medium">
                                    {profit.payable.reference}
                                </span>
                            )}
                            <div className="text-muted-foreground text-xs">
                                {t('payables.fields.remaining')}:{' '}
                                <MoneyAmount
                                    amount={profit.payable.remaining}
                                    size="small"
                                />
                            </div>
                        </div>
                        <StatusPill
                            tone={profit.payable.status_tone as StatusTone}
                            label={profit.payable.status_label}
                        />
                    </div>
                )}

                {profit.reported_only && (
                    <p className="text-muted-foreground">
                        {t('storefront_profit.partner.reported_only')}
                    </p>
                )}

                {profit.settlement === 'awaiting_payment' &&
                    profit.release_at && (
                        <p>
                            {t('storefront_profit.partner.releases_at', {
                                time: when(profit.release_at),
                            })}
                        </p>
                    )}

                {/* A loss waiting out the same hold: charged at its end. */}
                {profit.status === 'holding' &&
                    profit.settlement === null &&
                    profit.release_at && (
                        <p>
                            {t('storefront_profit.partner.charged_at', {
                                time: when(profit.release_at),
                            })}
                        </p>
                    )}

                {profit.released_at && (
                    <p className="text-muted-foreground">
                        {t('storefront_profit.partner.credited', {
                            time: when(profit.released_at),
                        })}
                    </p>
                )}
            </div>
        </SectionCard>
    );
}

/**
 * Storefront profit on its way to the withdrawable balance: shown beside the
 * wallet, never added into it.
 */
export function PendingStorefrontProfitCard({
    pending,
}: {
    pending: PendingStorefrontProfit | null | undefined;
}) {
    const { t, locale } = useTranslation();

    if (!pending) {
        return null;
    }

    return (
        <SectionCard title={t('storefront_profit.partner.pending')}>
            <div className="space-y-2 text-sm">
                {pending.count === 0 ? (
                    <p className="text-muted-foreground">
                        {t('storefront_profit.partner.none')}
                    </p>
                ) : (
                    <>
                        <MoneyAmount
                            amount={pending.amount}
                            direction="credit"
                            className="text-lg font-semibold"
                        />
                        {pending.next_release_at && (
                            <p>
                                {t('storefront_profit.partner.releases_at', {
                                    time: new Date(
                                        pending.next_release_at,
                                    ).toLocaleString(locale),
                                })}
                            </p>
                        )}
                    </>
                )}
                <p className="text-muted-foreground text-xs">
                    {t('storefront_profit.partner.pending_help')}
                </p>
            </div>
        </SectionCard>
    );
}
