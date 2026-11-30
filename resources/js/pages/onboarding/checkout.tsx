import { Form, Head, Link } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { useState } from 'react';
import SubmitButton from '@/components/forms/submit-button';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Money } from '@/lib/money';
import GatewayName from '@/components/gateway-name';
import GatewayFxNote, { type GatewayFx } from '@/components/gateway-fx-note';
import InputError from '@/components/input-error';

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

const ADDRESS_FIELDS = [
    'line_1',
    'area',
    'city',
    'district',
    'postcode',
] as const;

type AddressField = (typeof ADDRESS_FIELDS)[number];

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
export default function Checkout({
    package: pkg,
    quote,
    coupon,
    deadline,
    gateways,
    payer_address: payerAddress = null,
}: {
    package: { slug: string; name: string; validity_days: number | null };
    quote: Quote;
    /** The code held for this checkout, accepted or refused with a reason. */
    coupon?: {
        accepted: boolean;
        code: string | null;
        name: string | null;
        discount: Money | null;
        reason: string | null;
    } | null;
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
    payer_address?: {
        gateways: string[];
        current: Partial<Record<AddressField, string | null>>;
    } | null;
}) {
    const { t, locale } = useTranslation();
    const [gateway, setGateway] = useState(gateways[0]?.name ?? '');

    return (
        <>
            <Head title={t('onboarding.checkout.title')} />

            <PageContainer width="narrow">
                <header className="space-y-1">
                    <h1 className="text-xl font-semibold tracking-tight">
                        {t('onboarding.checkout.heading')}
                    </h1>
                    <p className="text-muted-foreground text-sm">
                        {pkg.name}
                        {pkg.validity_days && ` · ${pkg.validity_days} days`}
                    </p>
                </header>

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

                <section className="bg-card border-border overflow-hidden rounded-xl border shadow-sm">
                    <dl className="divide-border divide-y">
                        {quote.lines.map((line) => (
                            <div
                                key={line.type}
                                className="flex items-center justify-between gap-4 px-4 py-2.5"
                            >
                                <dt className="text-sm">{line.label}</dt>
                                <dd>
                                    <MoneyAmount
                                        amount={line.amount}
                                        direction={
                                            line.is_deduction
                                                ? 'credit'
                                                : 'neutral'
                                        }
                                        showSign={line.is_deduction}
                                    />
                                </dd>
                            </div>
                        ))}

                        <div className="bg-muted flex items-center justify-between gap-4 px-4 py-3">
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

                    {/*
                        The tax behind the single Tax line, per rate (D19). A
                        rolled-up figure cannot answer "at what rate, on what",
                        which is the question anybody filing a return has.
                        Inclusive tax is shown here and nowhere else: it is
                        already inside the fees above, and a second line would
                        read as a second charge.
                    */}
                    {quote.tax.length > 0 && (
                        <dl className="border-border divide-border divide-y border-t">
                            {quote.tax.map((charge) => (
                                <div
                                    key={`${charge.code}-${charge.rate_basis_points}-${charge.mode}`}
                                    className="text-muted-foreground flex items-center justify-between gap-4 px-4 py-2 text-xs"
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
                        </dl>
                    )}
                </section>

                {/*
                    Applying a code recalculates the quote and reserves nothing:
                    a coupon is held when somebody commits to paying, not when
                    they look at the page (§9). The refusal says which part
                    failed, because "not valid" gives nobody a next step.
                */}
                <Form
                    action="/checkout/coupon"
                    method="post"
                    className="bg-card border-border space-y-3 rounded-xl border p-5 shadow-sm"
                >
                    {({ processing }) => (
                        <>
                            <Label htmlFor="coupon-code">
                                {t('billing.coupons.label')}
                            </Label>

                            <div className="flex gap-2">
                                <Input
                                    id="coupon-code"
                                    name="code"
                                    defaultValue={coupon?.code ?? ''}
                                    placeholder={t(
                                        'billing.coupons.placeholder',
                                    )}
                                    className="font-mono uppercase"
                                />

                                <Button
                                    type="submit"
                                    variant="secondary"
                                    disabled={processing}
                                >
                                    {t('billing.coupons.apply')}
                                </Button>
                            </div>

                            {coupon?.accepted === true && (
                                <p
                                    className="text-sm font-medium"
                                    role="status"
                                >
                                    {t('billing.coupons.applied', {
                                        code: coupon.code ?? '',
                                    })}
                                </p>
                            )}

                            {coupon?.accepted === false &&
                                coupon.reason !== null && (
                                    <p
                                        className="text-danger text-sm font-medium"
                                        role="status"
                                    >
                                        {coupon.reason}
                                    </p>
                                )}
                        </>
                    )}
                </Form>

                <Form
                    action="/checkout"
                    method="post"
                    className="bg-card border-border space-y-4 rounded-xl border p-5 shadow-sm"
                >
                    {({ processing, errors }) => (
                        <>
                            <fieldset className="space-y-2">
                                <legend className="mb-2 text-sm font-medium">
                                    {t('onboarding.checkout.pay_with')}
                                </legend>

                                {gateways.map((option) => (
                                    <label
                                        key={option.name}
                                        className={cn(
                                            'flex cursor-pointer items-center gap-3 rounded-md border p-3 text-sm',
                                            gateway === option.name
                                                ? 'border-brand bg-brand-subtle'
                                                : 'border-input hover:bg-muted',
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="gateway"
                                            value={option.name}
                                            checked={gateway === option.name}
                                            onChange={() =>
                                                setGateway(option.name)
                                            }
                                            className="accent-brand"
                                        />
                                        <span className="min-w-0">
                                            <GatewayName
                                                name={option.name}
                                                label={option.label}
                                            />
                                            <GatewayFxNote fx={option.fx} />
                                        </span>
                                    </label>
                                ))}

                                {gateways.length === 0 && (
                                    <p className="text-danger text-sm">
                                        {t('onboarding.checkout.no_gateway')}
                                    </p>
                                )}
                            </fieldset>

                            {errors.gateway && (
                                <p className="text-danger text-sm font-medium">
                                    {errors.gateway}
                                </p>
                            )}

                            {/*
                                EPS needs the payer's postal address, and a new
                                Partner pays before onboarding asks where they
                                live (D39). Asked here only when the chosen
                                method needs it and none is on file.
                            */}
                            {payerAddress?.gateways.includes(gateway) && (
                                <fieldset
                                    className="space-y-3"
                                    data-test="payer-address"
                                >
                                    <legend className="text-sm font-medium">
                                        {t('onboarding.checkout.address.heading')}
                                    </legend>
                                    <p className="text-muted-foreground text-xs">
                                        {t(
                                            'onboarding.checkout.address.description',
                                        )}
                                    </p>

                                    {ADDRESS_FIELDS.map((field) => (
                                        <div key={field} className="space-y-1.5">
                                            <Label
                                                htmlFor={`payer-address-${field}`}
                                            >
                                                {t(
                                                    `onboarding.checkout.address.${field}`,
                                                )}
                                            </Label>
                                            <Input
                                                id={`payer-address-${field}`}
                                                name={`address[${field}]`}
                                                defaultValue={
                                                    payerAddress.current[
                                                        field
                                                    ] ?? ''
                                                }
                                                required={field !== 'area'}
                                                inputMode={
                                                    field === 'postcode'
                                                        ? 'numeric'
                                                        : undefined
                                                }
                                                maxLength={
                                                    field === 'postcode'
                                                        ? 4
                                                        : 255
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[`address.${field}`]
                                                }
                                            />
                                        </div>
                                    ))}
                                </fieldset>
                            )}

                            {/* The amount is restated next to the button — the
                                last chance to notice it is wrong. */}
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
                                className="w-full"
                            >
                                {t('onboarding.checkout.pay', {
                                    amount: quote.total.formatted,
                                })}
                            </SubmitButton>

                            {deadline.expires_at !== null && (
                                <p className="text-muted-foreground text-center text-xs">
                                    {t('billing.deadline.checkout_due', {
                                        date: new Date(
                                            deadline.expires_at,
                                        ).toLocaleString(locale),
                                    })}
                                </p>
                            )}

                            <p className="text-muted-foreground flex items-center justify-center gap-1.5 text-xs">
                                <Lock className="size-3" aria-hidden="true" />
                                {t('onboarding.checkout.redirect_notice')}
                            </p>
                        </>
                    )}
                </Form>

                <p className="text-center">
                    <Button asChild variant="ghost" size="sm">
                        <Link href="/packages">
                            {t('onboarding.checkout.choose_different')}
                        </Link>
                    </Button>
                </p>
            </PageContainer>
        </>
    );
}
