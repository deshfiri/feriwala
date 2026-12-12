import { Form } from '@inertiajs/react';
import type {
    AddressFormAction,
    AddressRow,
} from '@/components/address-book/types';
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
 * Confirm taking an address out of the book: deleting it on the Partner's
 * screen, archiving it on the Vendor's. Shared by both address screens — see
 * {@link AddressDialog} for why.
 */
export default function ArchiveAddressDialog({
    open,
    onOpenChange,
    address,
    form,
    confirmKey = 'address.archive_confirm',
    actionKey = 'address.actions.archive',
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    address: AddressRow | null;
    form: AddressFormAction | null;
    /** The question asked, and the button's word, as translation keys. */
    confirmKey?: string;
    actionKey?: string;
}) {
    const { t } = useTranslation();

    if (address === null || form === null) {
        return null;
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{address.contact_name}</DialogTitle>
                    <DialogDescription>{t(confirmKey)}</DialogDescription>
                </DialogHeader>

                <Form
                    {...form}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                >
                    {({ processing }) => (
                        <DialogFooter className="gap-2 sm:gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => onOpenChange(false)}
                            >
                                {t('address.actions.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                variant="destructive"
                                disabled={processing}
                            >
                                {processing && <Spinner />}
                                {t(actionKey)}
                            </Button>
                        </DialogFooter>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
