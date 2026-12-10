import { useState } from 'react';
import CountryPicker from '@/components/forms/country-picker';
import FormField from '@/components/forms/form-field';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import TextArea from '@/components/forms/text-area';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import type { SelectOption } from '@/types';

export type SupplierProfileValues = Partial<Record<string, string | null>>;

export type SupplierFormOptions = {
    dialling_codes: DiallingCode[];
    countries: SelectOption[];
    business_types: SelectOption[];
};

type Errors = Partial<Record<string, string>>;

const selectClass =
    'border-input bg-background h-9 w-full rounded-md border px-2 text-sm';

/**
 * A Supplier's personal and business details, for staff creating an account,
 * editing one, or keeping a draft. Phone numbers use the one phone field every
 * Banij form uses: a country, then the number, checked as it is typed and again
 * on the server.
 */
export default function SupplierProfileFields({
    options,
    values = {},
    errors,
    editing = false,
    draft = false,
    onTargetingChange,
}: {
    options: SupplierFormOptions;
    values?: SupplierProfileValues;
    errors: Errors;
    /** Editing an account: the sign-in email cannot change. */
    editing?: boolean;
    /** A draft may be saved with anything missing. */
    draft?: boolean;
    /** Told when the business type or country changes: what picks the KYC. */
    onTargetingChange?: (targeting: {
        business_type: string;
        country_code: string;
    }) => void;
}) {
    const { t } = useTranslation();
    const required = !draft;
    const [country, setCountry] = useState(values.country_code ?? 'BD');
    const [businessType, setBusinessType] = useState(
        values.business_type ?? '',
    );

    return (
        <div className="space-y-6">
            <fieldset className="grid gap-4 sm:grid-cols-2">
                <legend className="mb-2 text-sm font-semibold">
                    {t('supplier.onboarding.sections.personal')}
                </legend>
                <TextInput
                    name="contact_person_name"
                    label={t('supplier.onboarding.fields.full_name')}
                    values={values}
                    errors={errors}
                    required={required}
                />
                <FormField
                    label={t('supplier.onboarding.fields.email')}
                    error={errors.email}
                    description={
                        editing
                            ? t('supplier.onboarding.fields.email_locked')
                            : undefined
                    }
                    required={required && !editing}
                >
                    {(field) => (
                        <Input
                            {...field}
                            type="email"
                            name="email"
                            autoComplete="off"
                            defaultValue={values.email ?? ''}
                            disabled={editing}
                            required={required && !editing}
                        />
                    )}
                </FormField>
                <Phone
                    name="mobile"
                    label={t('supplier.onboarding.fields.mobile')}
                    values={values}
                    errors={errors}
                    codes={options.dialling_codes}
                    required={required}
                    fallbackCountry={country}
                />
                <Phone
                    name="alternative_mobile"
                    label={t('supplier.onboarding.fields.alternative_mobile')}
                    values={values}
                    errors={errors}
                    codes={options.dialling_codes}
                    fallbackCountry={country}
                />
                <FormField
                    label={t(
                        'supplier.onboarding.fields.identity_document_type',
                    )}
                    error={errors.identity_document_type}
                >
                    {(field) => (
                        <select
                            {...field}
                            name="identity_document_type"
                            defaultValue={values.identity_document_type ?? ''}
                            className={selectClass}
                        >
                            <option value="">—</option>
                            <option value="national_id">
                                {t('supplier.onboarding.identity.national_id')}
                            </option>
                            <option value="passport">
                                {t('supplier.onboarding.identity.passport')}
                            </option>
                        </select>
                    )}
                </FormField>
                <FormField
                    label={t(
                        'supplier.onboarding.fields.identity_document_number',
                    )}
                    error={errors.identity_document_number}
                    description={
                        editing
                            ? t('supplier.onboarding.fields.identity_kept')
                            : undefined
                    }
                >
                    {(field) => (
                        <Input
                            {...field}
                            name="identity_document_number"
                            autoComplete="off"
                            defaultValue={
                                editing
                                    ? ''
                                    : (values.identity_document_number ?? '')
                            }
                        />
                    )}
                </FormField>
                <TextAreaInput
                    name="personal_address"
                    label={t('supplier.onboarding.fields.personal_address')}
                    values={values}
                    errors={errors}
                />
            </fieldset>

            <fieldset className="grid gap-4 sm:grid-cols-2">
                <legend className="mb-2 text-sm font-semibold">
                    {t('supplier.onboarding.sections.business')}
                </legend>
                <TextInput
                    name="business_name"
                    label={t('supplier.onboarding.fields.business_name')}
                    values={values}
                    errors={errors}
                    required={required}
                />
                <FormField
                    label={t('supplier.onboarding.fields.business_type')}
                    error={errors.business_type}
                    required={required}
                >
                    {(field) => (
                        <select
                            {...field}
                            name="business_type"
                            value={businessType}
                            onChange={(event) => {
                                setBusinessType(event.target.value);
                                onTargetingChange?.({
                                    business_type: event.target.value,
                                    country_code: country,
                                });
                            }}
                            required={required}
                            className={selectClass}
                        >
                            <option value="">—</option>
                            {options.business_types.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    )}
                </FormField>
                <FormField
                    label={t('supplier.onboarding.fields.country')}
                    error={errors.country_code}
                    required={required}
                >
                    {(field) => (
                        <CountryPicker
                            {...field}
                            name="country_code"
                            label={t('supplier.onboarding.fields.country')}
                            value={country}
                            options={options.countries}
                            onChange={(value) => {
                                setCountry(value);
                                onTargetingChange?.({
                                    business_type: businessType,
                                    country_code: value,
                                });
                            }}
                        />
                    )}
                </FormField>
                <TextInput
                    name="business_registration_number"
                    label={t(
                        'supplier.onboarding.fields.business_registration_number',
                    )}
                    values={values}
                    errors={errors}
                />
                <TextInput
                    name="trade_licence_number"
                    label={t('supplier.onboarding.fields.trade_licence_number')}
                    values={values}
                    errors={errors}
                />
                <TextInput
                    name="tax_identification_number"
                    label={t(
                        'supplier.onboarding.fields.tax_identification_number',
                    )}
                    values={values}
                    errors={errors}
                />
                <Phone
                    name="business_phone"
                    label={t('supplier.onboarding.fields.business_phone')}
                    values={values}
                    errors={errors}
                    codes={options.dialling_codes}
                    fallbackCountry={country}
                />
                <TextInput
                    name="business_email"
                    type="email"
                    label={t('supplier.onboarding.fields.business_email')}
                    values={values}
                    errors={errors}
                />
                <TextInput
                    name="website_url"
                    label={t('supplier.onboarding.fields.website_url')}
                    values={values}
                    errors={errors}
                    placeholder="https://"
                />
                <TextAreaInput
                    name="business_address"
                    label={t('supplier.onboarding.fields.business_address')}
                    values={values}
                    errors={errors}
                    required={required}
                />
                <TextAreaInput
                    name="warehouse_address"
                    label={t('supplier.onboarding.fields.warehouse_address')}
                    values={values}
                    errors={errors}
                />
                <TextAreaInput
                    name="business_description"
                    label={t('supplier.onboarding.fields.business_description')}
                    values={values}
                    errors={errors}
                    wide
                />
            </fieldset>
        </div>
    );
}

function TextInput({
    name,
    label,
    values,
    errors,
    required = false,
    type = 'text',
    placeholder,
}: {
    name: string;
    label: string;
    values: SupplierProfileValues;
    errors: Errors;
    required?: boolean;
    type?: string;
    placeholder?: string;
}) {
    return (
        <FormField label={label} error={errors[name]} required={required}>
            {(field) => (
                <Input
                    {...field}
                    type={type}
                    name={name}
                    defaultValue={values[name] ?? ''}
                    required={required}
                    placeholder={placeholder}
                />
            )}
        </FormField>
    );
}

function TextAreaInput({
    name,
    label,
    values,
    errors,
    required = false,
    wide = false,
}: {
    name: string;
    label: string;
    values: SupplierProfileValues;
    errors: Errors;
    required?: boolean;
    wide?: boolean;
}) {
    return (
        <FormField
            label={label}
            error={errors[name]}
            required={required}
            className={wide ? 'sm:col-span-2' : undefined}
        >
            {(field) => (
                <TextArea
                    {...field}
                    name={name}
                    rows={wide ? 3 : 2}
                    defaultValue={values[name] ?? ''}
                    required={required}
                />
            )}
        </FormField>
    );
}

function Phone({
    name,
    label,
    values,
    errors,
    codes,
    required = false,
    fallbackCountry,
}: {
    name: string;
    label: string;
    values: SupplierProfileValues;
    errors: Errors;
    codes: DiallingCode[];
    required?: boolean;
    fallbackCountry: string;
}) {
    const [country, setCountry] = useState(
        values[`${name}_country`] ?? fallbackCountry,
    );
    const [number, setNumber] = useState(values[name] ?? '');

    return (
        <FormField label={label} error={errors[name]} required={required}>
            {(field) => (
                <>
                    <input
                        type="hidden"
                        name={`${name}_country`}
                        value={country}
                    />
                    <PhoneField
                        {...field}
                        name={name}
                        required={required}
                        codes={codes}
                        country={country}
                        number={number}
                        onCountryChange={setCountry}
                        onNumberChange={setNumber}
                        hideMessage={errors[name] !== undefined}
                    />
                </>
            )}
        </FormField>
    );
}
