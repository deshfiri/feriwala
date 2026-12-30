import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { TicketPercent, X } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

export type CheckoutCouponOutcome = {
    accepted: boolean;
    code: string | null;
    name: string | null;
    discount: Money | null;
    reason: string | null;
    /** Banij chose it: no code was typed (D124). */
    automatic?: boolean;
    /** A delivery coupon: what it saves comes off delivery. */
    delivery?: boolean;
};

export type GivenCoupon = { code: string; name: string };

/**
 * The coupon code on a package checkout (D118, D124): onboarding, a renewal,
 * an upgrade. Typing a code works the order out again; an applied one is a
 * ticket with what it saves and Remove, and says when Banij applied it on its
 * own; a refused one says why beside the box. Codes staff gave the partner
 * sit under the box, one tap each.
 */
export default function CheckoutCoupon({
    form,
    coupon,
    given = [],
    typed,
}: {
    /** Where the code is sent: a Wayfinder `.form()`. */
    form: {
        action: string;
        method: 'post' | 'get' | 'put' | 'patch' | 'delete';
    };
    coupon: CheckoutCouponOutcome | null;
    given?: GivenCoupon[];
    /** The code typed, when the outcome itself has none to show. */
    typed?: string | null;
}) {
    const { t } = useTranslation();
    const applied = coupon?.accepted === true;
    const offers = given.filter((one) => one.code !== coupon?.code);
    // A code given by staff is sent by a form of its own.
    const [offerError, setOfferError] = useState<string | undefined>();

    return (
        <div className="space-y-2" data-test="checkout-coupon">
            <Form
                {...form}
                options={{ preserveScroll: true }}
                resetOnSuccess={false}
                onStart={() => setOfferError(undefined)}
            >
                {({ processing, errors }) => {
                    // Wholesale refuses the code itself; a package checkout
                    // answers with the refused outcome.
                    const refused =
                        errors.code ??
                        offerError ??
                        (coupon?.accepted === false
                            ? (coupon.reason ?? undefined)
                            : undefined);

                    return applied ? (
                        <div className="border-success/30 bg-success-subtle flex items-center gap-3 rounded-lg border border-dashed px-3 py-2.5">
                            <TicketPercent
                                className="text-success size-5 shrink-0"
                                aria-hidden="true"
                            />
                            <div className="min-w-0 flex-1" role="status">
                                <p className="truncate text-sm font-semibold">
                                    {t(
                                        coupon?.automatic
                                            ? 'billing.coupons.applied_automatically'
                                            : 'billing.coupons.applied',
                                        { code: coupon?.code ?? '' },
                                    )}
                                </p>
                                {coupon?.discount && (
                                    <p className="text-success text-sm">
                                        {t('billing.coupons.you_save', {
                                            amount: coupon.discount.formatted,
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
                                    defaultValue={coupon?.code ?? typed ?? ''}
                                    placeholder={t(
                                        'billing.coupons.placeholder',
                                    )}
                                    autoComplete="off"
                                    maxLength={40}
                                    className="font-mono uppercase placeholder:font-sans placeholder:normal-case"
                                    aria-invalid={refused !== undefined}
                                    aria-describedby={
                                        refused !== undefined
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
                            {refused !== undefined && (
                                <p
                                    id="coupon-reason"
                                    role="alert"
                                    className="text-danger text-sm font-medium"
                                >
                                    {refused}
                                </p>
                            )}
                        </div>
                    );
                }}
            </Form>
            {!applied && offers.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="text-muted-foreground text-xs">
                        {t('billing.coupons.yours')}
                    </span>
                    {offers.map((offer) => (
                        <Form
                            key={offer.code}
                            {...form}
                            options={{ preserveScroll: true }}
                            onStart={() => setOfferError(undefined)}
                            onError={(errors) => setOfferError(errors.code)}
                        >
                            {({ processing }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="code"
                                        value={offer.code}
                                    />
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                        className="h-7 rounded-full font-mono text-xs"
                                        title={offer.name}
                                        disabled={processing}
                                        data-test="checkout-coupon-offer"
                                    >
                                        {offer.code}
                                    </Button>
                                </>
                            )}
                        </Form>
                    ))}
                </div>
            )}
        </div>
    );
}
