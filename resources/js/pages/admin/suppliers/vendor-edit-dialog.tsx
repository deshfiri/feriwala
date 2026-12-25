import { useMemo, useState, type ReactNode } from 'react';
import BanijAddressFields, {
    type PlaceForm,
} from '@/components/address-book/banij-address-fields';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import DetailsEditDialog, {
    type EditField,
} from '@/components/admin/details-edit-dialog';
import CountryPicker from '@/components/forms/country-picker';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import {
    Phone,
    TextAreaInput,
    TextInput,
    type SupplierFormOptions,
    type SupplierProfileValues,
} from '@/components/suppliers/supplier-profile-fields';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { phoneDigits } from '@/lib/phone';

/** The detailed address a Banij address block holds, however it was read. */
const detailedOf = (form: Record<string, string>, name: string): string => {
    const flat = form[`${name}_place[detailed_address]`];

    if (flat !== undefined) {
        return flat;
    }

    try {
        const nested = JSON.parse(form[`${name}_place`] ?? '{}') as {
            detailed_address?: string;
        };

        return nested.detailed_address ?? '';
    } catch {
        return '';
    }
};

/**
 * A vendor's one "Edit details" pop-up (D128): the same pop-up as a
 * partner's, in the vendor's own sections, every field filled with what is
 * stored now. Saved through the vendor profile edit the page always used, so
 * its checks and its audit entry stay exactly as they were. The sign-in email
 * is shown, never changed; identity documents stay in the KYC section.
 */
export type VendorEditPart = 'personal' | 'business';

/** The pop-up's parts each card opens (D129). */
const PART_SECTIONS: Record<VendorEditPart, string[]> = {
    personal: ['personal'],
    business: ['business', 'registration', 'addresses'],
};

export default function VendorEditDialog({
    supplierId,
    values,
    options,
    places = null,
    part,
    open,
    onOpenChange,
}: {
    supplierId: string;
    /** Which card's details it edits: each card has its own Edit (D129). */
    part: VendorEditPart;
    values: SupplierProfileValues;
    options: SupplierFormOptions;
    /** The Banij addresses behind the business and warehouse text (D128). */
    places?: Record<string, PlaceForm | null> | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();
    const [country, setCountry] = useState(values.country_code ?? 'BD');
    const [businessType, setBusinessType] = useState(
        values.business_type ?? '',
    );
    const [picked, setPicked] = useState<Record<string, boolean>>({});
    const f = (key: string) => t(`supplier.onboarding.fields.${key}`);
    const phone =
        (name: string): EditField['read'] =>
        (form) =>
            phoneDigits(form[name] ?? '') === ''
                ? ''
                : `${form[`${name}_country`] ?? ''} ${phoneDigits(form[name] ?? '')}`;

    const fields: EditField[] = useMemo(
        () =>
            (
                [
                    { key: 'contact_person_name', section: 'personal' },
                    {
                        key: 'mobile',
                        section: 'personal',
                        read: phone('mobile'),
                    },
                    {
                        key: 'alternative_mobile',
                        section: 'personal',
                        read: phone('alternative_mobile'),
                    },
                    { key: 'business_name', section: 'business' },
                    { key: 'business_type', section: 'business' },
                    { key: 'country_code', section: 'personal' },
                    {
                        key: 'business_phone',
                        section: 'business',
                        read: phone('business_phone'),
                    },
                    { key: 'business_email', section: 'business' },
                    { key: 'website_url', section: 'business' },
                    { key: 'business_description', section: 'business' },
                    {
                        key: 'business_registration_number',
                        section: 'registration',
                    },
                    { key: 'trade_licence_number', section: 'registration' },
                    {
                        key: 'tax_identification_number',
                        section: 'registration',
                    },
                    {
                        key: 'business_address',
                        section: 'addresses',
                        touched: picked.business_address,
                        read: (form) => detailedOf(form, 'business_address'),
                    },
                    {
                        key: 'warehouse_address',
                        section: 'addresses',
                        touched: picked.warehouse_address,
                        read: (form) => detailedOf(form, 'warehouse_address'),
                    },
                ] satisfies EditField[]
            ).filter((field) => PART_SECTIONS[part].includes(field.section)),
        [picked, part],
    );

    const sections = [
        { key: 'personal', label: t('account.profile_edit.steps.personal') },
        { key: 'business', label: t('account.profile_edit.steps.business') },
        {
            key: 'registration',
            label: t('account.profile_edit.steps.registration'),
        },
        { key: 'addresses', label: t('account.profile_edit.steps.addresses') },
    ].filter((section) => PART_SECTIONS[part].includes(section.key));

    const content = (
        section: string,
        errors: Record<string, string | undefined>,
    ): ReactNode => {
        switch (section) {
            case 'personal':
                return (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <TextInput
                            name="contact_person_name"
                            label={f('full_name')}
                            values={values}
                            errors={errors}
                            required
                        />
                        {/* The lock is said under the box, so this row's
                            boxes line up with the full name's. */}
                        <FormField
                            label={f('email')}
                            hint={t('account.profile_edit.email_locked')}
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    type="email"
                                    defaultValue={values.email ?? ''}
                                    disabled
                                />
                            )}
                        </FormField>
                        <Phone
                            name="mobile"
                            label={f('mobile')}
                            values={values}
                            errors={errors}
                            codes={options.dialling_codes}
                            required
                            fallbackCountry={country}
                        />
                        <Phone
                            name="alternative_mobile"
                            label={f('alternative_mobile')}
                            values={values}
                            errors={errors}
                            codes={options.dialling_codes}
                            fallbackCountry={country}
                        />
                        <FormField
                            label={f('country')}
                            error={errors.country_code}
                            required
                        >
                            {(field) => (
                                <CountryPicker
                                    {...field}
                                    name="country_code"
                                    label={f('country')}
                                    value={country}
                                    options={options.countries}
                                    onChange={setCountry}
                                />
                            )}
                        </FormField>
                    </div>
                );
            case 'business':
                return (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <TextInput
                            name="business_name"
                            label={f('business_name')}
                            values={values}
                            errors={errors}
                            required
                        />
                        <FormField
                            label={f('business_type')}
                            error={errors.business_type}
                            required
                        >
                            {(field) => (
                                <NativeSelect
                                    {...field}
                                    name="business_type"
                                    value={businessType}
                                    onChange={(event) =>
                                        setBusinessType(event.target.value)
                                    }
                                >
                                    <option value="">—</option>
                                    {options.business_types.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
                        <Phone
                            name="business_phone"
                            label={f('business_phone')}
                            values={values}
                            errors={errors}
                            codes={options.dialling_codes}
                            fallbackCountry={country}
                        />
                        <TextInput
                            name="business_email"
                            type="email"
                            label={f('business_email')}
                            values={values}
                            errors={errors}
                        />
                        <TextInput
                            name="website_url"
                            label={f('website_url')}
                            values={values}
                            errors={errors}
                            placeholder="https://"
                        />
                        <TextAreaInput
                            name="business_description"
                            label={f('business_description')}
                            values={values}
                            errors={errors}
                            wide
                        />
                    </div>
                );
            case 'registration':
                return (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <TextInput
                            name="business_registration_number"
                            label={f('business_registration_number')}
                            values={values}
                            errors={errors}
                        />
                        <TextInput
                            name="trade_licence_number"
                            label={f('trade_licence_number')}
                            values={values}
                            errors={errors}
                        />
                        <TextInput
                            name="tax_identification_number"
                            label={f('tax_identification_number')}
                            values={values}
                            errors={errors}
                        />
                    </div>
                );
            case 'addresses':
                return (
                    <div className="space-y-6">
                        <BanijAddressFields
                            name="business_address"
                            label={f('business_address')}
                            initial={places?.business_address ?? null}
                            oldText={values.business_address ?? null}
                            errors={errors}
                            onPick={() =>
                                setPicked((was) => ({
                                    ...was,
                                    business_address: true,
                                }))
                            }
                        />
                        <BanijAddressFields
                            name="warehouse_address"
                            label={f('warehouse_address')}
                            initial={places?.warehouse_address ?? null}
                            oldText={values.warehouse_address ?? null}
                            errors={errors}
                            onPick={() =>
                                setPicked((was) => ({
                                    ...was,
                                    warehouse_address: true,
                                }))
                            }
                        />
                    </div>
                );
            default:
                return null;
        }
    };

    return (
        <DetailsEditDialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    setCountry(values.country_code ?? 'BD');
                    setBusinessType(values.business_type ?? '');
                    setPicked({});
                }

                onOpenChange(next);
            }}
            title={t(`account.profile_edit.parts.${part}.title`)}
            description={t(
                `account.profile_edit.parts.${part}.vendor_description`,
            )}
            form={ManagedSupplierController.updateDetails.form(supplierId)}
            sections={sections}
            fields={fields}
            reasonContext="account_details"
        >
            {content}
        </DetailsEditDialog>
    );
}
