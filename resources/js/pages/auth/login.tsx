import { Form, Head, setLayoutProps } from '@inertiajs/react';
import InputError from '@/components/input-error';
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
import { signInPortals } from '@/lib/sign-in-portal';
import type { SignInPortal } from '@/lib/sign-in-portal';
import { register } from '@/routes';

type Props = {
    status?: string;
    canResetPassword: boolean;
    staffInvitation?: StaffInvitationContext | null;
    portal?: SignInPortal;
};

/**
 * The standard sign-in form: email, password, remember me, a forgot-password
 * link and a link to registration, inside the default auth layout. Passkey
 * sign-in and a staff invitation notice sit alongside it.
 *
 * Partners (`/login`), Banij's staff (`/admin/login`) and vendors
 * (`/vendor/login`) all see this same page; `portal` says whose it is, and the
 * heading says so to them. Each admits only its own accounts. Only a Partner
 * opens an account alone, so the others are told who opens theirs.
 */
export default function Login({
    status,
    canResetPassword,
    staffInvitation,
    portal = 'partner',
}: Props) {
    const { t } = useTranslation();
    const pages = signInPortals[portal];
    // A vendor may type the mobile number on the account instead, which the
    // browser would refuse in an email box.
    const takesMobile = portal === 'supplier';

    setLayoutProps({
        title: t(`auth.login.heading.${portal}`),
        description: t('auth.login.intro'),
    });

    return (
        <>
            <Head title={t(`auth.login.heading.${portal}`)} />

            {staffInvitation && (
                <StaffInvitationAlert invitation={staffInvitation} />
            )}

            {status && (
                <div
                    className="text-center text-sm font-medium text-green-600"
                    role="status"
                >
                    {status}
                </div>
            )}

            <PasskeyVerify
                routes={pages.passkey}
                label={t('auth.login.passkey')}
                loadingLabel={t('auth.login.passkey_loading')}
                separator={t('auth.login.separator')}
            />

            <Form
                {...pages.submit()}
                resetOnSuccess={['password']}
                className="flex flex-col gap-6"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="email">
                                    {t('auth.login.email')}
                                </Label>
                                <Input
                                    id="email"
                                    type={takesMobile ? 'text' : 'email'}
                                    inputMode="email"
                                    autoCapitalize="none"
                                    autoCorrect="off"
                                    spellCheck={false}
                                    name="email"
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete={
                                        takesMobile ? 'username' : 'email'
                                    }
                                    placeholder={t(
                                        'auth.login.email_placeholder',
                                    )}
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
                                            href={pages.forgotPassword()}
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

                        <div className="text-muted-foreground text-center text-sm">
                            {portal === 'admin' && t('auth.login.admin_access')}
                            {portal === 'supplier' &&
                                t('auth.login.supplier_access')}
                            {portal === 'partner' && (
                                <>
                                    {t('auth.login.new_here')}{' '}
                                    <TextLink
                                        href={register({
                                            query: {
                                                invitation:
                                                    staffInvitation?.token,
                                            },
                                        })}
                                        tabIndex={6}
                                        data-test="register-link"
                                    >
                                        {t('auth.login.create_account')}
                                    </TextLink>
                                </>
                            )}
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}
