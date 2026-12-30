import { Form, Head } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import CountryPicker from '@/components/forms/country-picker';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import PasswordInput from '@/components/password-input';
import StaffInvitationAlert from '@/components/staff-invitation-alert';
import TextLink from '@/components/text-link';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { AuthFootnote } from '@/layouts/auth/auth-frame';
import { authLink } from '@/lib/auth-link';
import { warmPage } from '@/lib/warm-next-page';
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
    /** What was typed, for somebody who came back from verifying to correct it. */
    prefill?: {
        name: string;
        email: string;
        country: string;
        mobile: string;
        mobile_country: string;
    } | null;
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
 * number), email and password; creating it accepts the terms. Date of birth and
 * nationality are asked at the personal-details step, once the package is paid.
 */
export default function Register({
    passwordRules,
    staffInvitation,
    countries,
    defaultCountry,
    diallingCodes,
    referralCode,
    prefill,
}: Props) {
    const { t } = useTranslation();
    const [country, setCountry] = useState(prefill?.country ?? defaultCountry);
    const [mobileCountry, setMobileCountry] = useState(
        prefill?.mobile_country ?? defaultCountry,
    );
    const [mobile, setMobile] = useState(prefill?.mobile ?? '');

    useEffect(() => warmPage('auth/verify'), []);

    // The country of residence chooses the calling code; the calling code never
    // changes the country: people keep a number from another country.
    const chooseCountry = (value: string) => {
        setCountry(value);

        if (diallingCodes.some((code) => code.value === value)) {
            setMobileCountry(value);
        }
    };

    return (
        <>
            <Head title={t('auth.register.title')} />
            <Form
                {...store.form()}
                resetOnSuccess={['password', 'password_confirmation']}
                disableWhileProcessing
                className="grid gap-6"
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

                        {/* Pairs that belong together share a row; one column
                            on a phone, in the same order. */}
                        <div className="grid grid-cols-1 items-start gap-x-4 gap-y-5 md:grid-cols-2">
                            <FormField
                                label={t('auth.register.name')}
                                error={errors.name}
                                required
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        type="text"
                                        required
                                        autoFocus
                                        autoComplete="name"
                                        name="name"
                                        defaultValue={prefill?.name}
                                        placeholder={t(
                                            'auth.register.name_placeholder',
                                        )}
                                    />
                                )}
                            </FormField>

                            {/* From the supported registry, never free text: a
                                country nobody can resolve is a scope rule that
                                matches nobody. */}
                            <FormField
                                label={t('auth.register.country')}
                                error={errors.country}
                                required
                            >
                                {(props) => (
                                    <CountryPicker
                                        id={props.id}
                                        aria-describedby={
                                            props['aria-describedby']
                                        }
                                        aria-invalid={props['aria-invalid']}
                                        name="country"
                                        label={t('auth.register.country')}
                                        value={country}
                                        options={countries}
                                        onChange={chooseCountry}
                                    />
                                )}
                            </FormField>

                            <FormField
                                label={t('auth.register.email')}
                                error={errors.email}
                                required
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        type="email"
                                        required
                                        autoComplete="email"
                                        name="email"
                                        defaultValue={prefill?.email}
                                        placeholder="email@example.com"
                                    />
                                )}
                            </FormField>

                            {/* Any country (D39): the code, then the number
                                without it. §5.2 makes this the second identity
                                factor, and its code depends on reaching it. */}
                            <FormField
                                label={t('auth.register.mobile')}
                                error={errors.mobile}
                                required
                            >
                                {(props) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="mobile_country"
                                            value={mobileCountry}
                                        />
                                        <PhoneField
                                            {...props}
                                            name="mobile"
                                            required
                                            codes={diallingCodes}
                                            country={mobileCountry}
                                            number={mobile}
                                            onCountryChange={setMobileCountry}
                                            onNumberChange={setMobile}
                                        />
                                    </>
                                )}
                            </FormField>

                            <FormField
                                label={t('auth.register.password')}
                                error={errors.password}
                                required
                            >
                                {(props) => (
                                    <PasswordInput
                                        {...props}
                                        required
                                        autoComplete="new-password"
                                        name="password"
                                        placeholder={t(
                                            'auth.register.password_placeholder',
                                        )}
                                        passwordrules={passwordRules}
                                    />
                                )}
                            </FormField>

                            <FormField
                                label={t('auth.register.password_confirmation')}
                                error={errors.password_confirmation}
                                required
                            >
                                {(props) => (
                                    <PasswordInput
                                        {...props}
                                        required
                                        autoComplete="new-password"
                                        name="password_confirmation"
                                        placeholder={t(
                                            'auth.register.password_confirmation_placeholder',
                                        )}
                                        passwordrules={passwordRules}
                                    />
                                )}
                            </FormField>
                        </div>

                        {/* From a partner's link only (D24): there is no box to
                            type a code in. A wrong one never blocks registration
                            (§25.1), it simply credits nobody. */}
                        {referralCode && (
                            <input
                                type="hidden"
                                name="referral_code"
                                value={referralCode}
                            />
                        )}

                        <Agreement />

                        <SubmitButton
                            className="w-full md:mx-auto md:max-w-80"
                            processing={processing}
                            data-test="register-user-button"
                        >
                            {t('auth.register.submit')}
                        </SubmitButton>

                        <AuthFootnote>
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
                                className={authLink}
                                data-test="staff-invitation-login-link"
                            >
                                {t('auth.register.log_in')}
                            </TextLink>
                        </AuthFootnote>
                    </>
                )}
            </Form>
        </>
    );
}

const policies = {
    ':terms': {
        words: 'auth.register.terms',
        href: 'https://www.banij.co/policies/terms',
    },
    ':privacy': {
        words: 'auth.register.privacy',
        href: 'https://www.banij.co/policies/privacy',
    },
};

/**
 * Creating the account accepts both (the owner, 2026-12-30), with no boxes to
 * tick: the line above the button says so, and each opens beside the form.
 */
function Agreement() {
    const { t } = useTranslation();

    return (
        <>
            <input type="hidden" name="terms_accepted" value="1" />
            <input type="hidden" name="privacy_accepted" value="1" />
            <p className="text-muted-foreground text-center text-sm text-balance">
                {t('auth.register.agree')
                    .split(/(:terms|:privacy)/)
                    .map((part) => {
                        const policy = policies[part as keyof typeof policies];

                        return policy ? (
                            <a
                                key={part}
                                href={policy.href}
                                target="_blank"
                                rel="noopener"
                                className={authLink}
                            >
                                {t(policy.words)}
                            </a>
                        ) : (
                            part
                        );
                    })}
            </p>
        </>
    );
}
