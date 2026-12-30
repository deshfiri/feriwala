import { Link, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import ShipmentController from '@/actions/App/Http/Controllers/Admin/ShipmentController';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import SectionCard from '@/components/section-card';
import {
    StaffShippingLabelPanel,
    type StaffShippingLabel,
} from '@/components/shipping-label';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import MoneyInput from '@/components/money-input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import CourierLogo from '@/components/courier/courier-logo';

export type OrderShipment = {
    id: string;
    reference: string;
    provider: string;
    provider_logo?: string | null;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    tracking_number: string | null;
    label: StaffShippingLabel;
};

export type CourierProviderOption = {
    code: string;
    label: string;
    is_available: boolean;
};

/**
 * Every parcel raised for this order, and "Record a parcel sent another way":
 * the manual courier, for a parcel sent with a courier Banij is not connected
 * to or by the shop's own delivery person. Banij sends nothing to any courier
 * from here; staff type the tracking number and move its status by hand.
 *
 * Connected couriers (Steadfast, Pathao, RedX, Carrybee) are booked from the
 * order's progress card, and its label is printed and corrected there too. On
 * an order that books one (`connected`), this card only lists the parcel: its
 * reference, courier, tracking number and status, with nothing to do twice.
 * Only the manual provider is selectable here; the rest are shown disabled,
 * with the reason.
 */
export default function ShipmentsPanel({
    orderId,
    orderReference,
    shipments,
    courierProviders,
    connected = false,
    prepaid = false,
}: {
    orderId: string;
    orderReference: string;
    shipments: OrderShipment[];
    courierProviders: CourierProviderOption[];
    /** The order books a connected courier from its progress card. */
    connected?: boolean;
    /** Paid online: the courier collects nothing, so there is no amount to enter. */
    prepaid?: boolean;
}) {
    const { t } = useTranslation();
    const [creating, setCreating] = useState(false);

    const form = useForm({
        provider:
            courierProviders.find((provider) => provider.is_available)?.code ??
            '',
        tracking_number: '',
        delivery_charge: '',
        cod_amount: '',
        weight: '',
        length: '',
        width: '',
        height: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((data) => ({
            provider: data.provider,
            tracking_number: data.tracking_number || null,
            delivery_charge: data.delivery_charge,
            cod_amount: prepaid ? null : data.cod_amount || null,
            packages: [
                {
                    weight: data.weight || null,
                    length: data.length || null,
                    width: data.width || null,
                    height: data.height || null,
                },
            ],
        }));

        form.post(ShipmentController.store.url(orderId), {
            preserveScroll: true,
            onSuccess: () => {
                setCreating(false);
                form.reset();
            },
        });
    };

    const recordButton = (
        <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={() => setCreating(true)}
            data-test="record-parcel"
        >
            {t('courier.admin.create_action')}
        </Button>
    );
    // Only the couriers that can be chosen here: connected ones are booked
    // from the order's progress card.
    const choosable = courierProviders.filter(
        (provider) => provider.is_available,
    );
    const size = (
        key: 'weight' | 'length' | 'width' | 'height',
        label: string,
    ) => (
        <FormField label={label} error={form.errors[key]}>
            {(field) => (
                <Input
                    {...field}
                    inputMode="decimal"
                    placeholder="0"
                    value={form.data[key]}
                    onChange={(e) => form.setData(key, e.target.value)}
                />
            )}
        </FormField>
    );

    // The form, the same in both layouts.
    const dialog = (
        <Dialog open={creating} onOpenChange={setCreating}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('courier.admin.create_title', {
                            reference: orderReference,
                        })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('courier.admin.create_description')}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-5">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label={t('courier.admin.provider')}
                            error={form.errors.provider}
                            required
                        >
                            {(field) => (
                                <Select
                                    value={form.data.provider}
                                    onValueChange={(value) =>
                                        form.setData('provider', value)
                                    }
                                >
                                    <SelectTrigger
                                        id={field.id}
                                        aria-invalid={field['aria-invalid']}
                                        className="w-full"
                                    >
                                        <SelectValue
                                            placeholder={t(
                                                'common.actions.select',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {choosable.map((provider) => (
                                            <SelectItem
                                                key={provider.code}
                                                value={provider.code}
                                            >
                                                {provider.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </FormField>

                        <FormField
                            label={t('courier.admin.tracking_number')}
                            error={form.errors.tracking_number}
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    placeholder={t('courier.admin.optional')}
                                    value={form.data.tracking_number}
                                    onChange={(e) =>
                                        form.setData(
                                            'tracking_number',
                                            e.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>

                        <MoneyInput
                            id="parcel-delivery-charge"
                            name="delivery_charge"
                            label={t('courier.admin.delivery_charge')}
                            value={form.data.delivery_charge}
                            onChange={(value) =>
                                form.setData('delivery_charge', value)
                            }
                            error={form.errors.delivery_charge}
                            required
                        />

                        {prepaid ? (
                            <div className="space-y-2">
                                <p className="text-sm font-medium">
                                    {t('courier.admin.cod_amount')}
                                </p>
                                <p className="text-muted-foreground text-sm">
                                    {t('courier.admin.cod_prepaid')}
                                </p>
                            </div>
                        ) : (
                            <MoneyInput
                                id="parcel-cod-amount"
                                name="cod_amount"
                                label={t('courier.admin.cod_amount')}
                                value={form.data.cod_amount}
                                onChange={(value) =>
                                    form.setData('cod_amount', value)
                                }
                                error={form.errors.cod_amount}
                            />
                        )}
                    </div>

                    <fieldset className="bg-muted/40 space-y-3 rounded-lg p-4">
                        <legend className="float-left mb-3 w-full text-sm font-medium">
                            {t('courier.admin.package_group')}{' '}
                            <span className="text-muted-foreground font-normal">
                                · {t('courier.admin.optional')}
                            </span>
                        </legend>
                        <div className="clear-both grid grid-cols-2 gap-3 sm:grid-cols-4">
                            {size('weight', t('courier.admin.package_weight'))}
                            {size('length', t('courier.admin.package_length'))}
                            {size('width', t('courier.admin.package_width'))}
                            {size('height', t('courier.admin.package_height'))}
                        </div>
                    </fieldset>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => setCreating(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton processing={form.processing}>
                            {t('courier.admin.save')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );

    // The order books a connected courier from its progress card: until the
    // parcel exists there is nothing to list, and none is recorded by hand.
    if (connected && shipments.length === 0) {
        return null;
    }

    return (
        <SectionCard
            title={t('courier.admin.title')}
            actions={connected ? undefined : recordButton}
        >
            {shipments.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('courier.admin.empty')}
                </p>
            ) : (
                <ul className="divide-border divide-y">
                    {shipments.map((shipment) => (
                        <li key={shipment.id} className="space-y-3 py-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="min-w-0">
                                    <Link
                                        href={ShipmentController.show(
                                            shipment.id,
                                        )}
                                        className="font-mono text-sm font-medium underline-offset-4 hover:underline"
                                    >
                                        {shipment.reference}
                                    </Link>
                                    <div className="text-muted-foreground flex items-center gap-1.5 text-xs">
                                        <CourierLogo
                                            name={shipment.provider}
                                            logo={shipment.provider_logo}
                                        />
                                        {shipment.tracking_number &&
                                            ` · ${shipment.tracking_number}`}
                                    </div>
                                </div>
                                <StatusPill
                                    tone={shipment.status_tone}
                                    label={shipment.status_label}
                                />
                            </div>
                            {/* A connected courier's label lives on the progress card. */}
                            {!connected && (
                                <StaffShippingLabelPanel
                                    label={shipment.label}
                                    compact
                                />
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {!connected && dialog}
        </SectionCard>
    );
}
