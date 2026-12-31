import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import PasswordInput from '@/components/password-input';
import type { Translate } from '@/hooks/use-translation';

/** The password half of confirming who you are, on both screens that ask. */
export default function ConfirmPasswordFields({
    t,
    error,
    processing,
}: {
    t: Translate;
    error?: string;
    processing: boolean;
}) {
    return (
        <div className="grid gap-5">
            <FormField
                label={t('auth.confirm.password')}
                error={error}
                required
            >
                {(props) => (
                    <PasswordInput
                        {...props}
                        name="password"
                        placeholder={t('auth.confirm.password')}
                        autoComplete="current-password"
                        autoFocus
                    />
                )}
            </FormField>

            <SubmitButton
                className="w-full"
                processing={processing}
                data-test="confirm-password-button"
            >
                {t('auth.confirm.submit')}
            </SubmitButton>
        </div>
    );
}
