import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import CountryPicker from '@/components/forms/country-picker';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import StaffInvitationAlert from '@/components/staff-invitation-alert';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { login } from '@/routes';
import { store } from '@/routes/register';
import type { StaffInvitationContext } from '@/components/staff-invitation-alert';

type Option = { value: string; label: string };

type Props = {
    passwordRules: string;
    staffInvitation?: StaffInvitationContext | null;
    countries: Option[];
    defaultCountry: string;
    genders: Option[];
    diallingCodes: DiallingCode[];
    referralCode?: string | null;
};

/**
 * Opening a Banij account (§5.1 step one, §5.2).
 *
 * The form asks for exactly what `CreateNewUser` requires and nothing more.
 * It had drifted to four fields while the validator wanted seven, which meant
 * every real registration failed on a mobile number the form never collected —
 * so the fields here are not decoration, they are the contract.
 *
 * D39 keeps it to what the specification asks at the door: legal full name as
 * on the ID, country of residence, a mobile from any country (calling code plus
 * number), email, password, and the two acceptances. Date of birth and
 * nationality are asked at the personal-details step, once the package is paid.
 */
export default function Register({
    passwordRules,
    staffInvitation,
    countries,
    defaultCountry,
    diallingCodes,
    referralCode,
}: Props) {
    const { t } = useTranslation();
    const [country, setCountry] = useState(defaultCountry);
    const [mobileCountry, setMobileCountry] = useState(defaultCountry);
    const [mobile, setMobile] = useState('');

    // The country of residence chooses the calling code; the calling code never
    // changes the country: people keep a number from another country.
    const chooseCountry = (value: string) => {
        setCountry(value);

        if (diallingCodes.some((code) => code.value === value)) {
            setMobileCountry(value);
        }
    };

    setLayoutProps({
        title: t('auth.register.layout_title'),
        description: t('auth.register.layout_description'),
        wide: true,
    });

    return (
        <>
            <Head title={t('auth.register.title')} />
            <Form
                {...store.form()}
                resetOnSuccess={['password', 'password_confirmation']}
                disableWhileProcessing
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        {staffInvitation && (
                            <>
                                <StaffInvitationAlert
                                    invitation={staffInvitation}
                                />

                                {/*
                                 * Carried through the form so registering does
                                 * not open a business of their own. Someone
                                 * joining an existing account must not leave
                                 * registration owning the one membership D1
                                 * allows them.
                                 */}
                                <input
                                    type="hidden"
                                    name="invitation"
                                    value={staffInvitation.token}
                                />
                            </>
                        )}

                        {/* Who they are on the left, the password and what they
                            agree to on the right; one column on a phone.
                            `items-start`, or an error in one section stretches
                            the fields of the other. */}
                        <div className="grid grid-cols-1 items-start gap-x-10 gap-y-5 md:grid-cols-2">
                            <div className="grid gap-5">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">
                                        {t('auth.register.name')}
                                    </Label>
                                    <Input
                                        id="name"
                                        type="text"
                                        required
                                        autoFocus
                                        autoComplete="name"
                                        name="name"
                                        placeholder={t(
                                            'auth.register.name_placeholder',
                                        )}
                                    />
                                    <InputError message={errors.name} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="country">
                                        {t('auth.register.country')}
                                    </Label>
                                    {/* From the supported registry, never free
                                    text — a country nobody can resolve is a
                                    scope rule that matches nobody. */}
                                    <CountryPicker
                                        id="country"
                                        name="country"
                                        label={t('auth.register.country')}
                                        value={country}
                                        options={countries}
                                        onChange={chooseCountry}
                                    />
                                    <InputError message={errors.country} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="email">
                                        {t('auth.register.email')}
                                    </Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        required
                                        autoComplete="email"
                                        name="email"
                                        placeholder="email@example.com"
                                    />
                                    <InputError message={errors.email} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="mobile">
                                        {t('auth.register.mobile')}
                                    </Label>
                                    {/* Any country (D39): the code, then the
                                        number without it. */}
                                    <input
                                        type="hidden"
                                        name="mobile_country"
                                        value={mobileCountry}
                                    />
                                    <PhoneField
                                        id="mobile"
                                        name="mobile"
                                        required
                                        codes={diallingCodes}
                                        country={mobileCountry}
                                        number={mobile}
                                        onCountryChange={setMobileCountry}
                                        onNumberChange={setMobile}
                                    />
                                    {/* §5.2 makes this the second identity
                                        factor, and OTP verification depends on
                                        reaching it. */}
                                    <p className="text-muted-foreground text-xs">
                                        {t('auth.register.mobile_hint')}
                                    </p>
                                    <InputError message={errors.mobile} />
                                </div>
                            </div>

                            <div className="grid gap-5">
                                <div className="grid gap-2">
                                    <Label htmlFor="password">
                                        {t('auth.register.password')}
                                    </Label>
                                    <PasswordInput
                                        id="password"
                                        required
                                        autoComplete="new-password"
                                        name="password"
                                        placeholder={t(
                                            'auth.register.password_placeholder',
                                        )}
                                        passwordrules={passwordRules}
                                    />
                                    <InputError message={errors.password} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password_confirmation">
                                        {t(
                                            'auth.register.password_confirmation',
                                        )}
                                    </Label>
                                    <PasswordInput
                                        id="password_confirmation"
                                        required
                                        autoComplete="new-password"
                                        name="password_confirmation"
                                        placeholder={t(
                                            'auth.register.password_confirmation_placeholder',
                                        )}
                                        passwordrules={passwordRules}
                                    />
                                    <InputError
                                        message={errors.password_confirmation}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="referral_code">
                                        {t('auth.register.referral_code')}
                                    </Label>
                                    <Input
                                        id="referral_code"
                                        type="text"
                                        name="referral_code"
                                        defaultValue={referralCode ?? ''}
                                        placeholder={t(
                                            'auth.register.referral_placeholder',
                                        )}
                                    />
                                    {/* A wrong code never blocks registration
                                    (§25.1) — it simply credits nobody. */}
                                    <InputError
                                        message={errors.referral_code}
                                    />
                                </div>

                                <div className="grid gap-3">
                                    <div className="flex items-start gap-3">
                                        <Checkbox
                                            id="terms_accepted"
                                            name="terms_accepted"
                                            value="1"
                                            required
                                        />
                                        <Label
                                            htmlFor="terms_accepted"
                                            className="text-sm font-normal"
                                        >
                                            {t('auth.register.terms')}
                                        </Label>
                                    </div>
                                    <InputError
                                        message={errors.terms_accepted}
                                    />

                                    <div className="flex items-start gap-3">
                                        <Checkbox
                                            id="privacy_accepted"
                                            name="privacy_accepted"
                                            value="1"
                                            required
                                        />
                                        <Label
                                            htmlFor="privacy_accepted"
                                            className="text-sm font-normal"
                                        >
                                            {t('auth.register.privacy')}
                                        </Label>
                                    </div>
                                    <InputError
                                        message={errors.privacy_accepted}
                                    />
                                </div>
                            </div>

                            <Button
                                type="submit"
                                className="mt-2 w-full md:col-span-2 md:mx-auto md:max-w-sm"
                                data-test="register-user-button"
                            >
                                {processing && <Spinner />}
                                {t('auth.register.submit')}
                            </Button>
                        </div>

                        <div className="text-muted-foreground text-center text-sm">
                            {t('auth.register.have_account')}{' '}
                            <TextLink
                                href={
                                    staffInvitation
                                        ? login.url({
                                              query: {
                                                  invitation:
                                                      staffInvitation.token,
                                              },
                                          })
                                        : login()
                                }
                                data-test="staff-invitation-login-link"
                            >
                                {t('auth.register.log_in')}
                            </TextLink>
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}
