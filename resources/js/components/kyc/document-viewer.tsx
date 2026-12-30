import { useState, type ReactNode } from 'react';
import { ExternalLink } from '@/components/icons';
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
 * One KYC document, opened large on the page: the picture, or the PDF in a
 * frame, with "open in a new tab" and whatever the screen adds under it (a
 * reviewer's Accept and Send back). Used where the applicant uploads and where
 * staff review, so the two open a document alike.
 *
 * The file is fetched only while this is open, through the route the caller
 * gives — the one that authorises and records each opening (§7.5).
 */
export default function DocumentViewer({
    open,
    onClose,
    title,
    description,
    badge,
    image,
    url,
    footer,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    /** The file's name and size. */
    description?: string;
    /** Beside the title: its standing in review. */
    badge?: ReactNode;
    /** A picture, shown as one; anything else in a frame. */
    image: boolean;
    url: string;
    footer?: ReactNode;
}) {
    const { t } = useTranslation();
    const [loaded, setLoaded] = useState(false);

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                    setLoaded(false);
                }
            }}
        >
            <DialogContent
                className="flex max-h-[calc(100svh-2rem)] flex-col gap-3 sm:max-w-4xl"
                data-test="kyc-document-viewer"
            >
                <DialogHeader>
                    <DialogTitle className="flex flex-wrap items-center gap-2 pe-8">
                        {title}
                        {badge}
                    </DialogTitle>
                    {description && (
                        <DialogDescription className="truncate">
                            {description}
                        </DialogDescription>
                    )}
                </DialogHeader>

                <div className="bg-muted/40 relative grid min-h-64 flex-1 place-items-center overflow-auto rounded-lg border">
                    {!loaded && (
                        <Spinner className="text-muted-foreground absolute size-6" />
                    )}
                    {open &&
                        (image ? (
                            <img
                                src={url}
                                alt={title}
                                onLoad={() => setLoaded(true)}
                                className="max-h-[65svh] w-auto object-contain"
                            />
                        ) : (
                            <iframe
                                src={url}
                                title={title}
                                onLoad={() => setLoaded(true)}
                                className="h-[65svh] w-full rounded-lg"
                            />
                        ))}
                </div>

                <DialogFooter className="flex-wrap items-center gap-2 sm:justify-between">
                    <Button variant="ghost" size="sm" asChild>
                        <a href={url} target="_blank" rel="noreferrer">
                            <ExternalLink
                                className="size-4"
                                aria-hidden="true"
                            />
                            {t('kyc.review_ui.open_new_tab')}
                        </a>
                    </Button>
                    {footer && (
                        <div className="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:*:flex-1">
                            {footer}
                        </div>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
