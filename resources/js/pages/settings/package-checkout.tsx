import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import PackageChangeController from '@/actions/App/Http/Controllers/Erp/PackageChangeController';
import type {
    CheckoutCouponOutcome,
    GivenCoupon,
} from '@/components/checkout-coupon';
import {
    PackageOrderCard,
    PackagePayButton,
    PackagePaymentCard,
    type CheckoutGateway,
    type CheckoutQuote,
} from '@/components/checkout/package-checkout';
import Heading from '@/components/heading';
import type { PayerAddress } from '@/components/payer-address-fields';
import { useTranslation } from '@/hooks/use-translation';
import { index as choosePackage, store } from '@/routes/subscription/change';

/**
 * The checkout for moving up to a bigger package (D136): the same page, in
 * the same parts, as buying one at activation (§9). What is paid is the new
 * package's price less what the current one is worth, then any coupon and
 * tax, each on its own line. No figure is worked out here (§36.1); the server
 * works them out again when the payment is made.
 */
export default function PackageCheckout({
    package: pkg,
    current,
    quote,
    coupon = null,
    coupon_code: couponCode = null,
    given_coupons: givenCoupons = [],
    gateways,
    payer_address: payerAddress = null,
}: {
    package: { slug: string; name: string };
    /** The package the account is on now. */
    current: string | null;
    effective_from: string;
    quote: CheckoutQuote;
    coupon?: CheckoutCouponOutcome | null;
    coupon_code?: string | null;
    given_coupons?: GivenCoupon[];
    gateways: CheckoutGateway[];
    /** Null unless a gateway needs a postal address the account lacks. */
    payer_address?: PayerAddress | null;
}) {
    const { t } = useTranslation();
    const [gateway, setGateway] = useState(gateways[0]?.name ?? '');
    const title = t('package.change.checkout_title', { package: pkg.name });

    return (
        <>
            <Head title={title} />

            <h1 className="sr-only">{title}</h1>

            <div className="space-y-4 sm:space-y-6">
                <Heading
                    variant="small"
                    title={title}
                    description={t('package.change.checkout_description')}
                />

                <PackageOrderCard
                    name={pkg.name}
                    subtitle={
                        current
                            ? t('package.change.checkout_from', { current })
                            : null
                    }
                    quote={quote}
                    couponForm={PackageChangeController.applyCoupon.form()}
                    coupon={coupon}
                    couponTyped={couponCode}
                    given={givenCoupons}
                    changeHref={choosePackage()}
                    changeLabel={t('package.change.choose_another')}
                />

                <Form
                    {...store.form()}
                    className="space-y-4"
                    data-test="upgrade-checkout"
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="package"
                                value={pkg.slug}
                            />

                            {errors.package && (
                                <p className="text-danger text-sm font-medium">
                                    {errors.package}
                                </p>
                            )}

                            <PackagePaymentCard
                                gateways={gateways}
                                gateway={gateway}
                                onGateway={setGateway}
                                payerAddress={payerAddress}
                                errors={errors}
                            />

                            <PackagePayButton
                                processing={processing}
                                total={quote.total}
                                disabled={
                                    gateways.length === 0 || !quote.is_payable
                                }
                            />
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}
