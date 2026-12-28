import { HttpCancelledError } from '@inertiajs/core';
import { http } from '@inertiajs/react';
import { usePasskeyRegister } from '@laravel/passkeys/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import { passkeyErrorMessage } from '@/lib/passkey-error';
import { registrationOptions } from '@/routes/passkey';

export type PasskeyRegistrationRoutes = { options: string; submit: string };

type Props = {
    onSuccess: () => void;
    routes?: PasskeyRegistrationRoutes;
    /** Closes the form once a passkey is added. */
    onClose: () => void;
};

/**
 * The Add passkey form, inside the Passkeys card (Settings, 2026-12-27): the
 * card's Add passkey button shows it (and Cancel there hides it); a passkey
 * added hides it too.
 */
export default function PasskeyRegistration({
    onSuccess,
    routes,
    onClose,
}: Props) {
    const { t } = useTranslation();
    const [name, setName] = useState(() => {
        const ua = navigator.userAgent;

        const browser = [
            { pattern: /Edg|Edge/, name: 'Edge' },
            { pattern: /OPR|Opera|OPiOS/, name: 'Opera' },
            { pattern: /Firefox|FxiOS/, name: 'Firefox' },
            { pattern: /Chrome|CriOS/, name: 'Chrome' },
            { pattern: /Safari/, name: 'Safari' },
        ].find(({ pattern }) => pattern.test(ua))?.name;

        const os = [
            { pattern: /iPhone/, name: 'iPhone' },
            { pattern: /iPad|Macintosh(?=.*Mobile)/, name: 'iPad' },
            { pattern: /Android/, name: 'Android' },
            { pattern: /Mac/, name: 'Mac' },
            { pattern: /Windows/, name: 'Windows' },
        ].find(({ pattern }) => pattern.test(ua))?.name;

        return [browser, os].filter(Boolean).join(' on ') || '';
    });

    const { register, isLoading, errorInstance, isSupported } =
        usePasskeyRegister({
            routes,
            onSuccess: () => {
                setName('');
                onClose();
                onSuccess();
            },
        });
    const error = passkeyErrorMessage(errorInstance, t);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!name.trim()) {
            return;
        }

        // Confirmed too long ago, a person is asked again here: the library
        // sends its own requests, and cannot ask over the page.
        try {
            await http.getClient().request({
                method: 'get',
                url: routes?.options ?? registrationOptions.url(),
                headers: { Accept: 'application/json' },
            });
        } catch (failure) {
            if (failure instanceof HttpCancelledError) {
                return;
            }
        }

        await register(name);
    };

    if (!isSupported) {
        return (
            <p className="text-muted-foreground text-sm">
                {t('security.passkeys.unsupported')}
            </p>
        );
    }

    return (
        <form
            onSubmit={handleSubmit}
            className="space-y-4"
            data-test="add-passkey-form"
        >
            <div className="grid gap-2">
                <Label htmlFor="passkey-name">
                    {t('security.passkeys.name_label')}
                </Label>
                <Input
                    id="passkey-name"
                    type="text"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    placeholder={t('security.passkeys.name_placeholder')}
                    autoFocus
                />
            </div>

            {error && <InputError message={error} />}

            {/* Cancel is the card's own button, at the end of its title row. */}
            <div className="pt-2">
                <Button
                    type="submit"
                    disabled={isLoading || !name.trim()}
                    className="w-full sm:w-auto"
                >
                    {isLoading
                        ? t('security.passkeys.registering')
                        : t('security.passkeys.register')}
                </Button>
            </div>
        </form>
    );
}
