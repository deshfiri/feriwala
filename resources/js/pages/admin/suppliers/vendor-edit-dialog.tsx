import { useMemo, useState, type ReactNode } from 'react';
import BanijAddressFields, {
    type PlaceForm,
} from '@/components/address-book/banij-address-fields';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import DetailsEditDialog, {
    type EditField,
} from '@/components/admin/details-edit-dialog';
import CountryPicker from '@/components/forms/country-picker';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import IdDocumentFields, {
    kycInput,
    type KycFill,
} from '@/components/kyc/id-document-fields';
import type { KycFacts } from '@/components/kyc/submitted-kyc';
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
 * its checks and its audit entry stay exactly as they were. A changed
 * sign-in email or mobile is verified again (D163); identity documents stay in
 * the KYC section.
 */
export type VendorEditPart = 'personal' | 'business';

/** The pop-up's parts each card opens (D130). */
const PART_SECTIONS: Record<VendorEditPart, string[]> = {
    personal: ['personal'],
    business: ['business', 'registration', 'addresses'],
};

export default function VendorEditDialog({
    supplierId,
    values,
    canEditEmail,
    options,
    places = null,
    part,
    kycFill = null,
    facts = null,
    open,
    onOpenChange,
}: {
    supplierId: string;
    /** Which card's details it edits: each card has its own Edit (D130). */
    part: VendorEditPart;
    values: SupplierProfileValues;
    /** Whether this viewer may change the sign-in email. */
    canEditEmail: boolean;
    options: SupplierFormOptions;
    /** The Banij addresses behind the business and warehouse text (D128). */
    places?: Record<string, PlaceForm | null> | null;
    /** Which KYC numbers may be filled in here, and whether the round is open (D133). */
    kycFill?: KycFill | null;
    /** What the KYC round holds now, shown in its fields (D133). */
    facts?: KycFacts | null;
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
    // What the business is reached on: the sign-in ones until it has its own,
    // as the server keeps it (D165).
    const contacts = {
        ...values,
        business_phone: values.business_phone ?? values.mobile,
        business_email: values.business_email ?? values.email,
    };

    // A KYC answer, filled in here: into their KYC while it is open (D133),
    // kept as typed in by staff otherwise (D134). What is on record now shows
    // as the hint, and typing replaces it; left empty, it stays.
    const kyc = kycFill ?? { open: false, fields: [] };
    const kycState = (key: string, now?: string | null) =>
        kycInput(
            kyc,
            key,
            now,
            t('account.profile_edit.kyc.given'),
            t('placeholder.as_on_document'),
        );
    const kycNumber = (
        key: 'bin_number',
        label: string,
        errors: Record<string, string | undefined>,
    ) => (
        <FormField
            label={facts?.[key]?.label ?? label}
            error={errors[`kyc.${key}`]}
        >
            {(field) => (
                <Input
                    {...field}
                    name={`kyc[${key}]`}
                    placeholder={
                        kycState(key, facts?.[key]?.preview).placeholder
                    }
                    disabled={kycState(key).disabled}
                    autoComplete="off"
                />
            )}
        </FormField>
    );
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
                    { key: 'email', section: 'personal' },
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
                    {
                        key: 'personal_address',
                        section: 'personal',
                        touched: picked.personal_address,
                        read: (form) => detailedOf(form, 'personal_address'),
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
                ] satisfies EditField[] as EditField[]
            )
                .concat([
                    {
                        key: 'kyc',
                        section:
                            part === 'personal' ? 'personal' : 'registration',
                    },
                ])
                .filter((field) => PART_SECTIONS[part].includes(field.section)),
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
                            placeholder={t('placeholder.legal_name')}
                        />
                        <FormField
                            label={f('email')}
                            error={errors.email}
                            required
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    type="email"
                                    name="email"
                                    defaultValue={values.email ?? ''}
                                    disabled={!canEditEmail}
                                    placeholder="email@example.com"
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
                        {/* Given with the identity document: into their KYC (D133). */}
                        <FormField
                            label={t(
                                'account.profile_edit.facts.date_of_birth',
                            )}
                            error={errors['kyc.date_of_birth']}
                        >
                            {(field) => (
                                <DateField
                                    {...field}
                                    name="kyc[date_of_birth]"
                                    disabled={
                                        kycState('date_of_birth').disabled
                                    }
                                />
                            )}
                        </FormField>
                        <IdDocumentFields
                            kyc={kyc}
                            facts={facts}
                            errors={errors}
                        />
                        {/* Their home, in the Banij format, as a partner's is (D133). */}
                        <div className="sm:col-span-2">
                            <BanijAddressFields
                                name="personal_address"
                                label={t('account.profile_edit.facts.address')}
                                initial={places?.personal_address ?? null}
                                oldText={values.personal_address ?? null}
                                errors={errors}
                                onPick={() =>
                                    setPicked((was) => ({
                                        ...was,
                                        personal_address: true,
                                    }))
                                }
                            />
                        </div>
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
                            placeholder={t('placeholder.business')}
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
                                    <option value="">
                                        {t('common.actions.select')}
                                    </option>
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
                            values={contacts}
                            errors={errors}
                            codes={options.dialling_codes}
                            fallbackCountry={country}
                        />
                        <TextInput
                            name="business_email"
                            type="email"
                            label={f('business_email')}
                            values={contacts}
                            errors={errors}
                            placeholder="email@example.com"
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
                            placeholder={t('placeholder.business_about')}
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
                            placeholder={t('placeholder.as_on_document')}
                        />
                        <TextInput
                            name="trade_licence_number"
                            label={f('trade_licence_number')}
                            values={values}
                            errors={errors}
                            placeholder={t('placeholder.as_on_document')}
                        />
                        <TextInput
                            name="tax_identification_number"
                            label={f('tax_identification_number')}
                            values={values}
                            errors={errors}
                            placeholder={t('placeholder.as_on_document')}
                        />
                        {kycNumber(
                            'bin_number',
                            t('account.profile_edit.facts.bin'),
                            errors,
                        )}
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
            form={ManagedSupplierController.updateDetails.form(supplierId)}
            sections={sections}
            fields={fields}
            reasonContext="account_details"
        >
            {content}
        </DetailsEditDialog>
    );
}
