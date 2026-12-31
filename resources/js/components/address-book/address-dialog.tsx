import { Form } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PhoneFormInput from '@/components/forms/phone-form-input';
import type { DiallingCode } from '@/components/forms/phone-field';
import AreaPicker from '@/components/address-book/area-picker';
import type {
    AddressFormAction,
    AddressRow,
} from '@/components/address-book/types';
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
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Create or update an address in the shared address book.
 *
 * Shared by the Client/Partner and the Supplier address screens — nothing
 * here is guard-specific. The caller resolves its own Wayfinder action
 * (`AddressController.store.form()` or `.update.form(id)`) and its own
 * lookup URLs, so this component carries no route import of its own.
 */
export default function AddressDialog({
    open,
    onOpenChange,
    types,
    address,
    form,
    districtsUrl,
    areasUrl,
    diallingCodes = [],
}: {
    /** For the contact number's country picker. */
    diallingCodes?: DiallingCode[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
    types: string[];
    address?: AddressRow;
    form: AddressFormAction;
    districtsUrl: string;
    areasUrl: (district: string) => string;
}) {
    const { t } = useTranslation();
    const isEditing = address !== undefined;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex flex-col sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {isEditing
                            ? t('address.actions.edit')
                            : t('address.actions.add')}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {t('address.form_description')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...form}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    className="flex min-h-0 flex-col gap-4"
                >
                    {({ errors, processing }) => (
                        <>
                            {/*
                             * The fields scroll between the title and the
                             * buttons, so on a phone's sheet the close
                             * button and Save stay in view.
                             */}
                            <div className="-mx-6 -my-1 min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-1">
                                <div className="grid gap-2">
                                    <Label htmlFor="address-type">
                                        {t('address.fields.type')}
                                    </Label>
                                    <select
                                        id="address-type"
                                        name="type"
                                        required
                                        className={controlClass}
                                        defaultValue={address?.type ?? types[0]}
                                    >
                                        {types.map((value) => (
                                            <option key={value} value={value}>
                                                {t(`address.types.${value}`)}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.type} />
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="address-contact-name">
                                            {t('address.fields.contact_name')}
                                        </Label>
                                        <Input
                                            id="address-contact-name"
                                            name="contact_name"
                                            defaultValue={address?.contact_name}
                                            required
                                            maxLength={150}
                                            placeholder={t(
                                                'placeholder.person',
                                            )}
                                        />
                                        <InputError
                                            message={errors.contact_name}
                                        />
                                    </div>

                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="address-contact-mobile">
                                            {t('address.fields.contact_mobile')}
                                        </Label>
                                        <PhoneFormInput
                                            id="address-contact-mobile"
                                            name="contact_mobile"
                                            codes={diallingCodes}
                                            defaultValue={
                                                address?.contact_mobile
                                            }
                                            hideMessage={
                                                errors.contact_mobile !==
                                                undefined
                                            }
                                            required
                                        />
                                        <InputError
                                            message={errors.contact_mobile}
                                        />
                                    </div>
                                </div>

                                <AreaPicker
                                    initial={address?.location}
                                    error={errors.area_id}
                                    districtsUrl={districtsUrl}
                                    areasUrl={areasUrl}
                                    postcode={address?.postcode}
                                    postcodeName="postcode"
                                    postcodeError={errors.postcode}
                                />

                                <div className="grid gap-2">
                                    <Label htmlFor="address-detailed">
                                        {t('address.fields.detailed_address')}
                                    </Label>
                                    <textarea
                                        id="address-detailed"
                                        name="detailed_address"
                                        required
                                        maxLength={500}
                                        defaultValue={address?.detailed_address}
                                        className={`${controlClass} min-h-24`}
                                        placeholder={t(
                                            'address.banij.detailed_placeholder',
                                        )}
                                    />
                                    <InputError
                                        message={errors.detailed_address}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="address-landmark">
                                            {t('address.fields.landmark')}
                                        </Label>
                                        <Input
                                            id="address-landmark"
                                            name="landmark"
                                            defaultValue={
                                                address?.landmark ?? ''
                                            }
                                            maxLength={150}
                                            placeholder={t(
                                                'placeholder.landmark',
                                            )}
                                        />
                                        <InputError message={errors.landmark} />
                                    </div>
                                </div>

                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="is_default"
                                        value="1"
                                        className="accent-brand"
                                        defaultChecked={address?.is_default}
                                    />
                                    {t('address.actions.set_default')}
                                </label>
                            </div>

                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => onOpenChange(false)}
                                >
                                    {t('address.actions.cancel')}
                                </Button>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('address.actions.save')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
