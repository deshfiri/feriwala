import { Form, Head, setLayoutProps } from '@inertiajs/react';
import InputError from '@/components/input-error';
import LanguageSwitcher from '@/components/language-switcher';
import PasskeyVerify from '@/components/passkey-verify';
import PasswordInput from '@/components/password-input';
import StaffInvitationAlert from '@/components/staff-invitation-alert';
import type { StaffInvitationContext } from '@/components/staff-invitation-alert';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { register } from '@/routes';
import { store } from '@/routes/login';
import { request } from '@/routes/password';
import { store as supplierStore } from '@/routes/supplier/login';
import { request as supplierRequest } from '@/routes/supplier/password';

type Props = {
    status?: string;
    canResetPassword: boolean;
    staffInvitation?: StaffInvitationContext | null;
    portal?: 'supplier';
};

/**
 * The standard sign-in form: email, password, remember me, a forgot-password
 * link and a link to registration, inside the default auth layout. Passkey
 * sign-in and a staff invitation notice sit alongside it.
 *
 * `/supplier/login` renders this same page with `portal="supplier"` (D25): the
 * form posts to the Supplier guard and the reset link uses the Supplier
 * broker. Passkeys and self-registration belong to the Client/Partner guard
 * only — Supplier accounts are opened by Admin — so neither is offered there.
 */
export default function Login({
    status,
    canResetPassword,
    staffInvitation,
    portal,
}: Props) {
    const { t } = useTranslation();
    const isSupplierPortal = portal === 'supplier';

    setLayoutProps({
        title: t('auth.login.heading'),
        description: t('auth.login.intro'),
    });

    return (
        <>
            <Head title={t('auth.login.title')} />

            {staffInvitation && (
                <StaffInvitationAlert invitation={staffInvitation} />
            )}

            {status && (
                <div className="text-center text-sm font-medium text-green-600">
                    {status}
                </div>
            )}

            {!isSupplierPortal && <PasskeyVerify />}

            <Form
                {...(isSupplierPortal ? supplierStore.form() : store.form())}
                resetOnSuccess={['password']}
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {isSupplierPortal
                                        ? t('supplier.auth.login_identifier')
                                        : t('auth.login.email')}
                                </Label>
                                {/* A Supplier signs in with the email or the
                                    mobile number on the account. */}
                                <Input
                                    id="email"
                                    type={isSupplierPortal ? 'text' : 'email'}
                                    name="email"
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete={
                                        isSupplierPortal ? 'username' : 'email'
                                    }
                                    placeholder={
                                        isSupplierPortal
                                            ? t(
                                                  'supplier.auth.login_identifier_placeholder',
                                              )
                                            : t('auth.login.email_placeholder')
                                    }
                                />
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-2">
                                <div className="flex items-center">
                                    <Label htmlFor="password">
                                        {t('auth.login.password')}
                                    </Label>
                                    {canResetPassword && (
                                        <TextLink
                                            href={
                                                isSupplierPortal
                                                    ? supplierRequest()
                                                    : request()
                                            }
                                            className="ml-auto text-sm"
                                            tabIndex={5}
                                        >
                                            {t('auth.login.forgot')}
                                        </TextLink>
                                    )}
                                </div>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    required
                                    tabIndex={2}
                                    autoComplete="current-password"
                                    placeholder={t(
                                        'auth.login.password_placeholder',
                                    )}
                                />
                                <InputError message={errors.password} />
                            </div>

                            <div className="flex items-center space-x-3">
                                <Checkbox
                                    id="remember"
                                    name="remember"
                                    tabIndex={3}
                                />
                                <Label htmlFor="remember">
                                    {t('auth.login.remember')}
                                </Label>
                            </div>

                            <Button
                                type="submit"
                                className="mt-4 w-full"
                                tabIndex={4}
                                disabled={processing}
                                data-test="login-button"
                            >
                                {processing && <Spinner />}
                                {processing
                                    ? t('auth.login.submitting')
                                    : t('auth.login.submit')}
                            </Button>
                        </div>

                        {!isSupplierPortal && (
                            <div className="text-muted-foreground text-center text-sm">
                                {t('auth.login.new_here')}{' '}
                                <TextLink
                                    href={register({
                                        query: {
                                            invitation: staffInvitation?.token,
                                        },
                                    })}
                                    tabIndex={6}
                                    data-test="register-link"
                                >
                                    {t('auth.login.create_account')}
                                </TextLink>
                            </div>
                        )}
                    </>
                )}
            </Form>

            <div className="flex justify-center border-t pt-6">
                <LanguageSwitcher />
            </div>
        </>
    );
}
