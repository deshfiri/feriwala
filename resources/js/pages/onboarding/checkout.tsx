import { Form, Head, Link } from '@inertiajs/react';
import { Package as PackageIcon, TicketPercent, X } from 'lucide-react';
import { useState } from 'react';
import SubmitButton from '@/components/forms/submit-button';
import { ChoiceList, ChoiceRow } from '@/components/kyc/choice-list';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import CheckoutController from '@/actions/App/Http/Controllers/Erp/CheckoutController';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import GatewayName from '@/components/gateway-name';
import GatewayFxNote, { type GatewayFx } from '@/components/gateway-fx-note';
import PayerAddressFields, {
    type PayerAddress,
} from '@/components/payer-address-fields';

type QuoteLine = {
    type: string;
    label: string;
    amount: Money;
    is_deduction: boolean;
};

/** One rate's share of the tax, behind the single Tax line (D19). */
type TaxCharge = {
    code: string;
    label: string;
    rate_basis_points: number;
    mode: string;
    net: Money;
    tax: Money;
    gross: Money;
};

type Quote = {
    lines: QuoteLine[];
    subtotal: Money;
    total: Money;
    currency: string;
    is_payable: boolean;
    tax: TaxCharge[];
    tax_included: Money;
};

/**
 * The activation checkout (§9).
 *
 * Every component is itemised — registration fee, package fee, discount, tax,
 * deposit, gateway charge. §9 requires them stored separately, and showing them
 * separately is the same courtesy: someone should be able to see what each part
 * of their first payment is for.
 *
 * No total is computed here. The figures arrive calculated and this only
 * renders them (§36.1).
 */
/** The code held for this checkout, accepted or refused with a reason (D118). */
type Coupon = {
    accepted: boolean;
    code: string | null;
    name: string | null;
    discount: Money | null;
    reason: string | null;
};

export default function Checkout({
    package: pkg,
    quote,
    coupon = null,
    deadline,
    gateways,
    payer_address: payerAddress = null,
}: {
    package: { slug: string; name: string; validity_days: number | null };
    quote: Quote;
    coupon?: Coupon | null;
    /** Where the last attempt at paying for this got to. */
    deadline: {
        hours: number | null;
        expires_at: string | null;
        expired: boolean;
        /** Money arrived after the checkout expired. Do not invite another. */
        reconciling: boolean;
    };
    gateways: { name: string; label: string; fx?: GatewayFx | null }[];
    /** Null unless a gateway needs a postal address the account lacks. */
    payer_address?: PayerAddress | null;
}) {
    const { t, locale } = useTranslation();
    const [gateway, setGateway] = useState(gateways[0]?.name ?? '');

    return (
        <>
            <Head title={t('onboarding.checkout.title')} />

            <PageContainer width="form">
                <OnboardingSteps />
                <PageHeader
                    title={t('onboarding.checkout.heading')}
                    description={t('onboarding.checkout.description')}
                />

                {/*
                    A checkout that ran out (§9). Said plainly and first,
                    because the page below it looks exactly as it did before and
                    the applicant needs to know why nothing they did took.
                */}
                {deadline.expired && !deadline.reconciling && (
                    <Alert variant="destructive" role="status">
                        <AlertTitle>
                            {t('billing.deadline.checkout_expired_title')}
                        </AlertTitle>
                        <AlertDescription>
                            {t('billing.deadline.checkout_expired_body')}
                        </AlertDescription>
                    </Alert>
                )}

                {/*
                    Money reached us after this checkout closed (§26.4). The one
                    state where "try again" would be the wrong thing to offer:
                    somebody who has already paid must not be invited to pay
                    twice while a person sorts it out.
                */}
                {deadline.reconciling && (
                    <Alert role="status">
                        <AlertTitle>
                            {t('payment.checkout.reconciling_title')}
                        </AlertTitle>
                        <AlertDescription>
                            {t('payment.checkout.reconciling_body')}
                        </AlertDescription>
                    </Alert>
                )}

                {/* What is being paid for, each part on its own line (§9),
                    and the way back to the packages at the top. */}
                <SectionCard
                    title={t('onboarding.checkout.order')}
                    actions={
                        <Button asChild variant="outline" size="sm">
                            <Link href="/packages">
                                {t('onboarding.checkout.change_package')}
                            </Link>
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
                            <p className="text-base font-semibold">
                                {pkg.name}
                            </p>
                            {pkg.validity_days && (
                                <p className="text-muted-foreground text-sm">
                                    {t('onboarding.checkout.validity', {
                                        days: pkg.validity_days,
                                    })}
                                </p>
                            )}
                        </div>
                    </div>

                    <dl className="divide-border divide-y border-t">
                        {quote.lines.map((line) => (
                            <div
                                key={line.type}
                                className="flex items-center justify-between gap-4 px-4 py-3 sm:px-5"
                            >
                                <dt className="text-sm">{line.label}</dt>
                                <dd>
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
                            The tax behind the single Tax line, per rate (D19).
                            A rolled-up figure cannot answer "at what rate, on
                            what", which is the question anybody filing a
                            return has. Inclusive tax is shown here and nowhere
                            else: it is already inside the fees above, and a
                            second line would read as a second charge.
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
                                <dd className="tabular-nums">
                                    {charge.tax.formatted}
                                </dd>
                            </div>
                        ))}

                        {/* A coupon code, just above what it changes (D118). */}
                        <CouponRow coupon={coupon} />

                        <div className="bg-muted/60 flex items-center justify-between gap-4 px-4 py-4 sm:px-5">
                            <dt className="text-sm font-semibold">
                                {t('onboarding.checkout.total_payable')}
                            </dt>
                            <dd>
                                <MoneyAmount
                                    amount={quote.total}
                                    size="large"
                                />
                            </dd>
                        </div>
                    </dl>
                </SectionCard>

                <Form action="/checkout" method="post" className="space-y-4">
                    {({ processing, errors }) => (
                        <>
                            <SectionCard
                                title={t('onboarding.checkout.pay_title')}
                                description={t(
                                    'onboarding.checkout.redirect_notice',
                                )}
                            >
                                <div className="space-y-4">
                                    {gateways.length > 0 ? (
                                        <ChoiceList
                                            kind="radio"
                                            label={t(
                                                'onboarding.checkout.pay_with',
                                            )}
                                            stacked
                                            data-test="checkout-gateways"
                                        >
                                            {gateways.map((option) => (
                                                <ChoiceRow
                                                    key={option.name}
                                                    kind="radio"
                                                    name="gateway"
                                                    value={option.name}
                                                    checked={
                                                        gateway === option.name
                                                    }
                                                    onPick={() =>
                                                        setGateway(option.name)
                                                    }
                                                    title={
                                                        <GatewayName
                                                            name={option.name}
                                                            label={option.label}
                                                        />
                                                    }
                                                    description={
                                                        option.fx ? (
                                                            <GatewayFxNote
                                                                fx={option.fx}
                                                            />
                                                        ) : undefined
                                                    }
                                                />
                                            ))}
                                        </ChoiceList>
                                    ) : (
                                        <Notice
                                            tone="warning"
                                            role="alert"
                                            title={t(
                                                'onboarding.checkout.no_gateway',
                                            )}
                                            action={
                                                <Link
                                                    href="/support"
                                                    className="text-foreground text-sm font-medium underline underline-offset-4"
                                                >
                                                    {t(
                                                        'onboarding.status.contact_support',
                                                    )}
                                                </Link>
                                            }
                                        />
                                    )}

                                    {errors.gateway && (
                                        <p className="text-danger text-sm font-medium">
                                            {errors.gateway}
                                        </p>
                                    )}

                                    {/*
                                        EPS needs the payer's postal address,
                                        and a new Partner pays before
                                        onboarding asks where they live (D39).
                                        Asked here only when the chosen method
                                        needs it and none is on file.
                                    */}
                                    <PayerAddressFields
                                        payerAddress={payerAddress}
                                        gateway={gateway}
                                        errors={errors}
                                    />
                                </div>
                            </SectionCard>

                            {deadline.expires_at !== null && (
                                <p className="text-muted-foreground text-sm">
                                    {t('billing.deadline.checkout_due', {
                                        date: new Date(
                                            deadline.expires_at,
                                        ).toLocaleString(locale),
                                    })}
                                </p>
                            )}

                            {/* The amount is restated on the button: the last
                                chance to notice it is wrong. */}
                            <div className="flex justify-end">
                                <SubmitButton
                                    processing={processing}
                                    processingLabel={t(
                                        'onboarding.checkout.processing',
                                    )}
                                    disabled={
                                        gateways.length === 0 ||
                                        !quote.is_payable ||
                                        // A payment is already being reconciled.
                                        // Paying again would be paying twice.
                                        deadline.reconciling
                                    }
                                    className="w-full sm:w-auto sm:min-w-48"
                                >
                                    {t('onboarding.checkout.pay', {
                                        amount: quote.total.formatted,
                                    })}
                                </SubmitButton>
                            </div>
                        </>
                    )}
                </Form>
            </PageContainer>
        </>
    );
}

/**
 * The coupon code on the package checkout (D118). Typing one recalculates the
 * order and spends nothing: it is held when the partner pays. Once accepted it
 * shows as a ticket with what it saves and a way to take it off; a refusal
 * says why, beside the box.
 */
function CouponRow({ coupon }: { coupon: Coupon | null }) {
    const { t } = useTranslation();
    const applied = coupon?.accepted === true;

    return (
        <div className="px-4 py-3 sm:px-5" data-test="checkout-coupon">
            <dt className="sr-only">{t('billing.coupons.title')}</dt>
            <dd>
                <Form
                    {...CheckoutController.applyCoupon.form()}
                    options={{ preserveScroll: true }}
                    resetOnSuccess={false}
                >
                    {({ processing }) =>
                        applied ? (
                            <div className="border-success/30 bg-success-subtle flex items-center gap-3 rounded-lg border border-dashed px-3 py-2.5">
                                <TicketPercent
                                    className="text-success size-5 shrink-0"
                                    aria-hidden="true"
                                />
                                <div className="min-w-0 flex-1" role="status">
                                    <p className="truncate text-sm font-semibold">
                                        {t('billing.coupons.applied', {
                                            code: coupon?.code ?? '',
                                        })}
                                    </p>
                                    {coupon?.discount && (
                                        <p className="text-success text-sm">
                                            {t('billing.coupons.you_save', {
                                                amount: coupon.discount
                                                    .formatted,
                                            })}
                                        </p>
                                    )}
                                </div>
                                <input type="hidden" name="code" value="" />
                                <Button
                                    type="submit"
                                    variant="ghost"
                                    size="sm"
                                    disabled={processing}
                                    data-test="checkout-coupon-remove"
                                >
                                    {processing ? (
                                        <Spinner />
                                    ) : (
                                        <X aria-hidden="true" />
                                    )}
                                    {t('billing.coupons.remove')}
                                </Button>
                            </div>
                        ) : (
                            <div className="space-y-1.5">
                                <label
                                    htmlFor="coupon-code"
                                    className="text-sm font-medium"
                                >
                                    {t('billing.coupons.title')}
                                </label>
                                <div className="flex gap-2">
                                    <Input
                                        id="coupon-code"
                                        name="code"
                                        defaultValue={coupon?.code ?? ''}
                                        placeholder={t(
                                            'billing.coupons.placeholder',
                                        )}
                                        autoComplete="off"
                                        maxLength={40}
                                        className="font-mono uppercase placeholder:font-sans placeholder:normal-case"
                                        aria-invalid={
                                            coupon?.accepted === false
                                        }
                                        aria-describedby={
                                            coupon?.accepted === false
                                                ? 'coupon-reason'
                                                : undefined
                                        }
                                    />
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        disabled={processing}
                                        data-test="checkout-coupon-apply"
                                    >
                                        {processing && <Spinner />}
                                        {t('billing.coupons.apply')}
                                    </Button>
                                </div>
                                {coupon?.accepted === false &&
                                    coupon.reason !== null && (
                                        <p
                                            id="coupon-reason"
                                            role="alert"
                                            className="text-danger text-sm font-medium"
                                        >
                                            {coupon.reason}
                                        </p>
                                    )}
                            </div>
                        )
                    }
                </Form>
            </dd>
        </div>
    );
}
