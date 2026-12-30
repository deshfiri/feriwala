import { useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Ban } from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import ReasonTextarea from '@/components/forms/reason-textarea';
import InputError from '@/components/input-error';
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
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * "Cancel order" for the business's own order while it is still confirmed,
 * never once Banij starts processing it
 * (D34, amended 2026-12-13): a reason, then "Are you sure?". The same button
 * sits on the order's page and in the order list's quick view. The server
 * checks again that the order may still be cancelled.
 */
export default function PartnerCancelOrder({
    url,
    size = 'sm',
    className,
    help,
    reasons = 'store',
}: {
    url: string;
    size?: 'sm' | 'default';
    className?: string;
    /** What cancelling does here; the storefront order's words otherwise. */
    help?: string;
    /** Which ready-made reasons fit: a storefront order's, or stock bought from Banij. */
    reasons?: 'store' | 'wholesale';
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <>
            <Button
                type="button"
                variant="destructive"
                size={size}
                className={cn(className)}
                onClick={() => setOpen(true)}
                data-test="cancel-order"
            >
                <Ban aria-hidden="true" />
                {t('store_orders.cancel')}
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (!next && !form.processing) {
                        setOpen(false);
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>
                            {t('store_orders.cancel_title')}
                        </DialogTitle>
                        <DialogDescription>
                            {help ?? t('store_orders.cancel_help')}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={submit} className="space-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="cancel-reason">
                                {t('store_orders.cancel_reason')}
                            </Label>
                            <ReasonTextarea
                                context={
                                    reasons === 'wholesale'
                                        ? 'partner_wholesale_cancel'
                                        : 'partner_order_cancel'
                                }
                                id="cancel-reason"
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                                maxLength={1000}
                            />
                            <InputError message={form.errors.reason} />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setOpen(false)}
                                disabled={form.processing}
                            >
                                {t('store_orders.cancel_keep')}
                            </Button>
                            <ConfirmButton
                                type="submit"
                                variant="destructive"
                                disabled={
                                    form.processing ||
                                    form.data.reason.trim() === ''
                                }
                                data-test="confirm-cancel"
                            >
                                {t('store_orders.cancel')}
                            </ConfirmButton>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
