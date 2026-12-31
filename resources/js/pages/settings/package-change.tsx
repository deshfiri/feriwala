import { Head, Link } from '@inertiajs/react';
import Heading from '@/components/heading';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PackageCard, {
    PACKAGE_CARD_ROWS,
} from '@/components/packages/package-card';
import {
    OfferDiscount,
    RegularPrice,
} from '@/components/packages/package-offer';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { checkout } from '@/routes/subscription/change';
import type {
    CheckoutCouponOutcome,
    GivenCoupon,
} from '@/components/checkout-coupon';
import { isPositive, type Money } from '@/lib/money';
import type { PackageCardFace, PackageOffer } from '@/types';
import type { GatewayFx } from '@/components/gateway-fx-note';

type Excess = {
    feature: string;
    label: string;
    current: number;
    new_limit: number;
    must_remove: number;
};

type Option = {
    slug: string;
    package: string;
    direction: string;
    direction_label: string;
    effective_from: string;
    expires_at: string | null;
    validity_days: number | null;
    credit: Money;
    gross_fee: Money;
    /** The offer, and what would be payable without it; both null when none applies (D156). */
    offer: PackageOffer | null;
    regular_payable: Money | null;
    additional_deposit: Money;
    payable: Money;
    is_allowed: boolean;
    downgrade: {
        is_allowed: boolean;
        total_to_remove: number;
        excess: Excess[];
    };
    quote: { is_payable: boolean; total: Money };
    /** This package's own coupon outcome: a code can fit one and not another (D124). */
    coupon: CheckoutCouponOutcome | null;
    /** What the package's card says (D136). */
    card: PackageCardFace;
};

type Props = {
    current: { package: string | null; expires_at: string | null };
    options: Option[];
    /** The code typed for this change, if any. */
    coupon_code?: string | null;
    given_coupons?: GivenCoupon[];
    gateways: { name: string; label: string; fx?: GatewayFx | null }[];
    /** Null unless the account has no complete billing address yet. */
    payer_address?: { gateways: string[] } | null;
};

/**
 * Moving to another package (§8.3).
 *
 * Each option states what it would actually do — up or down, what it costs
 * after the credit for the term already paid for, and when it applies. §8.3
 * makes those the terms of the change, so showing a price without an effective
 * date would be quoting half of it.
 *
 * A plan the account is over is shown, not hidden, with the three figures D16
 * requires: what they have, what the plan allows, and how many must go. "You
 * cannot downgrade" gives somebody no way to act.
 *
 * No figure is computed here. They arrive calculated and this renders them
 * (§36.1).
 */
export default function PackageChange({ current, options }: Props) {
    const { t, locale } = useTranslation();

    const date = (value: string | null) =>
        value === null ? '—' : new Date(value).toLocaleDateString(locale);

    return (
        <>
            <Head title={t('package.change.title')} />

            <h1 className="sr-only">{t('package.change.title')}</h1>

            <div className="space-y-4 sm:space-y-6">
                <Heading
                    variant="small"
                    title={t('package.change.title')}
                    description={t('package.change.description')}
                />

                <p className="text-muted-foreground text-sm">
                    {t('package.change.current')}: {current.package}
                    {current.expires_at !== null &&
                        ` · ${t('package.subscription.expires')} ${date(current.expires_at)}`}
                </p>

                {options.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('package.change.none')}
                    </p>
                ) : (
                    <ul className="grid gap-4 sm:gap-5 lg:grid-cols-2">
                        {options.map((option) => (
                            <li
                                key={option.slug}
                                className={cn(
                                    'flex min-w-0 flex-col',
                                    PACKAGE_CARD_ROWS,
                                )}
                            >
                                <PackageCard
                                    className="flex-1"
                                    name={option.package}
                                    face={option.card}
                                    data-test={`change-${option.slug}`}
                                    price={
                                        <MoneyAmount
                                            amount={
                                                option.coupon?.accepted === true
                                                    ? option.quote.total
                                                    : option.payable
                                            }
                                            size="inherit"
                                        />
                                    }
                                    priceNote={
                                        <>
                                            <p className="text-foreground flex flex-wrap items-center gap-2">
                                                <StatusPill
                                                    tone={
                                                        option.direction ===
                                                        'upgrade'
                                                            ? 'success'
                                                            : 'neutral'
                                                    }
                                                    label={
                                                        option.direction_label
                                                    }
                                                />
                                                <span>
                                                    {t(
                                                        'package.change.effective',
                                                    )}{' '}
                                                    {date(
                                                        option.effective_from,
                                                    )}
                                                </span>
                                            </p>
                                            {option.offer &&
                                                option.regular_payable && (
                                                    <p
                                                        className="flex flex-wrap items-center gap-2"
                                                        data-test="change-offer"
                                                    >
                                                        <RegularPrice
                                                            amount={
                                                                option.regular_payable
                                                            }
                                                        />
                                                        <OfferDiscount
                                                            percent={
                                                                option.offer
                                                                    .percent_off
                                                            }
                                                            ends={
                                                                option.offer
                                                                    .ends_label
                                                            }
                                                        />
                                                    </p>
                                                )}
                                            {isPositive(option.credit) && (
                                                <p>
                                                    {t(
                                                        'package.change.price_less_credit',
                                                        {
                                                            price: option
                                                                .gross_fee
                                                                .formatted,
                                                            credit: option
                                                                .credit
                                                                .formatted,
                                                        },
                                                    )}
                                                </p>
                                            )}
                                            {option.coupon?.accepted === true &&
                                                option.coupon.discount !==
                                                    null && (
                                                    <p>
                                                        {t(
                                                            'package.change.coupon_saves',
                                                            {
                                                                code:
                                                                    option
                                                                        .coupon
                                                                        .code ??
                                                                    '',
                                                                amount: option
                                                                    .coupon
                                                                    .discount
                                                                    .formatted,
                                                            },
                                                        )}
                                                    </p>
                                                )}
                                            {option.coupon !== null &&
                                                !option.coupon.accepted && (
                                                    <p>
                                                        {option.coupon.reason}
                                                    </p>
                                                )}
                                            {isPositive(
                                                option.additional_deposit,
                                            ) && (
                                                <p>
                                                    {t(
                                                        'package.card.includes_deposit',
                                                        {
                                                            fee: option
                                                                .additional_deposit
                                                                .formatted,
                                                        },
                                                    )}
                                                </p>
                                            )}
                                        </>
                                    }
                                    action={
                                        option.is_allowed ? (
                                            <Button
                                                asChild
                                                className="w-full"
                                                data-tall=""
                                                variant={
                                                    option.card.badge
                                                        ? 'default'
                                                        : 'outline'
                                                }
                                            >
                                                <Link
                                                    href={checkout(option.slug)}
                                                    data-test={`checkout-${option.slug}`}
                                                >
                                                    {t(
                                                        'package.change.continue',
                                                        {
                                                            package:
                                                                option.package,
                                                        },
                                                    )}
                                                </Link>
                                            </Button>
                                        ) : (
                                            <Notice
                                                tone="warning"
                                                inset
                                                data-test="change-blocked"
                                            >
                                                <p className="font-medium">
                                                    {t(
                                                        'package.change.blocked',
                                                    )}
                                                </p>
                                                <ul className="mt-1 space-y-0.5">
                                                    {option.downgrade.excess.map(
                                                        (item) => (
                                                            <li
                                                                key={
                                                                    item.feature
                                                                }
                                                            >
                                                                {t(
                                                                    'package.change.must_remove',
                                                                    {
                                                                        label: item.label,
                                                                        current:
                                                                            item.current,
                                                                        limit: item.new_limit,
                                                                        count: item.must_remove,
                                                                    },
                                                                )}
                                                            </li>
                                                        ),
                                                    )}
                                                </ul>
                                            </Notice>
                                        )
                                    }
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
