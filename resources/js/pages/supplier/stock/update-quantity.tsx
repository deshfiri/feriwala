import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { Lock, Pencil } from '@/components/icons';
import FormField from '@/components/forms/form-field';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { useRestriction } from '@/lib/restrictions';
import { store } from '@/routes/supplier/stock/updates';

export type StockOffer = {
    id: string;
    product_name: string;
    available_quantity: number;
    /** Held for Banij's orders: reserved, and committed to an order. */
    reserved_quantity: number;
};

/**
 * Asks for the stock the vendor holds, and a note, in a pop-up. Only on a
 * product's own page (owner, 2026-12-26). Locked while staff restrict stock
 * management (D137); the server refuses it either way.
 */
export default function UpdateQuantity({ offer }: { offer: StockOffer }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const stockLocked = useRestriction('stock_management') !== null;

    if (stockLocked) {
        return (
            <Button
                variant="outline"
                size="sm"
                disabled
                data-test="restricted-action"
            >
                <Lock aria-hidden="true" />
                {t('supplier.stock.update')}
            </Button>
        );
    }

    return (
        <>
            <Button variant="outline" size="sm" onClick={() => setOpen(true)}>
                <Pencil aria-hidden="true" />
                {t('supplier.stock.update')}
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('supplier.stock.update')}</DialogTitle>
                        <DialogDescription>
                            {offer.product_name}
                        </DialogDescription>
                    </DialogHeader>

                    <Form
                        {...store.form(offer.id)}
                        resetOnSuccess
                        options={{ preserveScroll: true }}
                        onSuccess={() => setOpen(false)}
                        className="grid gap-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormField
                                    label={t('supplier.stock.quantity')}
                                    description={
                                        offer.reserved_quantity > 0
                                            ? t('supplier.stock.held_help', {
                                                  count: String(
                                                      offer.reserved_quantity,
                                                  ),
                                              })
                                            : undefined
                                    }
                                    error={errors.quantity}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            type="number"
                                            min={offer.reserved_quantity}
                                            name="quantity"
                                            defaultValue={
                                                offer.available_quantity +
                                                offer.reserved_quantity
                                            }
                                            required
                                            placeholder="0"
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('supplier.stock.note')}
                                    error={errors.note}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="note"
                                            placeholder={t('placeholder.note')}
                                        />
                                    )}
                                </FormField>

                                <DialogFooter className="gap-2 sm:gap-2">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setOpen(false)}
                                    >
                                        {t('common.actions.cancel')}
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {processing && <Spinner />}
                                        {t('supplier.stock.submit')}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </>
    );
}
