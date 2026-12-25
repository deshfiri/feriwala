import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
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
                    <ul className="space-y-3">
                        {options.map((option) => (
                            <li
                                key={option.slug}
                                className="bg-card space-y-3 rounded-xl border p-4"
                            >
                                <header className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <h2 className="font-medium">
                                            {option.package}
                                        </h2>
                                        <p className="text-muted-foreground text-sm">
                                            {t('package.change.effective')}{' '}
                                            {date(option.effective_from)}
                                        </p>
                                    </div>

                                    <StatusPill
                                        tone={
                                            option.direction === 'upgrade'
                                                ? 'success'
                                                : 'neutral'
                                        }
                                        label={option.direction_label}
                                    />
                                </header>

                                <dl className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                                    <div>
                                        <dt className="text-muted-foreground text-xs">
                                            {t('package.change.line', {
                                                package: option.package,
                                            })}
                                        </dt>
                                        <dd>
                                            <MoneyAmount
                                                amount={option.gross_fee}
                                            />
                                        </dd>
                                    </div>

                                    {isPositive(option.credit) && (
                                        <div>
                                            <dt className="text-muted-foreground text-xs">
                                                {t('package.change.credit')}
                                            </dt>
                                            <dd>
                                                <MoneyAmount
                                                    amount={option.credit}
                                                    direction="credit"
                                                    showSign
                                                />
                                            </dd>
                                        </div>
                                    )}

                                    <div>
                                        <dt className="text-muted-foreground text-xs">
                                            {t('package.change.payable')}
                                        </dt>
                                        <dd className="font-medium">
                                            <MoneyAmount
                                                amount={option.payable}
                                            />
                                        </dd>
                                    </div>

                                    {option.coupon?.accepted === true &&
                                        option.coupon.discount !== null && (
                                            <div>
                                                <dt className="text-muted-foreground text-xs">
                                                    {t('billing.coupons.line', {
                                                        code:
                                                            option.coupon
                                                                .code ?? '',
                                                    })}
                                                </dt>
                                                <dd>
                                                    <MoneyAmount
                                                        amount={
                                                            option.coupon
                                                                .discount
                                                        }
                                                        direction="credit"
                                                        showSign
                                                    />
                                                </dd>
                                            </div>
                                        )}

                                    {isPositive(option.additional_deposit) && (
                                        <div>
                                            <dt className="text-muted-foreground text-xs">
                                                {t('package.change.deposit')}
                                            </dt>
                                            <dd>
                                                <MoneyAmount
                                                    amount={
                                                        option.additional_deposit
                                                    }
                                                />
                                            </dd>
                                        </div>
                                    )}
                                </dl>

                                {option.coupon !== null && (
                                    <p
                                        className={
                                            option.coupon.accepted
                                                ? 'text-sm font-medium'
                                                : 'text-muted-foreground text-sm'
                                        }
                                    >
                                        {option.coupon.accepted ? (
                                            <>
                                                {t('package.change.to_pay')}{' '}
                                                <MoneyAmount
                                                    amount={option.quote.total}
                                                />
                                            </>
                                        ) : (
                                            option.coupon.reason
                                        )}
                                    </p>
                                )}

                                {!option.is_allowed && (
                                    <div className="space-y-1 rounded-lg border border-dashed p-3 text-sm">
                                        <p className="font-medium">
                                            {t('package.change.blocked')}
                                        </p>
                                        <ul className="text-muted-foreground space-y-0.5">
                                            {option.downgrade.excess.map(
                                                (item) => (
                                                    <li key={item.feature}>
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
                                    </div>
                                )}

                                {option.is_allowed && (
                                    <Form
                                        {...store.form()}
                                        options={{ preserveScroll: true }}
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
                                                    validates it against what is
                                                    actually available. */}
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
                                                    size="sm"
                                                    className="w-full sm:w-auto"
                                                    disabled={
                                                        payerAddress !== null ||
                                                        (processing &&
                                                            choosing ===
                                                                option.slug)
                                                    }
                                                >
                                                    {t('package.change.choose')}
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
