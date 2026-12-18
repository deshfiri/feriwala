import { Head } from '@inertiajs/react';
import BillingAddressController from '@/actions/App/Http/Controllers/Settings/BillingAddressController';
import EditCard, { EditForm } from '@/components/edit-card';
import Notice from '@/components/notice';
import type { AddressPlace } from '@/components/address-book/area-picker';
import {
    PayerAddressInputs,
    type PayerAddressCurrent,
} from '@/components/payer-address-fields';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { edit } from '@/routes/subscription/billing-address';

/**
 * Settings → Billing address: the address every online payment is made with,
 * on any payment method. The same one a payment screen asks for while it is
 * missing; changed here, it is what every later payment uses.
 */
export default function BillingAddress({
    address,
    place,
    complete,
    can_edit: canEdit,
    then = null,
}: {
    address: PayerAddressCurrent;
    place: AddressPlace | null;
    complete: boolean;
    can_edit: boolean;
    /** Sent here by Pay now or Add money: saving goes back there. */
    then?: 'wallet' | 'add_money' | null;
}) {
    const { t } = useTranslation();

    const summary = (
        [
            ['line_1', t('onboarding.checkout.address.line_1')],
            ['area', t('address.fields.area')],
            ['district', t('address.fields.district')],
        ] as const
    )
        .filter(([field]) => (address[field] ?? '') !== '')
        .map(([field, label]) => ({ label, value: address[field] }));

    return (
        <>
            <Head title={t('common.settings.billing_address.title')} />

            <h1 className="sr-only">
                {t('common.settings.billing_address.title')}
            </h1>

            {then && !complete && (
                <Notice
                    tone="info"
                    title={t('common.settings.billing_address.then_title')}
                    data-test="billing-address-then"
                >
                    {t('common.settings.billing_address.then_body')}
                </Notice>
            )}

            <EditCard
                title={t('common.settings.billing_address.title')}
                description={t('common.settings.billing_address.description')}
                canEdit={canEdit}
                defaultOpen={then !== null && canEdit}
                // The district and area lists open below their field: the card
                // must not cut them off.
                className="overflow-visible"
                summary={
                    summary.length > 0
                        ? summary
                        : [
                              {
                                  value: t(
                                      'common.settings.billing_address.not_set',
                                  ),
                              },
                          ]
                }
                after={
                    <>
                        {!complete && (
                            <p
                                className="text-warning text-sm"
                                role="status"
                                data-test="billing-address-incomplete"
                            >
                                {t(
                                    'common.settings.billing_address.incomplete',
                                )}
                            </p>
                        )}
                        {!canEdit && (
                            <p className="text-muted-foreground text-sm">
                                {t(
                                    'common.settings.billing_address.owner_only',
                                )}
                            </p>
                        )}
                    </>
                }
            >
                <EditForm
                    {...BillingAddressController.update.form()}
                    options={{ preserveScroll: true }}
                    className="space-y-4"
                >
                    {({ processing, errors }) => (
                        <>
                            {then && (
                                <input type="hidden" name="then" value={then} />
                            )}
                            <PayerAddressInputs
                                current={address}
                                place={place}
                                errors={errors}
                            />

                            <Button
                                disabled={processing}
                                data-test="save-billing-address"
                                className="w-full sm:w-auto"
                            >
                                {t('common.settings.billing_address.save')}
                            </Button>
                        </>
                    )}
                </EditForm>
            </EditCard>
        </>
    );
}

BillingAddress.layout = {
    breadcrumbs: [
        {
            title: 'common.settings.nav.billing_address',
            href: edit(),
        },
    ],
};
