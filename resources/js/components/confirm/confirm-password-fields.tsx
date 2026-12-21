import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type { Translate } from '@/hooks/use-translation';

/** The password half of confirming who you are, on both screens that ask. */
export default function ConfirmPasswordFields({
    t,
    id = 'password',
    error,
    processing,
}: {
    t: Translate;
    /** Another, where a page with a password box of its own is underneath. */
    id?: string;
    error?: string;
    processing: boolean;
}) {
    return (
        <div className="space-y-6">
            <div className="grid gap-2">
                <Label htmlFor={id}>{t('auth.confirm.password')}</Label>
                <PasswordInput
                    id={id}
                    name="password"
                    placeholder={t('auth.confirm.password')}
                    autoComplete="current-password"
                    autoFocus
                />

                <InputError message={error} />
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
    );
}
