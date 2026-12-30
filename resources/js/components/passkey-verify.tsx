import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { useSyncExternalStore } from 'react';
import { KeyRound } from '@/components/icons';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation, type Translate } from '@/hooks/use-translation';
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

/** On a page of its own: once verified, on to where the person was going. */
export default function PasskeyVerify(props: Props) {
    const { t } = useTranslation();

    return (
        <PasskeyVerifyButton
            {...props}
            t={t}
            onVerified={(redirect) => router.visit(redirect ?? '/dashboard')}
        />
    );
}

export function PasskeyVerifyButton({
    routes,
    label,
    loadingLabel,
    separator,
    t,
    onVerified,
}: Props & {
    t: Translate;
    onVerified: (redirect: string | undefined) => void;
}) {
    const { verify, isLoading, errorInstance, isSupported } = usePasskeyVerify({
        routes: {
            options: routes.options.url,
            submit: routes.submit.url,
        },
        onSuccess: (response) => onVerified(response.redirect),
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

            {/* Lines either side, not one behind the words: this is drawn on a
                page and in a window, and neither's ground is the other's. */}
            <div className="text-muted-foreground my-6 flex items-center gap-3 text-xs uppercase">
                <span aria-hidden="true" className="bg-border h-px flex-1" />
                {separator}
                <span aria-hidden="true" className="bg-border h-px flex-1" />
            </div>
        </>
    );
}
