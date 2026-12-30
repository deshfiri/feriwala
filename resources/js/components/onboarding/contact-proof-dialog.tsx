import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import CodeEntry, {
    CODE_LENGTH,
    useCode,
} from '@/components/onboarding/code-entry';
import SendAgain, { type Sending } from '@/components/onboarding/send-again';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

/**
 * The code for a new business mobile is typed here (D150). Closing the popup
 * keeps the code; the button that sent it opens it again. The mobile given at
 * registration is verified on its own step, with no popup.
 */
export function MobileCodeDialog({
    open,
    onClose,
    mobile,
    ...entry
}: {
    open: boolean;
    onClose: () => void;
    /** Where the code went, as it is shown. */
    mobile: string;
} & CodeForm) {
    const { t } = useTranslation();

    return (
        <ProofDialog
            open={open}
            onClose={onClose}
            title={t('onboarding.actions.verify_mobile')}
            words={(shown) =>
                t('onboarding.contact.code_sent', { mobile: shown })
            }
            contact={mobile}
        >
            <CodeForm {...entry} onCancel={onClose} />
        </ProofDialog>
    );
}

type CodeForm = {
    error?: string;
    checking: boolean;
    onConfirm: (code: string) => void;
} & Sending;

/** Inside the popup, so that what was typed goes when it closes. */
function CodeForm({
    error,
    checking,
    onConfirm,
    onCancel,
    ...sending
}: CodeForm & { onCancel: () => void }) {
    const { t } = useTranslation();
    const typed = useCode(checking);
    const complete = typed.code.length === CODE_LENGTH;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        // The popup stands inside the page's own form, which is not sent.
        event.stopPropagation();

        if (complete && !checking) {
            onConfirm(typed.code);
        }
    };

    return (
        <form onSubmit={submit} className="space-y-6">
            <CodeEntry
                {...typed}
                {...sending}
                error={error}
                checking={checking}
                onComplete={onConfirm}
            />
            <DialogFooter className="gap-2 sm:gap-2">
                <Button type="button" variant="outline" onClick={onCancel}>
                    {t('common.actions.cancel')}
                </Button>
                <Button type="submit" disabled={!complete || checking}>
                    {checking && <Spinner />}
                    {t('onboarding.contact.verify')}
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * Proving a new business email, in a popup (D113, D150): it waits for the link
 * we sent to be opened. The caller closes it once it has been.
 */
export function EmailLinkDialog({
    open,
    onClose,
    email,
    error,
    ...sending
}: {
    open: boolean;
    onClose: () => void;
    email: string;
    error?: string;
} & Sending) {
    const { t } = useTranslation();

    return (
        <ProofDialog
            open={open}
            onClose={onClose}
            title={t('onboarding.actions.verify_email')}
            words={(shown) =>
                t('onboarding.contact.link_sent', { email: shown })
            }
            contact={email}
        >
            <div className="space-y-6">
                <div className="grid justify-items-start gap-3">
                    <p className="bg-muted/50 border-border flex w-full items-center gap-2.5 rounded-lg border p-3 text-sm">
                        <Spinner className="shrink-0" aria-hidden="true" />
                        {t('onboarding.contact.link_waiting')}
                    </p>
                    <InputError message={error} />
                    <SendAgain {...sending} />
                </div>
                <DialogFooter className="gap-2 sm:gap-2">
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('common.actions.cancel')}
                    </Button>
                </DialogFooter>
            </div>
        </ProofDialog>
    );
}

/** One of Banij's own popups: what it is about, then what there is to do. */
function ProofDialog({
    open,
    onClose,
    title,
    words,
    contact,
    children,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    /** The sentence, given what to put where the number or address goes. */
    words: (shown: string) => string;
    contact: string;
    children: ReactNode;
}) {
    const [before, after] = words('|').split('|');

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent
                data-notices="top"
                className="outline-none sm:max-w-md"
                // The boxes take the focus. With none, the popup itself does:
                // not its first button, which would open with a ring round it.
                onOpenAutoFocus={(event) => {
                    const popup = event.currentTarget as HTMLElement;

                    if (popup.querySelector('input') === null) {
                        event.preventDefault();
                        popup.focus();
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {before}
                        <strong className="text-foreground font-medium">
                            {contact}
                        </strong>
                        {after}
                    </DialogDescription>
                </DialogHeader>
                {children}
            </DialogContent>
        </Dialog>
    );
}
