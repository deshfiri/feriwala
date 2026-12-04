import { router, useHttp } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';

const boxClass =
    'border-input bg-muted/40 w-full min-w-0 rounded-lg border px-3 py-2 font-mono text-xs';

type Made = { token: string; url?: string };

/** Copies a value and says "Copied" for a moment. */
function useCopy() {
    const [copied, setCopied] = useState<string | null>(null);

    async function copy(value: string, what: string) {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(what);
        } catch {
            setCopied(null);
        }
    }

    return { copied, copy, reset: () => setCopied(null) };
}

/**
 * The "Make secret" button for a courier's status updates, and the window that
 * shows the new secret once.
 *
 * A saved secret is never sent to the page. A new one arrives once, in the
 * answer that made it, and stays only in this page's memory until the window
 * closes.
 */
export function MakeSecretButton({
    hasSecret,
    rotateUrl,
    showLink = false,
}: {
    hasSecret: boolean;
    rotateUrl: string;
    /** Also show the link with the secret in it (RedX). */
    showLink?: boolean;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [made, setMade] = useState<Made | null>(null);
    const { copied, copy, reset } = useCopy();
    const rotation = useHttp<Record<string, never>, Made>({});

    async function generate() {
        if (
            hasSecret &&
            !(await confirm({
                description: t('courier.accounts.callback.regenerate_confirm'),
            }))
        ) {
            return;
        }

        try {
            setMade(await rotation.post(rotateUrl));
            router.reload();
        } catch {
            // Nothing changed: the old secret still works.
        }
    }

    const close = () => {
        setMade(null);
        reset();
    };

    return (
        <>
            <Button
                type="button"
                variant={hasSecret ? 'outline' : 'default'}
                size="sm"
                disabled={rotation.processing}
                onClick={generate}
            >
                {rotation.processing && <Spinner />}
                {hasSecret
                    ? t('courier.accounts.callback.regenerate')
                    : t('courier.accounts.callback.generate')}
            </Button>

            <Dialog
                open={made !== null}
                onOpenChange={(open) => !open && close()}
            >
                {made && (
                    <DialogContent className="sm:max-w-2xl">
                        <DialogHeader>
                            <DialogTitle>
                                {t('courier.accounts.callback.once_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('courier.accounts.callback.once')}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="space-y-4">
                            <CopyRow
                                label={t('courier.accounts.callback.secret')}
                                value={made.token}
                                copied={copied === 'token'}
                                onCopy={() => copy(made.token, 'token')}
                            />
                            {showLink && made.url && (
                                <CopyRow
                                    label={t(
                                        'courier.accounts.callback.link_with_secret',
                                    )}
                                    value={made.url}
                                    copied={copied === 'link'}
                                    onCopy={() => copy(made.url ?? '', 'link')}
                                />
                            )}
                        </div>

                        <DialogFooter>
                            <Button type="button" onClick={close}>
                                {t('courier.accounts.callback.done')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                )}
            </Dialog>
        </>
    );
}

/** Where to paste things, and the callback link to copy. */
export function CallbackLink({
    courier,
    url,
}: {
    courier: string;
    url: string;
}) {
    const { t } = useTranslation();
    const { copied, copy } = useCopy();

    return (
        <div className="space-y-3">
            <p className="text-sm">
                {t(`courier.accounts.callback.hints.${courier}`)}
            </p>
            <CopyRow
                label={t('courier.accounts.callback.url')}
                value={url}
                copied={copied === 'url'}
                onCopy={() => copy(url, 'url')}
            />
        </div>
    );
}

function CopyRow({
    label,
    value,
    copied,
    onCopy,
}: {
    label: string;
    value: string;
    copied: boolean;
    onCopy: () => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="grid gap-1.5">
            <Label>{label}</Label>
            <div className="flex items-center gap-2">
                <input
                    readOnly
                    value={value}
                    aria-label={label}
                    onFocus={(event) => event.currentTarget.select()}
                    className={boxClass}
                />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={onCopy}
                >
                    {copied
                        ? t('courier.accounts.callback.copied')
                        : t('courier.accounts.callback.copy')}
                </Button>
            </div>
        </div>
    );
}
