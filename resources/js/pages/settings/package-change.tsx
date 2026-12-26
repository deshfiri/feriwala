import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PackageCard from '@/components/packages/package-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { edit as billingAddress } from '@/routes/subscription/billing-address';
import { store } from '@/routes/subscription/change';
import PackageChangeController from '@/actions/App/Http/Controllers/Erp/PackageChangeController';
import CheckoutCoupon, {
    type CheckoutCouponOutcome,
    type GivenCoupon,
} from '@/components/checkout-coupon';
import { isPositive, type Money } from '@/lib/money';
import type { PackageCardFace } from '@/types';
import GatewayFxNote, { type GatewayFx } from '@/components/gateway-fx-note';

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
export default function PackageChange({
    current,
    options,
    coupon_code: couponCode = null,
    given_coupons: givenCoupons = [],
    gateways,
    payer_address: payerAddress = null,
}: Props) {
    const { t, locale } = useTranslation();
    const [choosing, setChoosing] = useState<string | null>(null);
    const gateway = gateways[0]?.name ?? '';
    const upgrades = options.filter((option) => option.direction === 'upgrade');
    // The box shows the coupon as it stands across the upgrades: applied
    // where it fits one, otherwise why it fits none. The saving is per package.
    const outcomes = upgrades
        .map((option) => option.coupon)
        .filter((one): one is CheckoutCouponOutcome => one !== null);
    const pageCoupon =
        outcomes.find((one) => one.accepted) ?? outcomes[0] ?? null;

    const date = (value: string | null) =>
        value === null ? '—' : new Date(value).toLocaleDateString(locale);

    return (
        <>
            <Head title={t('package.change.title')} />

            <h1 className="sr-only">{t('package.change.title')}</h1>

            {/* Every online payment is made with a complete billing address:
                added once, under Settings, before a change is paid for. */}
            {payerAddress !== null && (
                <Notice
                    tone="warning"
                    className="mb-4"
                    role="status"
                    data-test="billing-address-needed"
                >
                    {t('package.change.billing_address_needed')}{' '}
                    <Link
                        href={billingAddress()}
                        className="font-medium underline underline-offset-4"
                    >
                        {t('common.settings.nav.billing_address')}
                    </Link>
                </Notice>
            )}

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

                {upgrades.length > 0 && (
                    <div className="bg-card rounded-xl border p-4">
                        <CheckoutCoupon
                            form={PackageChangeController.applyCoupon.form()}
                            coupon={
                                pageCoupon === null
                                    ? null
                                    : { ...pageCoupon, discount: null }
                            }
                            typed={couponCode}
                            given={givenCoupons}
                        />
                    </div>
                )}

                {options.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('package.change.none')}
                    </p>
                ) : (
                    <ul className="grid gap-4 sm:gap-5 lg:grid-cols-2">
                        {options.map((option) => (
                            <li
                                key={option.slug}
                                className="flex min-w-0 flex-col"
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
                                            <Form
                                                {...store.form()}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                                onSubmit={() =>
                                                    setChoosing(option.slug)
                                                }
                                            >
                                                {({ processing, errors }) => (
                                                    <>
                                                        <input
                                                            type="hidden"
                                                            name="package"
                                                            value={option.slug}
                                                        />
                                                        {/* One gateway is chosen for
                                                            the whole page; the server
                                                            validates it against what
                                                            is actually available. */}
                                                        <input
                                                            type="hidden"
                                                            name="gateway"
                                                            value={gateway}
                                                        />

                                                        <GatewayFxNote
                                                            fx={gateways[0]?.fx}
                                                        />

                                                        {errors.package && (
                                                            <p className="text-danger mb-2 text-sm font-medium">
                                                                {errors.package}
                                                            </p>
                                                        )}

                                                        <Button
                                                            type="submit"
                                                            className="w-full"
                                                            data-tall=""
                                                            variant={
                                                                option.card
                                                                    .badge
                                                                    ? 'default'
                                                                    : 'outline'
                                                            }
                                                            disabled={
                                                                payerAddress !==
                                                                    null ||
                                                                (processing &&
                                                                    choosing ===
                                                                        option.slug)
                                                            }
                                                        >
                                                            {t(
                                                                'package.change.choose_named',
                                                                {
                                                                    name: option.package,
                                                                },
                                                            )}
                                                        </Button>
                                                    </>
                                                )}
                                            </Form>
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
