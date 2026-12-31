import { Form, Head } from '@inertiajs/react';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
import PasskeyVerify from '@/components/passkey-verify';
import PasswordInput from '@/components/password-input';
import StaffInvitationAlert from '@/components/staff-invitation-alert';
import type { StaffInvitationContext } from '@/components/staff-invitation-alert';
import TextLink from '@/components/text-link';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { AuthFootnote } from '@/layouts/auth/auth-frame';
import { authLink } from '@/lib/auth-link';
import { cn } from '@/lib/utils';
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
 * The standard sign-in form: email, password, remember me beside a
 * forgot-password link, the passkey under it, and a link to registration,
 * inside the default auth layout. A staff invitation notice sits above it.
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

    return (
        <>
            <Head title={t(`auth.login.heading.${portal}`)} />

            <div className="grid gap-5">
                {staffInvitation && (
                    <StaffInvitationAlert invitation={staffInvitation} />
                )}

                {status && (
                    <Notice tone="success" inset>
                        {status}
                    </Notice>
                )}

                <Form
                    {...pages.submit()}
                    resetOnSuccess={['password']}
                    className="grid gap-5"
                >
                    {({ processing, errors }) => (
                        <>
                            <FormField
                                label={t('auth.login.email')}
                                error={errors.email}
                                required
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        type={takesMobile ? 'text' : 'email'}
                                        inputMode="email"
                                        autoCapitalize="none"
                                        autoCorrect="off"
                                        spellCheck={false}
                                        name="email"
                                        required
                                        autoFocus
                                        autoComplete={
                                            takesMobile ? 'username' : 'email'
                                        }
                                        placeholder={t(
                                            'auth.login.email_placeholder',
                                        )}
                                    />
                                )}
                            </FormField>

                            <FormField
                                label={t('auth.login.password')}
                                error={errors.password}
                                required
                            >
                                {(props) => (
                                    <PasswordInput
                                        {...props}
                                        name="password"
                                        required
                                        autoComplete="current-password"
                                        placeholder={t(
                                            'auth.login.password_placeholder',
                                        )}
                                    />
                                )}
                            </FormField>

                            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-3">
                                <div className="flex items-center gap-2.5">
                                    <Checkbox id="remember" name="remember" />
                                    <Label
                                        htmlFor="remember"
                                        className="font-normal"
                                    >
                                        {t('auth.login.remember')}
                                    </Label>
                                </div>
                                {canResetPassword && (
                                    <TextLink
                                        href={pages.forgotPassword()}
                                        className={cn(authLink, 'text-sm')}
                                    >
                                        {t('auth.login.forgot')}
                                    </TextLink>
                                )}
                            </div>

                            <SubmitButton
                                className="w-full"
                                processing={processing}
                                processingLabel={t('auth.login.submitting')}
                                data-test="login-button"
                            >
                                {t('auth.login.submit')}
                            </SubmitButton>
                        </>
                    )}
                </Form>

                <PasskeyVerify
                    routes={pages.passkey}
                    label={t('auth.login.passkey')}
                    loadingLabel={t('auth.login.passkey_loading')}
                    separator={t('auth.login.separator')}
                />

                <AuthFootnote>
                    {portal === 'admin' && t('auth.login.admin_access')}
                    {portal === 'supplier' && t('auth.login.supplier_access')}
                    {portal === 'partner' && (
                        <>
                            {t('auth.login.new_here')}{' '}
                            <TextLink
                                href={register({
                                    query: {
                                        invitation: staffInvitation?.token,
                                    },
                                })}
                                className={authLink}
                                data-test="register-link"
                            >
                                {t('auth.login.create_account')}
                            </TextLink>
                        </>
                    )}
                </AuthFootnote>
            </div>
        </>
    );
}
