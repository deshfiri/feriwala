import { Form } from '@inertiajs/react';
import { useState } from 'react';
import PartnerStockTransferController from '@/actions/App/Http/Controllers/Admin/PartnerStockTransferController';
import ReasonTextarea from '@/components/forms/reason-textarea';
import NativeSelect from '@/components/forms/native-select';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { PartnerStockPlace, WarehouseOption } from '@/types/inventory';

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Move a Partner's free units from one Banij warehouse to another.
 *
 * The free figures are a guide only: the server counts the lots again under
 * the Partner's stock lock and refuses a move they cannot cover, whatever this
 * dialog believed.
 */
export default function TransferPartnerStockDialog({
    itemId,
    sources,
    destinations,
    open,
    onClose,
}: {
    itemId: string;
    /** Known warehouses holding free units of this row. */
    sources: (PartnerStockPlace & { warehouse: WarehouseOption })[];
    /** Active warehouses units may be moved to. */
    destinations: WarehouseOption[];
    open: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [from, setFrom] = useState(sources[0]?.warehouse.id ?? '');

    const source = sources.find((place) => place.warehouse.id === from);
    const targets = destinations.filter((warehouse) => warehouse.id !== from);

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('inventory.partner_stock.transfer.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('inventory.partner_stock.transfer.description')}
                    </DialogDescription>
                </DialogHeader>

                <Form
                    {...PartnerStockTransferController.store.form(itemId)}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    resetOnSuccess
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="transfer-from">
                                    {t('inventory.partner_stock.transfer.from')}
                                </Label>
                                <NativeSelect
                                    id="transfer-from"
                                    name="from"
                                    required
                                    value={from}
                                    onChange={(event) =>
                                        setFrom(event.target.value)
                                    }
                                >
                                    {sources.map((place) => (
                                        <option
                                            key={place.warehouse.id}
                                            value={place.warehouse.id}
                                        >
                                            {t(
                                                'inventory.partner_stock.transfer.from_option',
                                                {
                                                    name: place.warehouse.name,
                                                    code: place.warehouse.code,
                                                    count: place.free,
                                                },
                                            )}
                                        </option>
                                    ))}
                                </NativeSelect>
                                <InputError message={errors.from} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="transfer-to">
                                    {t('inventory.partner_stock.transfer.to')}
                                </Label>
                                <NativeSelect
                                    key={from}
                                    id="transfer-to"
                                    name="to"
                                    required
                                    defaultValue=""
                                >
                                    <option value="" disabled>
                                        {t(
                                            'inventory.partner_stock.transfer.choose',
                                        )}
                                    </option>
                                    {targets.map((warehouse) => (
                                        <option
                                            key={warehouse.id}
                                            value={warehouse.id}
                                        >
                                            {warehouse.name} ({warehouse.code})
                                        </option>
                                    ))}
                                </NativeSelect>
                                <InputError message={errors.to} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="transfer-quantity">
                                    {t(
                                        'inventory.partner_stock.transfer.quantity',
                                    )}
                                </Label>
                                <Input
                                    id="transfer-quantity"
                                    name="quantity"
                                    type="number"
                                    inputMode="numeric"
                                    min={1}
                                    max={source?.free ?? 1}
                                    step={1}
                                    required
                                    placeholder="0"
                                />
                                <InputError message={errors.quantity} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="transfer-reason">
                                    {t(
                                        'inventory.partner_stock.transfer.reason',
                                    )}
                                </Label>
                                <ReasonTextarea
                                    context="stock"
                                    id="transfer-reason"
                                    name="reason"
                                    rows={3}
                                    minLength={10}
                                    maxLength={1000}
                                    required
                                    className={controlClass}
                                />
                                <p className="text-muted-foreground text-xs">
                                    {t(
                                        'inventory.partner_stock.transfer.reason_help',
                                    )}
                                </p>
                                <InputError message={errors.reason} />
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={onClose}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t(
                                        'inventory.partner_stock.transfer.submit',
                                    )}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
