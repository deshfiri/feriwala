import { Form, Head } from '@inertiajs/react';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import PasswordInput from '@/components/password-input';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { signInPortals } from '@/lib/sign-in-portal';
import type { SignInPortal } from '@/lib/sign-in-portal';

type Props = {
    token: string;
    email: string;
    passwordRules: string;
    portal?: SignInPortal;
};

export default function ResetPassword({
    token,
    email,
    passwordRules,
    portal = 'partner',
}: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('auth.reset.title')} />

            <Form
                {...signInPortals[portal].resetPassword()}
                transform={(data) => ({ ...data, token, email })}
                resetOnSuccess={['password', 'password_confirmation']}
                className="grid gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <FormField
                            label={t('auth.reset.email')}
                            error={errors.email}
                        >
                            {(props) => (
                                <Input
                                    {...props}
                                    type="email"
                                    name="email"
                                    autoComplete="email"
                                    value={email}
                                    readOnly
                                />
                            )}
                        </FormField>

                        <FormField
                            label={t('auth.reset.password')}
                            error={errors.password}
                            required
                        >
                            {(props) => (
                                <PasswordInput
                                    {...props}
                                    name="password"
                                    autoComplete="new-password"
                                    autoFocus
                                    placeholder={t('auth.reset.password')}
                                    passwordrules={passwordRules}
                                />
                            )}
                        </FormField>

                        <FormField
                            label={t('auth.reset.password_confirmation')}
                            error={errors.password_confirmation}
                            required
                        >
                            {(props) => (
                                <PasswordInput
                                    {...props}
                                    name="password_confirmation"
                                    autoComplete="new-password"
                                    placeholder={t(
                                        'auth.reset.password_confirmation',
                                    )}
                                    passwordrules={passwordRules}
                                />
                            )}
                        </FormField>

                        <SubmitButton
                            className="w-full"
                            processing={processing}
                            data-test="reset-password-button"
                        >
                            {t('auth.reset.submit')}
                        </SubmitButton>
                    </>
                )}
            </Form>
        </>
    );
}
