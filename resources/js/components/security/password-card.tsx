import { useRef } from 'react';
import EditCard, { EditForm, EditFormActions } from '@/components/edit-card';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { RouteFormDefinition } from '@/wayfinder';

/**
 * The Password card of the Security page (Settings, 2026-12-27). It reads as
 * what is set until Change password opens the three fields in the card
 * itself; a successful save closes them again. Changing it signs every other
 * device out, which the card says before anyone presses it.
 */
export default function PasswordCard({
    form,
    passwordRules,
    open = false,
}: {
    form: RouteFormDefinition<'put'> | RouteFormDefinition<'post'>;
    passwordRules?: string;
    /** Opens on the form: a vendor who must choose a new password first. */
    open?: boolean;
}) {
    const { t } = useTranslation();
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    return (
        <EditCard
            title={t('security.password.row_title')}
            editLabel={t('security.password.change')}
            info={t('security.password.description')}
            defaultOpen={open}
            summary={[
                { label: t('security.password.row_title'), value: '••••••••' },
                {
                    label: t('security.password.when_changed'),
                    value: t('security.password.signs_out'),
                },
            ]}
        >
            <EditForm
                {...form}
                options={{ preserveScroll: true }}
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
                className="space-y-4"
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
                                autoComplete="current-password"
                                required
                                placeholder={t(
                                    'auth.login.password_placeholder',
                                )}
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
                                autoComplete="new-password"
                                passwordrules={passwordRules}
                                required
                                placeholder={t('placeholder.password_new')}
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
                                autoComplete="new-password"
                                passwordrules={passwordRules}
                                required
                                placeholder={t('placeholder.password_again')}
                            />
                            <InputError
                                message={errors.password_confirmation}
                            />
                        </div>

                        <EditFormActions
                            processing={processing}
                            saveLabel={t('security.password.save')}
                            testId="update-password-button"
                        />
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
