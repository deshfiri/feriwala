import BanijAddressFields, {
    type PlaceForm,
} from '@/components/address-book/banij-address-fields';
import EditCard, {
    EditForm,
    EditFormActions,
    LockedField,
} from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import type { DiallingCode } from '@/components/forms/phone-field';
import PhoneFormInput from '@/components/forms/phone-form-input';
import Textarea from '@/components/forms/textarea';
import type { StatusTone } from '@/lib/status';
import StatusPill from '@/components/status-pill';
import VerifiedValue from '@/components/verified-value';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import VendorSettingsFrame from '@/layouts/settings/vendor-settings-frame';
import { areas, districts } from '@/routes/supplier/locations';
import { update } from '@/routes/supplier/profile';

const districtsUrl = districts.url();
// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

type VendorProfile = {
    reference: string;
    business_name: string;
    contact_person_name: string;
    business_address: string;
    warehouse_address: string | null;
    personal_address: string | null;
    /** The Banij addresses behind the text ones (D128). */
    places: Record<
        'business_address' | 'warehouse_address' | 'personal_address',
        PlaceForm | null
    >;
    email: string;
    mobile: string;
    alternative_mobile: string | null;
    /** The sign-in ones until the business has its own (D165). */
    business_phone: string;
    business_email: string;
    website_url: string | null;
    business_description: string | null;
    country_code: string;
    trade_licence_number: string | null;
    tax_identification_number: string | null;
    locale: string;
    status: { label: string; tone: StatusTone };
    member_since: string | null;
};

/**
 * The vendor's profile in two cards, as the partner's is: who runs it and how
 * they sign in, then the business and what it is reached on. Each has its own
 * Edit, holding what the vendor keeps up to date (D165).
 */
export default function SupplierProfile({
    profile,
    dialling_codes: codes,
}: {
    profile: VendorProfile;
    dialling_codes: DiallingCode[];
}) {
    const { t, locale } = useTranslation();
    // The same words for the same things as in the partner panel.
    const f = (key: string) =>
        ({
            business_phone: t('common.settings.profile.business.mobile'),
            business_email: t('common.settings.profile.business.email'),
            personal_address: t('common.settings.profile.home_address'),
        })[key] ?? t(`supplier.onboarding.fields.${key}`);

    /* The Banij address format (D128); an older text address stays until
       replaced. */
    const address = (
        name: keyof VendorProfile['places'],
        errors: Partial<Record<string, string>>,
        required = false,
    ) => (
        <BanijAddressFields
            name={name}
            label={f(name)}
            initial={profile.places[name]}
            oldText={profile[name]}
            errors={errors}
            required={required}
            districtsUrl={districtsUrl}
            areasUrl={areasUrl}
        />
    );

    const phone = (
        name: 'alternative_mobile' | 'business_phone',
        errors: Partial<Record<string, string>>,
    ) => (
        <FormField label={f(name)} error={errors[name]}>
            {(field) => (
                <PhoneFormInput
                    {...field}
                    name={name}
                    codes={codes}
                    defaultValue={profile[name]}
                    defaultCountry={profile.country_code}
                    hideMessage={errors[name] !== undefined}
                />
            )}
        </FormField>
    );

    // What only Banij changes: read on the cards, greyed in their forms.
    const signIn = [
        {
            label: t('supplier.fields.email'),
            value: <VerifiedValue value={profile.email} />,
        },
        {
            label: t('supplier.fields.mobile'),
            value: <VerifiedValue value={profile.mobile} />,
        },
    ];
    const since = {
        label: t('common.settings.profile.figures.member_since'),
        value: profile.member_since
            ? new Date(profile.member_since).toLocaleDateString(locale, {
                  month: 'long',
                  year: 'numeric',
              })
            : null,
    };
    const facts = [
        {
            label: t('supplier.fields.business_name'),
            value: profile.business_name,
        },
        {
            label: t('supplier.admin.suppliers.reference'),
            value: profile.reference,
        },
        {
            label: t('supplier.fields.trade_licence_number'),
            value: profile.trade_licence_number,
        },
        {
            label: t('supplier.fields.tax_identification_number'),
            value: profile.tax_identification_number,
        },
    ];

    const locked = (items: { label: string; value: ReactNode }[]) =>
        items.map((item) => (
            <LockedField key={item.label} label={item.label}>
                {item.value}
            </LockedField>
        ));

    return (
        <>
            <Head title={t('supplier.profile.title')} />

            <VendorSettingsFrame>
                <h1 className="sr-only">{t('supplier.profile.title')}</h1>

                <EditCard
                    title={t('supplier.profile.personal_title')}
                    summary={[
                        {
                            label: t('supplier.fields.contact_person_name'),
                            value: profile.contact_person_name,
                        },
                        {
                            label: t('supplier.fields.language'),
                            value: profile.locale === 'bn' ? 'বাংলা' : 'English',
                        },
                        ...signIn,
                        {
                            label: f('alternative_mobile'),
                            value: profile.alternative_mobile,
                        },
                        since,
                        {
                            label: f('personal_address'),
                            value: profile.personal_address,
                            wide: true,
                        },
                    ]}
                >
                    <EditForm
                        {...update.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <FormField
                                        label={t(
                                            'supplier.fields.contact_person_name',
                                        )}
                                        error={errors.contact_person_name}
                                        required
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="contact_person_name"
                                                defaultValue={
                                                    profile.contact_person_name
                                                }
                                                required
                                                placeholder={t(
                                                    'placeholder.person',
                                                )}
                                            />
                                        )}
                                    </FormField>
                                    <FormField
                                        label={t('supplier.fields.language')}
                                        error={errors.locale}
                                        required
                                    >
                                        {(field) => (
                                            <NativeSelect
                                                {...field}
                                                name="locale"
                                                defaultValue={profile.locale}
                                            >
                                                <option value="en">
                                                    English
                                                </option>
                                                <option value="bn">বাংলা</option>
                                            </NativeSelect>
                                        )}
                                    </FormField>
                                    {locked(signIn)}
                                    {phone('alternative_mobile', errors)}
                                    {locked([since])}
                                </div>
                                {address('personal_address', errors)}
                                <EditFormActions
                                    processing={processing}
                                    saveLabel={t('supplier.profile.save')}
                                />
                            </>
                        )}
                    </EditForm>
                </EditCard>

                <EditCard
                    title={t('supplier.profile.details_title')}
                    badge={
                        <StatusPill
                            tone={profile.status.tone}
                            label={profile.status.label}
                        />
                    }
                    summary={[
                        ...facts,
                        {
                            label: f('business_phone'),
                            value: profile.business_phone,
                        },
                        {
                            label: f('business_email'),
                            value: profile.business_email,
                        },
                        {
                            label: f('website_url'),
                            value: profile.website_url,
                            wide: true,
                        },
                        {
                            label: f('business_description'),
                            value: profile.business_description,
                            wide: true,
                        },
                        {
                            label: f('business_address'),
                            value: profile.business_address,
                            wide: true,
                        },
                        {
                            label: f('warehouse_address'),
                            value: profile.warehouse_address,
                            wide: true,
                        },
                    ]}
                >
                    <EditForm
                        {...update.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    {locked(facts)}
                                    {phone('business_phone', errors)}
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
                                                    profile.business_email
                                                }
                                                placeholder="email@example.com"
                                            />
                                        )}
                                    </FormField>
                                </div>
                                <FormField
                                    label={f('website_url')}
                                    error={errors.website_url}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="website_url"
                                            defaultValue={
                                                profile.website_url ?? ''
                                            }
                                            placeholder="https://"
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={f('business_description')}
                                    error={errors.business_description}
                                >
                                    {(field) => (
                                        <Textarea
                                            {...field}
                                            name="business_description"
                                            rows={3}
                                            defaultValue={
                                                profile.business_description ??
                                                ''
                                            }
                                            placeholder={t(
                                                'placeholder.business_about',
                                            )}
                                        />
                                    )}
                                </FormField>
                                {address('business_address', errors, true)}
                                {address('warehouse_address', errors)}
                                <EditFormActions
                                    processing={processing}
                                    saveLabel={t('supplier.profile.save')}
                                />
                            </>
                        )}
                    </EditForm>
                </EditCard>
            </VendorSettingsFrame>
        </>
    );
}
