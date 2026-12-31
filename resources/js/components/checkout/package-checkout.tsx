import { Link } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import type { ComponentProps, ReactNode } from 'react';
import { Package as PackageIcon } from '@/components/icons';
import CheckoutCoupon, {
    type CheckoutCouponOutcome,
    type GivenCoupon,
} from '@/components/checkout-coupon';
import SubmitButton from '@/components/forms/submit-button';
import GatewayFxNote, { type GatewayFx } from '@/components/gateway-fx-note';
import GatewayName from '@/components/gateway-name';
import { ChoiceList, ChoiceRow } from '@/components/kyc/choice-list';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PayerAddressFields, {
    type PayerAddress,
} from '@/components/payer-address-fields';
import { OfferBadge, RegularPrice } from '@/components/packages/package-offer';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

/*
 * The package checkout's parts (§9), one look for buying a package and for
 * moving up to a bigger one (D136): what is being paid for, line by line,
 * with the coupon and the total; then how to pay; then the button that says
 * the amount. Nothing is worked out here: the figures arrive calculated and
 * are only shown (§36.1).
 */

export type CheckoutQuoteLine = {
    type: string;
    label: string;
    amount: Money;
    is_deduction: boolean;
    /** The price without its offer, and the discount, on a line sold on offer (D156). */
    regular?: Money | null;
    percent_off?: number | null;
};

/** One rate's share of the tax, behind the single Tax line (D19). */
export type CheckoutTaxCharge = {
    code: string;
    label: string;
    rate_basis_points: number;
    mode: string;
    net: Money;
    tax: Money;
    gross: Money;
};

export type CheckoutQuote = {
    lines: CheckoutQuoteLine[];
    subtotal: Money;
    total: Money;
    currency: string;
    is_payable: boolean;
    tax: CheckoutTaxCharge[];
    tax_included: Money;
};

export type CheckoutGateway = {
    name: string;
    label: string;
    fx?: GatewayFx | null;
};

/** The wallet as a way to pay (D139), as the server worked it out. */
export type CheckoutWallet = {
    name: string;
    label: string;
    balance: Money | null;
    /** Whether it can pay the whole price. */
    sufficient: boolean;
};

/** A short wallet: what it pays, and what is left to pay online. */
export type CheckoutWalletPart = {
    balance: Money | null;
    wallet: Money;
    online: Money;
};

/** What is being paid for, each part on its own line, the coupon and the total. */
export function PackageOrderCard({
    name,
    subtitle,
    quote,
    couponForm,
    coupon,
    couponTyped,
    given,
    changeHref,
    changeLabel,
}: {
    name: string;
    subtitle?: string | null;
    quote: CheckoutQuote;
    couponForm: ComponentProps<typeof CheckoutCoupon>['form'];
    coupon: CheckoutCouponOutcome | null;
    /** The code typed, when the outcome itself has none to show. */
    couponTyped?: string | null;
    given: GivenCoupon[];
    /** The way back to choosing, at the top. */
    changeHref: InertiaLinkProps['href'];
    changeLabel: string;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard
            title={t('onboarding.checkout.order')}
            actions={
                <Button asChild variant="outline" size="sm">
                    <Link href={changeHref}>{changeLabel}</Link>
                </Button>
            }
            contentClassName="p-0 sm:p-0"
        >
            <div className="flex items-center gap-3 px-4 py-4 sm:px-5">
                <span
                    aria-hidden="true"
                    className="bg-brand-subtle text-brand flex size-10 shrink-0 items-center justify-center rounded-lg"
                >
                    <PackageIcon className="size-5" />
                </span>
                <div className="min-w-0 flex-1">
                    <p className="text-base font-semibold">{name}</p>
                    {subtitle && (
                        <p className="text-muted-foreground text-sm">
                            {subtitle}
                        </p>
                    )}
                </div>
            </div>

            <dl className="divide-border divide-y border-t">
                {quote.lines.map((line, index) => (
                    <div
                        key={`${line.type}-${index}`}
                        className="flex items-center justify-between gap-4 px-4 py-3 sm:px-5"
                    >
                        <dt className="flex min-w-0 flex-wrap items-center gap-2 text-sm">
                            {line.label}
                            {line.regular && (
                                <OfferBadge percent={line.percent_off ?? 0} />
                            )}
                        </dt>
                        <dd className="flex flex-wrap justify-end gap-x-2">
                            {line.regular && (
                                <RegularPrice
                                    amount={line.regular}
                                    className="text-sm"
                                />
                            )}
                            {/* A discount comes off: "−৳1,000.00",
                                never "+", in the colour of a saving. */}
                            {line.is_deduction ? (
                                <span className="text-success tabular-nums">
                                    −
                                    <MoneyAmount
                                        amount={line.amount}
                                        direction="credit"
                                    />
                                </span>
                            ) : (
                                <MoneyAmount amount={line.amount} />
                            )}
                        </dd>
                    </div>
                ))}

                {/*
                    The tax behind the single Tax line, per rate (D19). Inclusive
                    tax is shown here and nowhere else: it is already inside the
                    fees above, and a second line would read as a second charge.
                */}
                {quote.tax.map((charge) => (
                    <div
                        key={`${charge.code}-${charge.rate_basis_points}-${charge.mode}`}
                        className="text-muted-foreground flex items-center justify-between gap-4 px-4 py-2.5 text-sm sm:px-5"
                    >
                        <dt>
                            {t('billing.tax.checkout_line', {
                                label: charge.label,
                                net: charge.net.formatted,
                            })}
                            {charge.mode === 'inclusive' &&
                                ` · ${t('billing.tax.checkout_included', { amount: charge.tax.formatted })}`}
                        </dt>
                        <dd className="tabular-nums">{charge.tax.formatted}</dd>
                    </div>
                ))}

                {/* A coupon code, just above what it changes (D118). */}
                <div className="px-4 py-3 sm:px-5">
                    <dt className="sr-only">{t('billing.coupons.title')}</dt>
                    <dd>
                        <CheckoutCoupon
                            form={couponForm}
                            coupon={coupon}
                            typed={couponTyped}
                            given={given}
                        />
                    </dd>
                </div>

                <div className="bg-muted/60 flex items-center justify-between gap-4 px-4 py-4 sm:px-5">
                    <dt className="text-sm font-semibold">
                        {t('onboarding.checkout.total_payable')}
                    </dt>
                    <dd>
                        <MoneyAmount amount={quote.total} size="large" />
                    </dd>
                </div>
            </dl>
        </SectionCard>
    );
}

/** How to pay: the gateways, and the postal address when one is needed (D39). */
export function PackagePaymentCard({
    gateways,
    gateway,
    onGateway,
    payerAddress,
    errors,
    wallet = null,
    walletPart = null,
    usePart = false,
    onUsePart,
}: {
    gateways: CheckoutGateway[];
    gateway: string;
    onGateway: (name: string) => void;
    payerAddress: PayerAddress | null;
    errors: Record<string, string | undefined>;
    /** The wallet, where this checkout offers it (D139). */
    wallet?: CheckoutWallet | null;
    /** A short wallet's part, with the rest online. */
    walletPart?: CheckoutWalletPart | null;
    usePart?: boolean;
    onUsePart?: (on: boolean) => void;
}) {
    const { t } = useTranslation();
    const byWallet = wallet !== null && gateway === wallet.name;
    const splitting = walletPart !== null && usePart && !byWallet;

    return (
        <SectionCard
            title={t('onboarding.checkout.pay_title')}
            description={t('onboarding.checkout.redirect_notice')}
        >
            <div className="space-y-4">
                {gateways.length > 0 || wallet !== null ? (
                    <ChoiceList
                        kind="radio"
                        label={t('onboarding.checkout.pay_with')}
                        stacked
                        data-test="checkout-gateways"
                    >
                        {wallet !== null && (
                            <ChoiceRow
                                kind="radio"
                                name="gateway"
                                value={wallet.name}
                                checked={byWallet}
                                disabled={!wallet.sufficient}
                                onPick={() => onGateway(wallet.name)}
                                title={t('package.change.wallet_title')}
                                description={
                                    wallet.sufficient
                                        ? wallet.balance &&
                                          t('package.change.wallet_available', {
                                              amount: wallet.balance.formatted,
                                          })
                                        : t('package.change.wallet_short')
                                }
                                data-test="pay-by-wallet"
                            />
                        )}
                        {walletPart !== null && (
                            <ChoiceRow
                                kind="checkbox"
                                value="1"
                                checked={usePart && !byWallet}
                                disabled={byWallet}
                                onPick={(on) => onUsePart?.(on)}
                                title={t('package.change.wallet_part', {
                                    amount: walletPart.wallet.formatted,
                                })}
                                description={t(
                                    'package.change.wallet_part_help',
                                )}
                                data-test="pay-part-from-wallet"
                            />
                        )}
                        {gateways.map((option) => (
                            <ChoiceRow
                                key={option.name}
                                kind="radio"
                                name="gateway"
                                value={option.name}
                                checked={gateway === option.name}
                                onPick={() => onGateway(option.name)}
                                title={
                                    <GatewayName
                                        name={option.name}
                                        label={option.label}
                                    />
                                }
                                description={
                                    option.fx ? (
                                        <GatewayFxNote fx={option.fx} />
                                    ) : undefined
                                }
                            />
                        ))}
                    </ChoiceList>
                ) : (
                    <Notice
                        tone="warning"
                        role="alert"
                        title={t('onboarding.checkout.no_gateway')}
                        action={
                            <Link
                                href="/support"
                                className="text-foreground text-sm font-medium underline underline-offset-4"
                            >
                                {t('onboarding.status.contact_support')}
                            </Link>
                        }
                    />
                )}

                {splitting && (
                    <>
                        <input
                            type="hidden"
                            name="wallet_part"
                            value={walletPart.wallet.amount}
                        />
                        <dl
                            className="space-y-2 border-t pt-4 text-sm"
                            data-test="wallet-part"
                        >
                            {walletPart.balance && (
                                <SplitRow
                                    label={t('package.change.split_balance')}
                                >
                                    <MoneyAmount amount={walletPart.balance} />
                                </SplitRow>
                            )}
                            <SplitRow label={t('package.change.split_wallet')}>
                                <MoneyAmount
                                    amount={walletPart.wallet}
                                    direction="debit"
                                />
                            </SplitRow>
                            <SplitRow label={t('package.change.split_online')}>
                                <MoneyAmount
                                    amount={walletPart.online}
                                    className="font-semibold"
                                />
                            </SplitRow>
                        </dl>
                    </>
                )}

                {(errors.coupon ?? errors.gateway ?? errors.wallet_part) && (
                    <p className="text-danger text-sm font-medium">
                        {errors.coupon ?? errors.gateway ?? errors.wallet_part}
                    </p>
                )}

                {/* Asked only when the chosen method needs a postal address
                    and none is on file (D39). */}
                {!byWallet && (
                    <PayerAddressFields
                        payerAddress={payerAddress}
                        gateway={gateway}
                        errors={errors}
                    />
                )}
            </div>
        </SectionCard>
    );
}

function SplitRow({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-center justify-between gap-4">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="tabular-nums">{children}</dd>
        </div>
    );
}

/** The amount restated on the button: the last chance to notice it is wrong. */
export function PackagePayButton({
    processing,
    disabled,
    total,
    label,
}: {
    processing: boolean;
    disabled: boolean;
    total: Money;
    /** Instead of "Pay ৳…": paying from the wallet says so. */
    label?: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex justify-end">
            <SubmitButton
                processing={processing}
                processingLabel={t('onboarding.checkout.processing')}
                disabled={disabled}
                className="w-full sm:w-auto sm:min-w-48"
            >
                {label ??
                    t('onboarding.checkout.pay', { amount: total.formatted })}
            </SubmitButton>
        </div>
    );
}
