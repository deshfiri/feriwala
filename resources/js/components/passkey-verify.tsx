import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import { useSyncExternalStore } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { passkeyErrorMessage } from '@/lib/passkey-error';

type Props = {
    routes: {
        options: UrlMethodPair;
        submit: UrlMethodPair;
    };
    label: string;
    loadingLabel: string;
    separator: string;
};

const neverChanges = () => () => {};

export default function PasskeyVerify({
    routes,
    label,
    loadingLabel,
    separator,
}: Props) {
    const { t } = useTranslation();
    const { verify, isLoading, errorInstance, isSupported } = usePasskeyVerify({
        routes: {
            options: routes.options.url,
            submit: routes.submit.url,
        },
        onSuccess: (response) => {
            router.visit(response.redirect ?? '/dashboard');
        },
    });

    // Shown until the browser has answered, since nearly all can. Arriving
    // late it pushed the whole form down, under people's fingers.
    const hasAnswered = useSyncExternalStore(
        neverChanges,
        () => true,
        () => false,
    );

    if (hasAnswered && !isSupported) {
        return null;
    }

    const error = passkeyErrorMessage(errorInstance, t);

    return (
        <>
            <div className="grid gap-2">
                <Button
                    type="button"
                    variant="outline"
                    className="w-full"
                    onClick={verify}
                    disabled={isLoading}
                >
                    {isLoading ? <Spinner /> : <KeyRound className="h-4 w-4" />}
                    {isLoading ? loadingLabel : label}
                </Button>
                {error && (
                    <InputError message={error} className="text-center" />
                )}
            </div>

            <div className="relative my-6">
                <div className="absolute inset-0 flex items-center">
                    <Separator className="w-full" />
                </div>
                <div className="relative flex justify-center text-xs uppercase">
                    <span className="bg-background text-muted-foreground px-2">
                        {separator}
                    </span>
                </div>
            </div>
        </>
    );
}
