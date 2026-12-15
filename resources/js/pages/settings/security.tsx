import EditCard, { EditForm } from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import { ShieldAlert } from 'lucide-react';
import { useRef } from 'react';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { edit } from '@/routes/security';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import type { Props as ManageSessionsProps } from '@/components/manage-sessions';
import ManageSessions from '@/components/manage-sessions';
import type { Props as ManageTwoFactorProps } from '@/components/manage-two-factor';
import ManageTwoFactor from '@/components/manage-two-factor';

// oxfmt-ignore
type Props = {
    passwordRules: string;
    /** Whether a role this person holds makes a second factor mandatory (§36). */
    twoFactorRequired?: boolean;
} & ManagePasskeysProps &
    ManageSessionsProps &
    ManageTwoFactorProps;

export default function Security(props: Props) {
    const { t } = useTranslation();
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    /*
     * The administration gate redirects here. Without saying why, this looks
     * like an ordinary settings page somebody was sent to for no reason.
     */
    const mustEnrol =
        (props.twoFactorRequired ?? false) &&
        !(props.twoFactorEnabled ?? false);

    return (
        <>
            <Head title={t('common.settings.nav.security')} />

            <h1 className="sr-only">{t('common.settings.nav.security')}</h1>

            {mustEnrol && (
                <Alert variant="destructive" className="mb-4 sm:mb-6">
                    <ShieldAlert className="h-4 w-4" />
                    <AlertTitle>
                        {t('security.two_factor.required_title')}
                    </AlertTitle>
                    <AlertDescription>
                        {t('security.two_factor.required_description')}
                    </AlertDescription>
                </Alert>
            )}

            <EditCard
                title={t('security.password.title')}
                description={t('security.password.description')}
            >
                <EditForm
                    {...SecurityController.update.form()}
                    options={{
                        preserveScroll: true,
                    }}
                    resetOnError={[
                        'password',
                        'password_confirmation',
                        'current_password',
                    ]}
                    resetOnSuccess
                    onError={(errors) => {
                        if (errors.password) {
                            passwordInput.current?.focus();
                        }

                        if (errors.current_password) {
                            currentPasswordInput.current?.focus();
                        }
                    }}
                    className="space-y-6"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="current_password">
                                    {t('security.password.current')}
                                </Label>

                                <PasswordInput
                                    id="current_password"
                                    ref={currentPasswordInput}
                                    name="current_password"
                                    className="mt-1 block w-full"
                                    autoComplete="current-password"
                                    placeholder={t('security.password.current')}
                                />

                                <InputError message={errors.current_password} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">
                                    {t('security.password.new')}
                                </Label>

                                <PasswordInput
                                    id="password"
                                    ref={passwordInput}
                                    name="password"
                                    className="mt-1 block w-full"
                                    autoComplete="new-password"
                                    placeholder={t('security.password.new')}
                                    passwordrules={props.passwordRules}
                                />

                                <InputError message={errors.password} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password_confirmation">
                                    {t('security.password.confirm')}
                                </Label>

                                <PasswordInput
                                    id="password_confirmation"
                                    name="password_confirmation"
                                    className="mt-1 block w-full"
                                    autoComplete="new-password"
                                    placeholder={t('security.password.confirm')}
                                    passwordrules={props.passwordRules}
                                />

                                <InputError
                                    message={errors.password_confirmation}
                                />
                            </div>

                            <div className="flex items-center gap-4">
                                <Button
                                    disabled={processing}
                                    data-test="update-password-button"
                                    className="w-full sm:w-auto"
                                >
                                    {t('security.password.save')}
                                </Button>
                            </div>
                        </>
                    )}
                </EditForm>
            </EditCard>

            <ManageTwoFactor
                canManageTwoFactor={props.canManageTwoFactor}
                requiresConfirmation={props.requiresConfirmation}
                twoFactorEnabled={props.twoFactorEnabled}
            />

            <ManagePasskeys
                canManagePasskeys={props.canManagePasskeys}
                passkeys={props.passkeys}
            />

            <ManageSessions sessions={props.sessions} />
        </>
    );
}

Security.layout = {
    breadcrumbs: [
        {
            title: 'common.settings.nav.security',
            href: edit(),
        },
    ],
};
