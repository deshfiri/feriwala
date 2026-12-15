import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import ManagedAccountController from '@/actions/App/Http/Controllers/Admin/ManagedAccountController';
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
                <PageHeader
                    title={t('managed_accounts.partner.title')}
                    description={t('managed_accounts.partner.description')}
                />

                <SectionCard title={t('managed_accounts.partner.title')}>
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
                                    description={t(
                                        'managed_accounts.fields.referral_help',
                                    )}
                                    error={errors.referral_code}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="referral_code"
                                            autoComplete="off"
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('managed_accounts.fields.reason')}
                                    description={t(
                                        'managed_accounts.fields.reason_help',
                                    )}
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

                                <fieldset className="space-y-3 sm:col-span-2">
                                    <legend className="mb-2 text-sm font-medium">
                                        {t(
                                            'managed_accounts.password_mode.title',
                                        )}
                                    </legend>
                                    <input
                                        type="hidden"
                                        name="password_mode"
                                        value={passwordMode}
                                    />
                                    <div
                                        className="grid grid-cols-1 gap-2 sm:grid-cols-2"
                                        role="radiogroup"
                                        aria-label={t(
                                            'managed_accounts.password_mode.title',
                                        )}
                                    >
                                        {(['link', 'set'] as const).map(
                                            (option) => (
                                                <button
                                                    key={option}
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={
                                                        passwordMode === option
                                                    }
                                                    onClick={() =>
                                                        setPasswordMode(option)
                                                    }
                                                    data-test={`password-mode-${option}`}
                                                    className={`rounded-lg border p-3 text-left text-sm transition ${
                                                        passwordMode === option
                                                            ? 'border-brand bg-brand/5 ring-brand/30 ring-2'
                                                            : 'hover:bg-muted/50'
                                                    }`}
                                                >
                                                    <span className="font-medium">
                                                        {t(
                                                            `managed_accounts.password_mode.${option}`,
                                                        )}
                                                    </span>
                                                    <span className="text-muted-foreground mt-1 block text-xs">
                                                        {t(
                                                            `managed_accounts.password_mode.${option}_help`,
                                                        )}
                                                    </span>
                                                </button>
                                            ),
                                        )}
                                    </div>
                                    {passwordMode === 'set' && (
                                        <PasswordGeneratorField
                                            errors={errors}
                                        />
                                    )}
                                </fieldset>

                                <p className="text-muted-foreground text-sm sm:col-span-2">
                                    {t('managed_accounts.notice')}
                                </p>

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
