import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import ManagedAccountController from '@/actions/App/Http/Controllers/Admin/ManagedAccountController';
import ChoiceGroup from '@/components/forms/choice-group';
import CountryPicker from '@/components/forms/country-picker';
import FormField from '@/components/forms/form-field';
import PasswordGeneratorField from '@/components/forms/password-generator-field';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import SubmitButton from '@/components/forms/submit-button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { create, index } from '@/routes/admin/accounts';
import type { SelectOption } from '@/types';
import ReasonTextarea from '@/components/forms/reason-textarea';

/**
 * Staff opening a Client/Partner account on someone's behalf.
 *
 * By default the owner sets their own password from an emailed, expiring,
 * single-use link. Where email cannot be relied on, staff may set the first
 * password instead (typed or generated) and hand it over; then no link is
 * sent. The password is never shown back or stored in the clear.
 */
export default function CreateAccount({
    countries,
    default_country,
    dialling_codes,
}: {
    countries: SelectOption[];
    default_country: string;
    dialling_codes: DiallingCode[];
}) {
    const { t } = useTranslation();
    const [country, setCountry] = useState(default_country);
    const [mobileCountry, setMobileCountry] = useState(default_country);
    const [mobile, setMobile] = useState('');
    const [passwordMode, setPasswordMode] = useState<'link' | 'set'>('link');

    return (
        <>
            <Head title={t('managed_accounts.partner.title')} />

            <PageContainer width="narrow">
                <PageHeader title={t('managed_accounts.partner.title')} />

                <SectionCard>
                    <Form
                        {...ManagedAccountController.store.form()}
                        className="grid grid-cols-1 gap-4 sm:grid-cols-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormField
                                    label={t('managed_accounts.fields.name')}
                                    error={errors.name}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="name"
                                            required
                                            placeholder={t(
                                                'placeholder.person',
                                            )}
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t(
                                        'managed_accounts.fields.business_name',
                                    )}
                                    error={errors.business_name}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="business_name"
                                            required
                                            placeholder={t(
                                                'placeholder.business',
                                            )}
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('managed_accounts.fields.email')}
                                    error={errors.email}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            type="email"
                                            name="email"
                                            autoComplete="off"
                                            required
                                            placeholder="email@example.com"
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('managed_accounts.fields.mobile')}
                                    error={errors.mobile}
                                    required
                                >
                                    {(field) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="mobile_country"
                                                value={mobileCountry}
                                            />
                                            <PhoneField
                                                {...field}
                                                name="mobile"
                                                required
                                                codes={dialling_codes}
                                                country={mobileCountry}
                                                number={mobile}
                                                onCountryChange={
                                                    setMobileCountry
                                                }
                                                onNumberChange={setMobile}
                                                hideMessage={
                                                    errors.mobile !== undefined
                                                }
                                            />
                                        </>
                                    )}
                                </FormField>
                                <FormField
                                    label={t('managed_accounts.fields.country')}
                                    error={errors.country}
                                >
                                    {(field) => (
                                        <CountryPicker
                                            {...field}
                                            name="country"
                                            label={t(
                                                'managed_accounts.fields.country',
                                            )}
                                            value={country}
                                            options={countries}
                                            onChange={(value) => {
                                                setCountry(value);
                                                setMobileCountry(value);
                                            }}
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t(
                                        'managed_accounts.fields.referral_code',
                                    )}
                                    error={errors.referral_code}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="referral_code"
                                            autoComplete="off"
                                            placeholder={t(
                                                'auth.register.referral_placeholder',
                                            )}
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('managed_accounts.fields.reason')}
                                    error={errors.reason}
                                    className="sm:col-span-2"
                                    required
                                >
                                    {(field) => (
                                        <ReasonTextarea
                                            context="account_create"
                                            {...field}
                                            name="reason"
                                            required
                                        />
                                    )}
                                </FormField>

                                <div className="space-y-3 sm:col-span-2">
                                    <ChoiceGroup
                                        name="password_mode"
                                        label={t(
                                            'managed_accounts.password_mode.title',
                                        )}
                                        value={passwordMode}
                                        onChange={setPasswordMode}
                                        choices={(['link', 'set'] as const).map(
                                            (option) => ({
                                                value: option,
                                                label: t(
                                                    `managed_accounts.password_mode.${option}`,
                                                ),
                                            }),
                                        )}
                                    />
                                    {passwordMode === 'set' && (
                                        <PasswordGeneratorField
                                            errors={errors}
                                        />
                                    )}
                                </div>

                                <div className="sm:col-span-2">
                                    <SubmitButton processing={processing}>
                                        {passwordMode === 'set'
                                            ? t(
                                                  'managed_accounts.submit_with_password',
                                              )
                                            : t('managed_accounts.submit')}
                                    </SubmitButton>
                                </div>
                            </>
                        )}
                    </Form>
                </SectionCard>
            </PageContainer>
        </>
    );
}

CreateAccount.layout = {
    breadcrumbs: [
        { title: 'nav.partners', href: index() },
        { title: 'nav.add_account', href: create() },
    ],
};
