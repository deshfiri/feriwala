import { Check, Copy, Eye, EyeOff, KeyRound, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import FormField from '@/components/forms/form-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { generatePassword } from '@/lib/password';

type Props = {
    /** Server errors for the two fields, as the form hands them back. */
    errors?: { password?: string; password_confirmation?: string };
    name?: string;
    confirmationName?: string;
    required?: boolean;
    /** Length of a generated password. */
    length?: number;
};

/**
 * A new password, typed or generated, with its confirmation (one control for
 * every staff-set password: Add Supplier, Add Partner, and both resets).
 *
 * - **Generate / Regenerate** makes a strong password in the browser from its
 *   secure random source ({@see generatePassword}) and shows it, so it can be
 *   read out or copied and handed over.
 * - **Confirmed automatically** when generated: the confirmation is filled with
 *   the same value and locked. Typing over the password unlocks it again, so a
 *   typed password is still typed twice.
 * - **Copy** puts it on the clipboard; **Show / Hide** applies to both boxes.
 *
 * The password lives only in this form. Nothing here stores, logs or sends it
 * anywhere except with the form itself; the server checks it against the same
 * rules as a typed one and keeps only the hash.
 */
export default function PasswordGeneratorField({
    errors = {},
    name = 'password',
    confirmationName = 'password_confirmation',
    required = true,
    length = 16,
}: Props) {
    const { t } = useTranslation();
    const [password, setPassword] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [generated, setGenerated] = useState(false);
    const [shown, setShown] = useState(false);
    const [copy, setCopy] = useState<'idle' | 'copied' | 'failed'>('idle');

    const generate = () => {
        const next = generatePassword(length);
        setPassword(next);
        setConfirmation(next);
        setGenerated(true);
        setShown(true);
        setCopy('idle');
    };

    const copyToClipboard = async () => {
        try {
            await navigator.clipboard.writeText(password);
            setCopy('copied');
        } catch {
            setCopy('failed');
        }
    };

    const mismatch =
        !generated && confirmation !== '' && confirmation !== password;
    const type = shown ? 'text' : 'password';

    return (
        <div className="space-y-3" data-test="password-generator">
            <div className="grid gap-3 sm:grid-cols-2">
                <FormField
                    label={t('common.password_generator.password')}
                    error={errors.password}
                    required={required}
                >
                    {(field) => (
                        <Input
                            {...field}
                            type={type}
                            name={name}
                            value={password}
                            onChange={(event) => {
                                setPassword(event.target.value);
                                setCopy('idle');

                                // Typed over: no longer the generated one, so
                                // it must be typed again to be confirmed.
                                if (generated) {
                                    setGenerated(false);
                                    setConfirmation('');
                                }
                            }}
                            autoComplete="new-password"
                            spellCheck={false}
                            className="font-mono"
                            required={required}
                            data-test="password-input"
                        />
                    )}
                </FormField>
                <FormField
                    label={t('common.password_generator.confirmation')}
                    error={
                        errors.password_confirmation ??
                        (mismatch
                            ? t('common.password_generator.mismatch')
                            : undefined)
                    }
                    hint={
                        generated
                            ? t('common.password_generator.auto_confirmed')
                            : undefined
                    }
                    required={required}
                >
                    {(field) => (
                        <Input
                            {...field}
                            type={type}
                            name={confirmationName}
                            value={confirmation}
                            onChange={(event) =>
                                setConfirmation(event.target.value)
                            }
                            readOnly={generated}
                            autoComplete="new-password"
                            spellCheck={false}
                            className="font-mono"
                            required={required}
                            data-test="password-confirmation-input"
                        />
                    )}
                </FormField>
            </div>

            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={generate}
                    data-test="generate-password"
                >
                    {generated ? (
                        <RefreshCw aria-hidden="true" />
                    ) : (
                        <KeyRound aria-hidden="true" />
                    )}
                    {generated
                        ? t('common.password_generator.regenerate')
                        : t('common.password_generator.generate')}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => setShown((value) => !value)}
                    aria-pressed={shown}
                    data-test="toggle-password"
                >
                    {shown ? (
                        <EyeOff aria-hidden="true" />
                    ) : (
                        <Eye aria-hidden="true" />
                    )}
                    {shown
                        ? t('common.password_generator.hide')
                        : t('common.password_generator.show')}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => void copyToClipboard()}
                    disabled={password === ''}
                    data-test="copy-password"
                >
                    {copy === 'copied' ? (
                        <Check aria-hidden="true" />
                    ) : (
                        <Copy aria-hidden="true" />
                    )}
                    {copy === 'copied'
                        ? t('common.password_generator.copied')
                        : t('common.password_generator.copy')}
                </Button>
                <span className="sr-only" aria-live="polite">
                    {copy === 'copied'
                        ? t('common.password_generator.copied')
                        : ''}
                </span>
            </div>

            {copy === 'failed' && (
                <p className="text-danger text-xs" role="alert">
                    {t('common.password_generator.copy_failed')}
                </p>
            )}
        </div>
    );
}
