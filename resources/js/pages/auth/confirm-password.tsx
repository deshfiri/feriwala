import { Form, Head, setLayoutProps } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { signInPortals } from '@/lib/sign-in-portal';
import type { SignInPortal } from '@/lib/sign-in-portal';
import PasskeyVerify from '@/components/passkey-verify';

export default function ConfirmPassword({
    portal = 'partner',
}: {
    portal?: SignInPortal;
}) {
    const { t } = useTranslation();
    const pages = signInPortals[portal];

    setLayoutProps({
        title: t('auth.confirm.title'),
        description: t('auth.confirm.description'),
    });

    return (
        <>
            <Head title={t('auth.confirm.title')} />

            <PasskeyVerify
                routes={pages.confirmPasskey}
                label={t('auth.confirm.passkey')}
                loadingLabel={t('auth.confirm.passkey_loading')}
                separator={t('auth.confirm.separator')}
            />

            <Form {...pages.confirmPassword()} resetOnSuccess={['password']}>
                {({ processing, errors }) => (
                    <div className="space-y-6">
                        <div className="grid gap-2">
                            <Label htmlFor="password">
                                {t('auth.confirm.password')}
                            </Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                placeholder={t('auth.confirm.password')}
                                autoComplete="current-password"
                                autoFocus
                            />

                            <InputError message={errors.password} />
                        </div>

                        <div className="flex items-center">
                            <Button
                                className="w-full"
                                disabled={processing}
                                data-test="confirm-password-button"
                            >
                                {processing && <Spinner />}
                                {t('auth.confirm.submit')}
                            </Button>
                        </div>
                    </div>
                )}
            </Form>
        </>
    );
}
