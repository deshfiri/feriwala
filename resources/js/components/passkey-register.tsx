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
};

export default function PasskeyRegistration({ onSuccess, routes }: Props) {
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

    const [showForm, setShowForm] = useState(false);
    const { register, isLoading, errorInstance, isSupported } =
        usePasskeyRegister({
            routes,
            onSuccess: () => {
                setName('');
                setShowForm(false);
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

    const handleCancel = () => {
        setShowForm(false);
        setName('');
    };

    if (!isSupported) {
        return (
            <div className="text-muted-foreground text-sm">
                {t('security.passkeys.unsupported')}
            </div>
        );
    }

    if (!showForm) {
        return (
            <Button
                variant="outline"
                onClick={() => setShowForm(true)}
                className="w-full sm:w-auto"
            >
                {t('security.passkeys.add')}
            </Button>
        );
    }

    return (
        <form
            onSubmit={handleSubmit}
            className="border-border bg-muted/50 space-y-4 rounded-lg border p-4"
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
                    className="border-foreground/20 mt-1 block w-full"
                    autoFocus
                />
                <p className="text-muted-foreground text-xs">
                    {t('security.passkeys.name_help')}
                </p>
            </div>

            {error && <InputError message={error} />}

            <div className="flex gap-2 max-sm:*:flex-1">
                <Button type="submit" disabled={isLoading || !name.trim()}>
                    {isLoading
                        ? t('security.passkeys.registering')
                        : t('security.passkeys.register')}
                </Button>
                <Button type="button" variant="ghost" onClick={handleCancel}>
                    {t('common.actions.cancel')}
                </Button>
            </div>
        </form>
    );
}
