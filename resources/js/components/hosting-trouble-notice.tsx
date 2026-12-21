import { Check, Copy, ServerOff } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslation } from '@/hooks/use-translation';

/** As the server worked it out from the record of every attempt (D93). */
export type HostingTrouble = {
    since: string;
    /** The store is not calling Banij either. */
    silent: boolean;
    /** What the partner sends their hosting company, ready to copy. */
    message: string;
};

/**
 * Banij cannot open a connection to the store's hosting: whose it is to fix,
 * and the message for the partner's host. The message stays on screen to be
 * selected by hand where the browser will not copy.
 */
export default function HostingTroubleNotice({
    trouble,
}: {
    trouble: HostingTrouble;
}) {
    const { t, locale } = useTranslation();
    const [, copy] = useClipboard();
    const [copied, setCopied] = useState(false);

    const onCopy = async () => {
        if (await copy(trouble.message)) {
            setCopied(true);
            toast.success(t('website.connection.hosting.copied'));
        } else {
            toast.error(t('website.connection.hosting.copy_failed'));
        }
    };

    return (
        <Notice
            tone="danger"
            icon={ServerOff}
            title={t('website.connection.hosting.title')}
            data-test="hosting-trouble"
            action={
                <Dialog onOpenChange={() => setCopied(false)}>
                    <DialogTrigger asChild>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            data-test="hosting-message-open"
                        >
                            {t('website.connection.hosting.open')}
                        </Button>
                    </DialogTrigger>
                    <DialogContent className="sm:max-w-xl">
                        <DialogHeader>
                            <DialogTitle>
                                {t('website.connection.hosting.dialog_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('website.connection.hosting.dialog_hint')}
                            </DialogDescription>
                        </DialogHeader>
                        <div
                            className="bg-muted/50 max-h-[50vh] overflow-y-auto rounded-lg border p-4 text-sm leading-6 break-words whitespace-pre-line select-text"
                            data-test="hosting-message"
                        >
                            {trouble.message}
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                onClick={() => void onCopy()}
                                data-test="hosting-message-copy"
                            >
                                {copied ? (
                                    <Check aria-hidden="true" />
                                ) : (
                                    <Copy aria-hidden="true" />
                                )}
                                {t('website.connection.hosting.copy')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            }
        >
            {t(
                trouble.silent
                    ? 'website.connection.hosting.both'
                    : 'website.connection.hosting.one_way',
                { since: new Date(trouble.since).toLocaleString(locale) },
            )}
        </Notice>
    );
}
