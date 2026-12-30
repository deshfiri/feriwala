import { Head } from '@inertiajs/react';
import { ShieldAlert } from '@/components/icons';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import type { Props as ManageSessionsProps } from '@/components/manage-sessions';
import ManageSessions from '@/components/manage-sessions';
import type { Props as ManageTwoFactorProps } from '@/components/manage-two-factor';
import ManageTwoFactor from '@/components/manage-two-factor';
import Notice from '@/components/notice';
import PasswordCard from '@/components/security/password-card';
import { useTranslation } from '@/hooks/use-translation';
import { edit } from '@/routes/security';

// oxfmt-ignore
type Props = {
    passwordRules: string;
    /** Whether a role this person holds makes a second factor mandatory (§36). */
    twoFactorRequired?: boolean;
} & ManagePasskeysProps &
    ManageSessionsProps &
    ManageTwoFactorProps;

/**
 * Security laid out like every Banij detail page (Settings, 2026-12-27): a
 * card for each way in (password, two-factor, passkeys), where it stands in
 * a pill beside its title and its own buttons, then the devices signed in.
 */
export default function Security(props: Props) {
    const { t } = useTranslation();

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
                <Notice
                    tone="danger"
                    icon={ShieldAlert}
                    role="alert"
                    title={t('security.two_factor.required_title')}
                >
                    {t('security.two_factor.required_description')}
                </Notice>
            )}

            <PasswordCard
                form={SecurityController.update.form()}
                passwordRules={props.passwordRules}
            />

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
