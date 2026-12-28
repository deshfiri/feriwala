import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import {
    PackageOrderCard,
    PackagePayButton,
    PackagePaymentCard,
    type CheckoutGateway,
    type CheckoutQuote,
} from '@/components/checkout/package-checkout';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import CheckoutController from '@/actions/App/Http/Controllers/Erp/CheckoutController';
import type {
    CheckoutCouponOutcome,
    GivenCoupon,
} from '@/components/checkout-coupon';
import { useTranslation } from '@/hooks/use-translation';
import type { PayerAddress } from '@/components/payer-address-fields';

type Quote = CheckoutQuote;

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
type Coupon = CheckoutCouponOutcome;

export default function Checkout({
    package: pkg,
    quote,
    coupon = null,
    given_coupons = [],
    deadline,
    gateways,
    payer_address: payerAddress = null,
}: {
    package: { slug: string; name: string; validity_days: number | null };
    quote: Quote;
    coupon?: Coupon | null;
    given_coupons?: GivenCoupon[];
    /** Where the last attempt at paying for this got to. */
    deadline: {
        hours: number | null;
        expires_at: string | null;
        expired: boolean;
        /** Money arrived after the checkout expired. Do not invite another. */
        reconciling: boolean;
    };
    gateways: CheckoutGateway[];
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
                <PackageOrderCard
                    name={pkg.name}
                    subtitle={
                        pkg.validity_days
                            ? t('onboarding.checkout.validity', {
                                  days: pkg.validity_days,
                              })
                            : null
                    }
                    quote={quote}
                    couponForm={CheckoutController.applyCoupon.form()}
                    coupon={coupon}
                    given={given_coupons}
                    changeHref="/packages"
                    changeLabel={t('onboarding.checkout.change_package')}
                />

                <Form action="/checkout" method="post" className="space-y-4">
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="shown_total"
                                value={quote.total.amount}
                            />
                            <PackagePaymentCard
                                gateways={gateways}
                                gateway={gateway}
                                onGateway={setGateway}
                                payerAddress={payerAddress}
                                errors={errors}
                            />

                            {deadline.expires_at !== null && (
                                <p className="text-muted-foreground text-sm">
                                    {t('billing.deadline.checkout_due', {
                                        date: new Date(
                                            deadline.expires_at,
                                        ).toLocaleString(locale),
                                    })}
                                </p>
                            )}

                            <PackagePayButton
                                processing={processing}
                                total={quote.total}
                                disabled={
                                    gateways.length === 0 ||
                                    !quote.is_payable ||
                                    // A payment is already being reconciled.
                                    // Paying again would be paying twice.
                                    deadline.reconciling
                                }
                            />
                        </>
                    )}
                </Form>
            </PageContainer>
        </>
    );
}
