import { router } from '@inertiajs/react';
import { PackageCheck } from 'lucide-react';
import { useState } from 'react';
import Textarea from '@/components/forms/textarea';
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
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { BulkResult } from '@/pages/admin/orders/order-bulk-actions';
import { delivery as bulkDelivery } from '@/routes/admin/orders/bulk';

/** What the list offers for recording one outcome on many orders (D60). */
export type BulkDeliveryOptions = {
    outcomes: string[];
    responsibilities: string[];
    /** Outcomes where the parcel did not stay with the customer, so someone bears the charges. */
    undelivered: string[];
};

/**
 * Record the same delivery outcome for every selected order (D60) — a
 * courier's daily delivered list, or the parcels it brought back.
 *
 * The server records each order on its own, exactly as the order's own
 * delivery modal does, and answers with what was recorded and what was refused
 * and why. Nothing here computes money: a delivered COD order collected its
 * full amount and a failed one nothing; anything else is recorded on the order.
 */
export default function BulkDeliveryOutcomeDialog({
    ids,
    options,
    onClose,
    onDone,
}: {
    ids: string[];
    options: BulkDeliveryOptions;
    onClose: () => void;
    onDone: (result: BulkResult) => void;
}) {
    const { t } = useTranslation();
    const [outcome, setOutcome] = useState(options.outcomes[0] ?? '');
    const [responsibility, setResponsibility] = useState('');
    const [returnConfirmed, setReturnConfirmed] = useState(false);
    const [remarks, setRemarks] = useState('');
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const undelivered = options.undelivered.includes(outcome);
    const count = String(ids.length);

    const submit = () => {
        // One request at a time: a second click while it runs sends nothing.
        if (processing || outcome === '') {
            return;
        }

        let received: BulkResult | null = null;

        router.post(
            bulkDelivery.url(),
            {
                orders: ids,
                outcome,
                responsibility: undelivered ? responsibility || null : null,
                return_status:
                    outcome === 'failed_delivery'
                        ? returnConfirmed
                            ? 'confirmed'
                            : 'pending'
                        : null,
                remarks: remarks.trim() || null,
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (failed) => setErrors(failed),
                onFlash: (flash) => {
                    const result = flash.bulk_result as
                        | Omit<BulkResult, 'kind'>
                        | undefined;

                    received = result ? { kind: 'delivery', ...result } : null;
                },
                onSuccess: () => {
                    if (received) {
                        onDone(received);
                    } else {
                        onClose();
                    }
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !processing && onClose()}>
            <DialogContent
                className="sm:max-w-md"
                data-test="bulk-delivery-dialog"
            >
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <PackageCheck className="size-5" aria-hidden="true" />
                        {t('delivery_outcome.bulk.title', { count })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('delivery_outcome.bulk.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="grid gap-1.5">
                        <Label htmlFor="bulk-delivery-outcome">
                            {t('delivery_outcome.ui.new_status')}
                        </Label>
                        <NativeSelect
                            id="bulk-delivery-outcome"
                            value={outcome}
                            onChange={(event) => setOutcome(event.target.value)}
                        >
                            {options.outcomes.map((value) => (
                                <option key={value} value={value}>
                                    {t(`status.delivery_outcome.${value}`)}
                                </option>
                            ))}
                        </NativeSelect>
                        <InputError message={errors.outcome} />
                    </div>

                    {undelivered && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="bulk-delivery-responsibility">
                                {t('delivery_outcome.ui.responsibility')}
                            </Label>
                            <NativeSelect
                                id="bulk-delivery-responsibility"
                                value={responsibility}
                                onChange={(event) =>
                                    setResponsibility(event.target.value)
                                }
                            >
                                <option value="">
                                    {t('delivery_outcome.ui.choose')}
                                </option>
                                {options.responsibilities.map((value) => (
                                    <option key={value} value={value}>
                                        {t(
                                            `status.charge_responsibility.${value}`,
                                        )}
                                    </option>
                                ))}
                            </NativeSelect>
                            <p className="text-muted-foreground text-xs">
                                {t('delivery_outcome.bulk.responsibility_help')}
                            </p>
                            <InputError message={errors.responsibility} />
                        </div>
                    )}

                    {outcome === 'failed_delivery' && (
                        <label className="flex items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                className="mt-0.5"
                                checked={returnConfirmed}
                                onChange={(event) =>
                                    setReturnConfirmed(event.target.checked)
                                }
                                data-test="bulk-delivery-return-confirmed"
                            />
                            {t('delivery_outcome.bulk.return_confirmed')}
                        </label>
                    )}

                    <p
                        className="text-muted-foreground text-xs"
                        data-test="bulk-delivery-note"
                    >
                        {t(
                            outcome === 'delivered'
                                ? 'delivery_outcome.bulk.delivered_note'
                                : undelivered
                                  ? 'delivery_outcome.bulk.undelivered_note'
                                  : 'delivery_outcome.bulk.other_note',
                        )}
                    </p>

                    <Textarea
                        value={remarks}
                        onChange={(event) => setRemarks(event.target.value)}
                        placeholder={t('delivery_outcome.ui.remarks')}
                        aria-label={t('delivery_outcome.ui.remarks')}
                        maxLength={2000}
                        rows={2}
                    />
                </div>

                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={onClose}
                        disabled={processing}
                    >
                        {t('common.actions.cancel')}
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={
                            processing ||
                            outcome === '' ||
                            (undelivered && responsibility === '')
                        }
                        data-test="bulk-delivery-apply"
                    >
                        {processing && <Spinner />}
                        {processing
                            ? t('orders.admin.bulk.applying')
                            : t('delivery_outcome.bulk.apply', { count })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
