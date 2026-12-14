import { router } from '@inertiajs/react';
import { useState } from 'react';
import ChoiceGroup from '@/components/forms/choice-group';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import MoneyInput from '@/components/money-input';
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
import type { Money } from '@/lib/money';
import type { BulkResult } from '@/pages/admin/orders/order-bulk-actions';
import { delivery as bulkDelivery } from '@/routes/admin/orders/bulk';

/** What the list offers for recording one outcome on many orders (D60). */
export type BulkDeliveryOptions = {
    outcomes: string[];
    responsibilities: string[];
    /** Outcomes where the parcel did not stay with the customer, so someone bears the charges. */
    undelivered: string[];
};

type PartialKind = 'paid_delivery' | 'none' | 'all';

/**
 * Record the same delivery outcome for every selected order (D60, D55 amended
 * 2026-12-14): out for delivery, delivered, partially delivered or failed.
 *
 * The server records each order on its own, exactly as the order's own
 * delivery modal does, and answers with what was recorded and what was refused
 * and why. Nothing here computes money; the amounts entered are what each
 * customer paid, and the server works out the rest.
 */
export default function BulkDeliveryOutcomeDialog({
    ids,
    orders = [],
    options,
    onClose,
    onDone,
}: {
    ids: string[];
    /** The selected orders, for an amount each when part of the money was paid. */
    orders?: { id: string; reference: string; total: Money }[];
    options: BulkDeliveryOptions;
    onClose: () => void;
    onDone: (result: BulkResult) => void;
}) {
    const { t } = useTranslation();
    const [outcome, setOutcome] = useState(options.outcomes[0] ?? '');
    const [responsibility, setResponsibility] = useState('');
    const [partialKind, setPartialKind] =
        useState<PartialKind>('paid_delivery');
    const [amounts, setAmounts] = useState<Record<string, string>>({});
    const [remarks, setRemarks] = useState('');
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const partial = outcome === 'partially_delivered';
    const keptNothing =
        partial && (partialKind === 'none' || partialKind === 'paid_delivery');
    const keptAll = partial && partialKind === 'all';
    const failed = outcome === 'failed_delivery';
    // Kept everything but paid less: the difference comes out of the Partner's
    // profit (D55), so nobody is asked who pays.
    const undelivered =
        keptNothing || (!partial && options.undelivered.includes(outcome));
    const needsAmounts = partial && partialKind !== 'paid_delivery';
    const amountsGiven =
        !needsAmounts || ids.every((id) => (amounts[id] ?? '').trim() !== '');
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
                // Always waiting for the parcel to come back (D55, amended 2026-12-14).
                return_status: failed || keptNothing ? 'pending' : null,
                partial_kind: partial ? partialKind : null,
                amounts: needsAmounts ? amounts : {},
                remarks: remarks.trim() || null,
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (failedFields) => setErrors(failedFields),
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
                className="sm:max-w-lg"
                data-test="bulk-delivery-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('delivery_outcome.bulk.heading')}
                    </DialogTitle>
                    <DialogDescription>
                        {ids.length === 1
                            ? t('delivery_outcome.bulk.selected_one')
                            : t('delivery_outcome.bulk.selected', { count })}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-5">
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
                        {failed && (
                            <p
                                className="text-muted-foreground text-xs"
                                data-test="bulk-delivery-return-pending"
                            >
                                {t('delivery_outcome.bulk.waits_for_return')}
                            </p>
                        )}
                    </div>

                    {partial && (
                        <div
                            className="space-y-3"
                            data-test="bulk-partial-kind"
                        >
                            <ChoiceGroup<PartialKind>
                                name="bulk_partial_kind"
                                label={t('delivery_outcome.bulk.kept')}
                                columns={1}
                                value={partialKind}
                                onChange={setPartialKind}
                                choices={[
                                    {
                                        value: 'paid_delivery',
                                        label: t(
                                            'delivery_outcome.bulk.kept_none_paid_delivery',
                                        ),
                                    },
                                    {
                                        value: 'none',
                                        label: t(
                                            'delivery_outcome.bulk.kept_none_paid_less',
                                        ),
                                    },
                                    {
                                        value: 'all',
                                        label: t(
                                            'delivery_outcome.bulk.kept_all',
                                        ),
                                    },
                                ]}
                            />
                            <p className="text-muted-foreground text-xs">
                                {t('delivery_outcome.bulk.kept_some')}
                            </p>

                            {needsAmounts && (
                                <div className="min-w-0 space-y-2">
                                    <span className="block text-sm font-medium">
                                        {t('delivery_outcome.bulk.amount_paid')}
                                    </span>
                                    <ul
                                        className="divide-border max-h-56 divide-y overflow-y-auto rounded-lg border"
                                        data-test="bulk-amounts"
                                    >
                                        {ids.map((id) => {
                                            const order = orders.find(
                                                (row) => row.id === id,
                                            );

                                            return (
                                                <li
                                                    key={id}
                                                    className="flex items-center gap-3 px-3 py-2.5"
                                                >
                                                    <span className="min-w-0 flex-1 text-sm">
                                                        <span className="block truncate font-mono text-xs font-medium">
                                                            {order?.reference ??
                                                                id}
                                                        </span>
                                                        {order && (
                                                            <span className="text-muted-foreground text-xs tabular-nums">
                                                                {
                                                                    order.total
                                                                        .formatted
                                                                }
                                                            </span>
                                                        )}
                                                    </span>
                                                    <MoneyInput
                                                        id={`bulk-amount-${id}`}
                                                        name={`amounts[${id}]`}
                                                        label={t(
                                                            'delivery_outcome.bulk.amount_for',
                                                            {
                                                                order:
                                                                    order?.reference ??
                                                                    id,
                                                            },
                                                        )}
                                                        value={
                                                            amounts[id] ?? ''
                                                        }
                                                        onChange={(value) =>
                                                            setAmounts({
                                                                ...amounts,
                                                                [id]: value,
                                                            })
                                                        }
                                                        error={
                                                            errors[
                                                                `amounts.${id}`
                                                            ]
                                                        }
                                                        className="w-32 shrink-0 [&_label]:sr-only"
                                                    />
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </div>
                            )}
                        </div>
                    )}

                    {undelivered && (
                        <div className="grid gap-1.5">
                            <ChoiceGroup
                                name="bulk_responsibility"
                                label={
                                    partial && partialKind === 'paid_delivery'
                                        ? t(
                                              'delivery_outcome.ui.who_pays_return',
                                          )
                                        : t(
                                              'delivery_outcome.ui.responsibility',
                                          )
                                }
                                value={responsibility}
                                onChange={setResponsibility}
                                choices={options.responsibilities.map(
                                    (party) => ({
                                        value: party,
                                        label: t(
                                            `status.charge_party.${party}`,
                                        ),
                                    }),
                                )}
                            />
                            <p className="text-muted-foreground text-xs">
                                {t('delivery_outcome.bulk.return_charge_each')}
                            </p>
                            <InputError message={errors.responsibility} />
                        </div>
                    )}

                    <div className="grid gap-1.5">
                        <Label htmlFor="bulk-delivery-remarks">
                            {keptAll
                                ? t('delivery_outcome.bulk.reason')
                                : t('delivery_outcome.bulk.note')}
                        </Label>
                        <Textarea
                            id="bulk-delivery-remarks"
                            value={remarks}
                            onChange={(event) => setRemarks(event.target.value)}
                            maxLength={2000}
                            rows={2}
                        />
                        <InputError message={errors.remarks} />
                    </div>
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
                            (undelivered && responsibility === '') ||
                            !amountsGiven ||
                            (keptAll && remarks.trim() === '')
                        }
                        data-test="bulk-delivery-apply"
                    >
                        {processing && <Spinner />}
                        {processing
                            ? t('orders.admin.bulk.applying')
                            : ids.length === 1
                              ? t('delivery_outcome.bulk.apply_one')
                              : t('delivery_outcome.bulk.apply', { count })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
