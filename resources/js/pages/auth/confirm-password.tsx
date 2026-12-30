import { Form, Head } from '@inertiajs/react';
import ConfirmPasswordFields from '@/components/confirm/confirm-password-fields';
import PasskeyVerify from '@/components/passkey-verify';
import { useTranslation } from '@/hooks/use-translation';
import { signInPortals } from '@/lib/sign-in-portal';
import type { SignInPortal } from '@/lib/sign-in-portal';

export default function ConfirmPassword({
    portal = 'partner',
}: {
    portal?: SignInPortal;
}) {
    const { t } = useTranslation();
    const pages = signInPortals[portal];

    return (
        <>
            <Head title={t('auth.confirm.title')} />

            <div className="grid gap-5">
                <Form
                    {...pages.confirmPassword()}
                    resetOnSuccess={['password']}
                >
                    {({ processing, errors }) => (
                        <ConfirmPasswordFields
                            t={t}
                            error={errors.password}
                            processing={processing}
                        />
                    )}
                </Form>

                <PasskeyVerify
                    routes={pages.confirmPasskey}
                    label={t('auth.confirm.passkey')}
                    loadingLabel={t('auth.confirm.passkey_loading')}
                    separator={t('auth.confirm.separator')}
                />
            </div>
        </>
    );
}
