import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import CodeField from '@/components/forms/code-field';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { AuthFootnote } from '@/layouts/auth/auth-frame';
import { authLink } from '@/lib/auth-link';
import { store } from '@/routes/two-factor/login';

export default function TwoFactorChallenge() {
    const { t } = useTranslation();
    const [showRecoveryInput, setShowRecoveryInput] = useState<boolean>(false);
    const [code, setCode] = useState<string>('');

    const authConfigContent = showRecoveryInput
        ? {
              title: t('auth.two_factor.recovery_title'),
              description: t('auth.two_factor.recovery_description'),
              toggleText: t('auth.two_factor.recovery_toggle'),
          }
        : {
              title: t('auth.two_factor.code_title'),
              description: t('auth.two_factor.code_description'),
              toggleText: t('auth.two_factor.code_toggle'),
          };

    setLayoutProps({
        title: authConfigContent.title,
        description: authConfigContent.description,
    });

    // Taken down with the page: signing in and out keeps what a page has set, and
    // the sign-in form would open under this one's name.
    useEffect(
        () => () =>
            setLayoutProps({ title: undefined, description: undefined }),
        [],
    );

    const toggleRecoveryMode = (clearErrors: () => void): void => {
        setShowRecoveryInput(!showRecoveryInput);
        clearErrors();
        setCode('');
    };

    return (
        <>
            <Head title={t('auth.two_factor.title')} />

            <Form
                {...store.form()}
                className="grid gap-5"
                resetOnError
                resetOnSuccess={!showRecoveryInput}
            >
                {({ errors, processing, clearErrors }) => (
                    <>
                        {showRecoveryInput ? (
                            <FormField
                                label={t('auth.two_factor.code')}
                                error={errors.recovery_code}
                                required
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        name="recovery_code"
                                        type="text"
                                        placeholder={t(
                                            'auth.two_factor.recovery_placeholder',
                                        )}
                                        autoFocus
                                        required
                                    />
                                )}
                            </FormField>
                        ) : (
                            <CodeField
                                label={t('auth.two_factor.code')}
                                error={errors.code}
                                name="code"
                                length={OTP_MAX_LENGTH}
                                value={code}
                                onChange={setCode}
                                checking={processing}
                            />
                        )}

                        <SubmitButton
                            className="w-full"
                            processing={processing}
                        >
                            {t('auth.two_factor.submit')}
                        </SubmitButton>

                        <AuthFootnote>
                            <button
                                type="button"
                                className={authLink}
                                onClick={() => toggleRecoveryMode(clearErrors)}
                            >
                                {authConfigContent.toggleText}
                            </button>
                        </AuthFootnote>
                    </>
                )}
            </Form>
        </>
    );
}
