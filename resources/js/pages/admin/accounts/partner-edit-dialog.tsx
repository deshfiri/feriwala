import { useMemo, useState, type ReactNode } from 'react';
import AccountProfileController from '@/actions/App/Http/Controllers/Admin/AccountProfileController';
import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import DetailsEditDialog, {
    type EditField,
} from '@/components/admin/details-edit-dialog';
import CountryPicker from '@/components/forms/country-picker';
import type { CountryOption } from '@/components/forms/country-list';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import type { DiallingCode } from '@/components/forms/phone-field';
import PhoneFormInput from '@/components/forms/phone-form-input';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { phoneDigits, readPhone } from '@/lib/phone';
import { areas, districts } from '@/routes/locations';

type Option = { value: string; label: string };

/** What the pop-up opens with (D128), from the server's `profile_edit`. */
export type ProfileEdit = {
    onboarding: boolean;
    values: {
        legal_name: string;
        country: string;
        date_of_birth: string | null;
        gender: string | null;
        email: string;
        mobile: string | null;
        /** Null until identity documents were sent. */
        issuing_country: string | null;
        business_name: string;
        business_mobile: string | null;
        business_email: string | null;
        business_address: {
            detailed_address: string;
            postcode: string | null;
            location: AddressPlace;
        } | null;
        domain_name: string;
        domain_extension: string;
    };
    email_verified: boolean;
    mobile_verified: boolean;
    can_verify_email: boolean;
    can_verify_mobile: boolean;
    countries: CountryOption[];
    issuing_countries: Option[];
    genders: Option[];
    dialling_codes: DiallingCode[];
    extensions: string[];
};

const districtsUrl = districts.url();
const areasUrl = (district: string) => areas.url({ query: { district } });

/**
 * A partner's one "Edit details" pop-up (D128): the old "Edit details" and
 * the application's own edits joined into one, every field filled with what
 * is stored now, saved in one go through the parts' own actions. A fact the
 * partner was never asked (a date of birth, a gender) is offered only once
 * it is on record. The package and account type keep their own buttons on
 * the page, and the KYC its own page.
 */
export default function PartnerEditDialog({
    accountId,
    edit,
    open,
    onOpenChange,
}: {
    accountId: string;
    edit: ProfileEdit;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const { t } = useTranslation();
    const v = edit.values;
    const [country, setCountry] = useState(v.country);
    const [issuingCountry, setIssuingCountry] = useState(
        v.issuing_country ?? '',
    );
    const [ownMobile, setOwnMobile] = useState(v.business_mobile !== null);
    const [ownEmail, setOwnEmail] = useState(v.business_email !== null);
    const [hasAddress, setHasAddress] = useState(v.business_address !== null);
    const [verifyMobile, setVerifyMobile] = useState(false);
    const [verifyEmail, setVerifyEmail] = useState(false);
    const [areaPicked, setAreaPicked] = useState(false);
    const f = (key: string) => t(`account.profile_edit.fields.${key}`);

    const reset = () => {
        setCountry(v.country);
        setIssuingCountry(v.issuing_country ?? '');
        setOwnMobile(v.business_mobile !== null);
        setOwnEmail(v.business_email !== null);
        setHasAddress(v.business_address !== null);
        setVerifyMobile(false);
        setVerifyEmail(false);
        setAreaPicked(false);
    };

    // What each part watches; only the parts that changed are sent.
    const fields: EditField[] = useMemo(
        () => [
            { key: 'legal_name', section: 'personal' },
            { key: 'date_of_birth', section: 'personal' },
            { key: 'gender', section: 'personal' },
            { key: 'country', section: 'personal' },
            { key: 'issuing_country', section: 'identity' },
            {
                key: 'mobile',
                section: 'contact',
                read: (values) =>
                    `${values.mobile_country ?? ''} ${phoneDigits(values.mobile ?? '')}`,
            },
            { key: 'verify_mobile', section: 'contact' },
            { key: 'email', section: 'contact' },
            { key: 'verify_email', section: 'contact' },
            { key: 'business_name', section: 'business' },
            {
                key: 'business_mobile',
                section: 'business',
                read: (values) =>
                    values.use_personal_mobile === '1'
                        ? 'personal'
                        : `${values.business_mobile_country ?? ''} ${phoneDigits(values.business_mobile ?? '')}`,
            },
            {
                key: 'business_email',
                section: 'business',
                read: (values) =>
                    values.use_personal_email === '1'
                        ? 'personal'
                        : (values.business_email ?? ''),
            },
            {
                key: 'business_address',
                section: 'business',
                touched: areaPicked,
                read: (values) =>
                    values.has_address === '1'
                        ? (values.detailed_address ?? '')
                        : '',
            },
            {
                key: 'domain',
                section: 'domain',
                read: (values) =>
                    values.domain_name
                        ? `${values.domain_name}${values.domain_extension ?? ''}`
                        : '',
            },
        ],
        [areaPicked],
    );

    const sections = [
        { key: 'personal', label: t('account.profile_edit.steps.personal') },
        { key: 'contact', label: t('account.profile_edit.steps.contact') },
        { key: 'business', label: t('account.profile_edit.steps.business') },
        ...(edit.onboarding ? [{ key: 'domain', label: f('domain') }] : []),
    ];

    const signInMobile = readPhone(v.mobile)?.shown ?? v.mobile ?? '';

    const content = (
        section: string,
        errors: Record<string, string | undefined>,
    ): ReactNode => {
        switch (section) {
            case 'personal':
                return (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label={f('legal_name')}
                            error={errors.legal_name}
                            required
                            className="sm:col-span-2"
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    name="legal_name"
                                    defaultValue={v.legal_name}
                                />
                            )}
                        </FormField>
                        <FormField
                            label={f('country')}
                            error={errors.country}
                            required
                        >
                            {(field) => (
                                <CountryPicker
                                    {...field}
                                    name="country"
                                    label={f('country')}
                                    value={country}
                                    options={edit.countries}
                                    onChange={setCountry}
                                />
                            )}
                        </FormField>
                        {/* Only once documents were sent (D120). */}
                        {v.issuing_country !== null && (
                            <FormField
                                label={f('issuing_country')}
                                error={errors.issuing_country}
                            >
                                {(field) => (
                                    <CountryPicker
                                        {...field}
                                        name="issuing_country"
                                        label={f('issuing_country')}
                                        value={issuingCountry}
                                        options={edit.issuing_countries}
                                        onChange={setIssuingCountry}
                                    />
                                )}
                            </FormField>
                        )}
                        {/* Never asked while setting up: offered once on record. */}
                        {v.date_of_birth !== null && (
                            <FormField
                                label={f('date_of_birth')}
                                error={errors.date_of_birth}
                            >
                                {(field) => (
                                    <DateField
                                        {...field}
                                        name="date_of_birth"
                                        defaultValue={v.date_of_birth ?? ''}
                                    />
                                )}
                            </FormField>
                        )}
                        {v.gender !== null && (
                            <FormField
                                label={f('gender')}
                                error={errors.gender}
                            >
                                {(field) => (
                                    <NativeSelect
                                        {...field}
                                        name="gender"
                                        defaultValue={v.gender ?? ''}
                                    >
                                        <option value="">
                                            {t('account.edit_details.not_set')}
                                        </option>
                                        {edit.genders.map((option) => (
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
                        )}
                    </div>
                );
            case 'contact':
                return (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-3">
                            <FormField
                                label={f('mobile')}
                                error={errors.mobile ?? errors.mobile_country}
                                required
                            >
                                {(field) => (
                                    <PhoneFormInput
                                        {...field}
                                        name="mobile"
                                        codes={edit.dialling_codes}
                                        defaultValue={v.mobile}
                                        defaultCountry={v.country}
                                        hideMessage={
                                            errors.mobile !== undefined
                                        }
                                    />
                                )}
                            </FormField>
                            {!edit.mobile_verified &&
                                edit.can_verify_mobile && (
                                    <Toggle
                                        id="profile-verify-mobile"
                                        name="verify_mobile"
                                        checked={verifyMobile}
                                        onChange={setVerifyMobile}
                                        label={t(
                                            'activation.edit.verify_without_code',
                                        )}
                                    />
                                )}
                        </div>
                        <div className="space-y-3">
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
                                        defaultValue={v.email}
                                    />
                                )}
                            </FormField>
                            {!edit.email_verified && edit.can_verify_email && (
                                <Toggle
                                    id="profile-verify-email"
                                    name="verify_email"
                                    checked={verifyEmail}
                                    onChange={setVerifyEmail}
                                    label={t(
                                        'activation.edit.verify_without_code',
                                    )}
                                />
                            )}
                        </div>
                    </div>
                );
            case 'business':
                return (
                    <div className="space-y-4">
                        <FormField
                            label={f('business_name')}
                            error={errors.business_name}
                            required
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    name="business_name"
                                    defaultValue={v.business_name}
                                />
                            )}
                        </FormField>
                        {/* The business's own contacts and address are the
                            application's: changed while it is being set up. */}
                        {edit.onboarding && (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-3">
                                        <Toggle
                                            id="profile-own-mobile"
                                            checked={!ownMobile}
                                            onChange={(same) =>
                                                setOwnMobile(!same)
                                            }
                                            label={t(
                                                'activation.edit.use_owner_mobile',
                                                { mobile: signInMobile },
                                            )}
                                        />
                                        <input
                                            type="hidden"
                                            name="use_personal_mobile"
                                            value={ownMobile ? '0' : '1'}
                                        />
                                        <div hidden={!ownMobile}>
                                            <FormField
                                                label={f('business_mobile')}
                                                error={
                                                    errors.business_mobile ??
                                                    errors.business_mobile_country
                                                }
                                            >
                                                {(field) => (
                                                    <PhoneFormInput
                                                        {...field}
                                                        name="business_mobile"
                                                        codes={
                                                            edit.dialling_codes
                                                        }
                                                        defaultValue={
                                                            v.business_mobile
                                                        }
                                                        defaultCountry={
                                                            v.country
                                                        }
                                                        hideMessage={
                                                            errors.business_mobile !==
                                                            undefined
                                                        }
                                                    />
                                                )}
                                            </FormField>
                                        </div>
                                    </div>
                                    <div className="space-y-3">
                                        <Toggle
                                            id="profile-own-email"
                                            checked={!ownEmail}
                                            onChange={(same) =>
                                                setOwnEmail(!same)
                                            }
                                            label={t(
                                                'activation.edit.use_owner_email',
                                                { email: v.email },
                                            )}
                                        />
                                        <input
                                            type="hidden"
                                            name="use_personal_email"
                                            value={ownEmail ? '0' : '1'}
                                        />
                                        <div hidden={!ownEmail}>
                                            <FormField
                                                label={f('business_email')}
                                                error={errors.business_email}
                                            >
                                                {(field) => (
                                                    <Input
                                                        {...field}
                                                        type="email"
                                                        name="business_email"
                                                        defaultValue={
                                                            v.business_email ??
                                                            ''
                                                        }
                                                    />
                                                )}
                                            </FormField>
                                        </div>
                                    </div>
                                </div>
                                <div className="space-y-4">
                                    {/* An address on record stays: it can
                                        be changed, not taken away. */}
                                    {v.business_address === null && (
                                        <Toggle
                                            id="profile-has-address"
                                            checked={hasAddress}
                                            onChange={setHasAddress}
                                            label={t(
                                                'activation.edit.add_address',
                                            )}
                                        />
                                    )}
                                    <input
                                        type="hidden"
                                        name="has_address"
                                        value={hasAddress ? '1' : '0'}
                                    />
                                    <div
                                        hidden={!hasAddress}
                                        className="space-y-4"
                                    >
                                        <AreaPicker
                                            idPrefix="profile-business"
                                            initial={
                                                v.business_address?.location
                                            }
                                            districtsUrl={districtsUrl}
                                            areasUrl={areasUrl}
                                            error={errors.area_id}
                                            postcode={
                                                v.business_address?.postcode
                                            }
                                            postcodeName="postcode"
                                            postcodeError={errors.postcode}
                                            onPick={() => setAreaPicked(true)}
                                        />
                                        <FormField
                                            label={f('detailed_address')}
                                            error={errors.detailed_address}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="detailed_address"
                                                    defaultValue={
                                                        v.business_address
                                                            ?.detailed_address ??
                                                        ''
                                                    }
                                                />
                                            )}
                                        </FormField>
                                    </div>
                                </div>
                            </>
                        )}
                    </div>
                );
            case 'domain':
                return (
                    <div className="grid grid-cols-[1fr_auto] items-start gap-2">
                        <FormField
                            label={f('domain')}
                            error={errors.domain_name}
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    name="domain_name"
                                    className="font-mono"
                                    defaultValue={v.domain_name}
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('activation.edit.extension')}
                            error={errors.domain_extension}
                        >
                            {(field) => (
                                <NativeSelect
                                    {...field}
                                    name="domain_extension"
                                    className="font-mono"
                                    defaultValue={v.domain_extension}
                                >
                                    {edit.extensions.map((extension) => (
                                        <option
                                            key={extension}
                                            value={extension}
                                        >
                                            {extension}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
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
                    reset();
                }

                onOpenChange(next);
            }}
            title={t('account.profile_edit.title')}
            description={t('account.profile_edit.description')}
            form={AccountProfileController.update.form(accountId)}
            sections={sections}
            fields={fields}
            reasonContext="account_details"
            transform={(values, changed) => ({
                ...values,
                sections: changed,
            })}
        >
            {content}
        </DetailsEditDialog>
    );
}

function Toggle({
    id,
    name,
    checked,
    onChange,
    label,
}: {
    id: string;
    name?: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
}) {
    return (
        <div className="flex items-start gap-2">
            <Checkbox
                id={id}
                checked={checked}
                onCheckedChange={(value) => onChange(value === true)}
            />
            <Label htmlFor={id} className="text-sm leading-snug font-normal">
                {label}
            </Label>
            {name && (
                <input type="hidden" name={name} value={checked ? '1' : '0'} />
            )}
        </div>
    );
}
