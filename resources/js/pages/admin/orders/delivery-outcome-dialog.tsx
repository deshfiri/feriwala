import { useForm, useHttp } from '@inertiajs/react';
import { Truck } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import Notice from '@/components/notice';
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
import type { Money } from '@/lib/money';
import OrderDeliveryOutcomeController from '@/actions/App/Http/Controllers/Admin/OrderDeliveryOutcomeController';

type Option = { value: string; label: string };

export type DeliveryPanel = {
    can_record: boolean;
    delivery_status: Option;
    payment_method: 'cod' | 'online';
    original_cod: Money;
    original_delivery: Money;
    return_percent: string;
    outcomes: Option[];
    responsibilities: Option[];
    /** The order's lines, for a partial delivery's kept quantities (D65). */
    lines?: {
        id: string;
        product: string;
        variant: string | null;
        quantity: number;
    }[];
};

type PreviewCharge = {
    kind: string;
    kind_label: string;
    party: string;
    party_label: string;
    amount: Money;
};

/** What the preview is asked about: the form, without the evidence file. */
type PreviewPayload = {
    outcome: string;
    collected_cod: string;
    adjustment_reason: string;
    delivery_charge_collected: string;
    return_status: string;
    responsibility: string;
    split: Record<string, string>;
    courier_reference: string;
    remarks: string;
    kept: Record<string, string>;
};

type Preview = {
    valid: boolean;
    message: string | null;
    charges?: PreviewCharge[];
    return_charge_payable?: boolean;
    preview?: Record<string, Money | null>;
};

/** The outcomes where the customer did not keep the goods (D55). */
const NOT_KEPT = [
    'partially_delivered',
    'delivery_charge_collected',
    'failed_delivery',
    'return_in_progress',
    'returned',
];

const PARTIES = ['partner', 'banij', 'customer', 'courier'] as const;

/** The settlement figures, in the order staff read them. */
const PREVIEW_ROWS = [
    'total_collected',
    'product_cost',
    'delivery_charge',
    'return_charge',
    'cod_charge',
    'gateway_fee',
    'other_charges',
    'cod_adjustment',
    'customer_refund',
    'partner_profit',
    'partner_payable',
    'pending_deductions',
    'final_settlement',
] as const;

/**
 * Update delivery status (D55): staff confirm what happened to a shipped order
 * and what it cost, and see the whole settlement before confirming.
 *
 * Only the fields that apply to the chosen status are shown. Every figure in
 * the preview comes from the server, which works the settlement out again when
 * it is saved: the browser never computes money.
 */
export default function DeliveryOutcomeDialog({
    orderId,
    panel,
}: {
    orderId: string;
    panel: DeliveryPanel;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewing, setPreviewing] = useState(false);
    const sequence = useRef(0);
    const cod = panel.payment_method === 'cod';

    const form = useForm<{
        outcome: string;
        collected_cod: string;
        adjustment_reason: string;
        delivery_charge_collected: string;
        return_status: string;
        responsibility: string;
        split: Record<string, string>;
        courier_reference: string;
        remarks: string;
        kept: Record<string, string>;
        evidence: File | null;
    }>({
        outcome: '',
        collected_cod: '',
        adjustment_reason: '',
        delivery_charge_collected: '',
        return_status: 'pending',
        responsibility: '',
        split: {},
        courier_reference: '',
        remarks: '',
        kept: {},
        evidence: null,
    });
    const http = useHttp<PreviewPayload, Preview>({
        outcome: '',
        collected_cod: '',
        adjustment_reason: '',
        delivery_charge_collected: '',
        return_status: '',
        responsibility: '',
        split: {},
        courier_reference: '',
        remarks: '',
        kept: {},
    });

    const outcome = form.data.outcome;
    const delivered = outcome === 'delivered';
    // A partial delivery (D65): the customer kept some units and paid for them.
    const partial = outcome === 'partially_delivered';
    const lines = panel.lines ?? [];
    // Every line answered before a partial delivery can be confirmed.
    const keptAnswered =
        !partial ||
        lines.every((line) => (form.data.kept[line.id] ?? '') !== '');
    const notKept = NOT_KEPT.includes(outcome);
    const fixedReturn =
        outcome === 'returned'
            ? 'confirmed'
            : outcome === 'return_in_progress'
              ? 'pending'
              : null;

    // What the server needs to work the settlement out: the form, without the file.
    const payload = useMemo((): PreviewPayload => {
        const data = form.data;

        return {
            outcome: data.outcome,
            collected_cod:
                (delivered || partial) && cod ? data.collected_cod : '',
            adjustment_reason:
                delivered || partial ? data.adjustment_reason : '',
            delivery_charge_collected:
                notKept && !partial && cod
                    ? data.delivery_charge_collected
                    : '',
            return_status: notKept ? (fixedReturn ?? data.return_status) : '',
            responsibility: data.responsibility,
            split: data.responsibility === 'shared' ? data.split : {},
            courier_reference: data.courier_reference,
            remarks: data.remarks,
            // Only the lines answered so far; the server says what is missing.
            kept: partial
                ? Object.fromEntries(
                      Object.entries(data.kept).filter(
                          ([, value]) => value !== '',
                      ),
                  )
                : {},
        };
    }, [form.data, delivered, partial, notKept, cod, fixedReturn]);

    // Ask the server what confirming would do, a moment after the last change.
    useEffect(() => {
        if (!open || outcome === '') {
            setPreview(null);

            return;
        }

        const ticket = ++sequence.current;
        const timer = window.setTimeout(() => {
            setPreviewing(true);
            http.transform(() => payload);
            http.submit(OrderDeliveryOutcomeController.preview(orderId))
                .then((answer) => {
                    if (ticket === sequence.current) {
                        setPreview(answer);
                    }
                })
                .catch(() => {
                    if (ticket === sequence.current) {
                        setPreview(null);
                    }
                })
                .finally(() => {
                    if (ticket === sequence.current) {
                        setPreviewing(false);
                    }
                });
        }, 400);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [payload, open, orderId]);

    const close = () => {
        if (form.processing) {
            return;
        }

        setOpen(false);
        form.reset();
        form.clearErrors();
        setPreview(null);
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform(() => ({ ...payload, evidence: form.data.evidence }));
        form.submit(OrderDeliveryOutcomeController.store(orderId), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => close(),
        });
    };

    const errors = form.errors as Record<string, string | undefined>;
    const charges = preview?.charges ?? [];

    return (
        <>
            <Button
                type="button"
                variant="outline"
                onClick={() => setOpen(true)}
            >
                <Truck aria-hidden />
                {t('delivery_outcome.ui.open')}
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => (next ? setOpen(true) : close())}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                    <form onSubmit={submit} className="space-y-5">
                        <DialogHeader>
                            <DialogTitle>
                                {t('delivery_outcome.ui.title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('delivery_outcome.ui.current', {
                                    status: panel.delivery_status.label,
                                })}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <FormField
                                label={t('delivery_outcome.ui.new_status')}
                                error={errors.outcome}
                                required
                            >
                                {(field) => (
                                    <NativeSelect
                                        {...field}
                                        value={outcome}
                                        onChange={(event) =>
                                            form.setData(
                                                'outcome',
                                                event.target.value,
                                            )
                                        }
                                    >
                                        <option value="">
                                            {t('delivery_outcome.ui.choose')}
                                        </option>
                                        {panel.outcomes.map((option) => (
                                            <option
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                )}
                            </FormField>

                            <FormField
                                label={t(
                                    'delivery_outcome.ui.courier_reference',
                                )}
                                error={errors.courier_reference}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        value={form.data.courier_reference}
                                        onChange={(event) =>
                                            form.setData(
                                                'courier_reference',
                                                event.target.value,
                                            )
                                        }
                                    />
                                )}
                            </FormField>
                        </div>

                        {!cod && outcome !== '' && (
                            <Notice tone="info" inset>
                                {t('delivery_outcome.ui.online_note')}
                            </Notice>
                        )}

                        {partial && !cod && (
                            <Notice tone="info" inset>
                                {t('delivery_outcome.ui.partial_online_refund')}
                            </Notice>
                        )}

                        {partial && lines.length > 0 && (
                            <div className="space-y-2" data-test="partial-kept">
                                <p className="text-sm font-medium">
                                    {t('delivery_outcome.ui.kept_title')}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {t('delivery_outcome.ui.kept_help')}
                                </p>
                                <div className="divide-border divide-y rounded-lg border">
                                    {lines.map((line) => (
                                        <div
                                            key={line.id}
                                            className="flex items-center justify-between gap-3 px-3 py-2 text-sm"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate font-medium">
                                                    {line.product}
                                                </p>
                                                <p className="text-muted-foreground text-xs">
                                                    {line.variant &&
                                                        `${line.variant} · `}
                                                    {t(
                                                        'delivery_outcome.ui.kept_sent',
                                                        {
                                                            count: String(
                                                                line.quantity,
                                                            ),
                                                        },
                                                    )}
                                                </p>
                                            </div>
                                            <Input
                                                type="number"
                                                min={0}
                                                max={line.quantity}
                                                inputMode="numeric"
                                                aria-label={t(
                                                    'delivery_outcome.ui.kept_label',
                                                    { product: line.product },
                                                )}
                                                className="w-20 text-right"
                                                value={
                                                    form.data.kept[line.id] ??
                                                    ''
                                                }
                                                onChange={(event) =>
                                                    form.setData('kept', {
                                                        ...form.data.kept,
                                                        [line.id]:
                                                            event.target.value,
                                                    })
                                                }
                                            />
                                        </div>
                                    ))}
                                </div>
                                <InputError message={errors.kept} />
                            </div>
                        )}

                        {(delivered || partial) && cod && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-1 text-sm">
                                    <p className="text-muted-foreground">
                                        {t('delivery_outcome.ui.original_cod')}
                                    </p>
                                    <MoneyAmount
                                        amount={panel.original_cod}
                                        direction="neutral"
                                    />
                                </div>
                                <MoneyInput
                                    id="collected_cod"
                                    name="collected_cod"
                                    label={t(
                                        partial
                                            ? 'delivery_outcome.ui.collected_partial'
                                            : 'delivery_outcome.ui.collected_cod',
                                    )}
                                    value={form.data.collected_cod}
                                    onChange={(value) =>
                                        form.setData('collected_cod', value)
                                    }
                                    helpText={t(
                                        partial
                                            ? 'delivery_outcome.ui.collected_partial_help'
                                            : 'delivery_outcome.ui.collected_cod_help',
                                    )}
                                    error={errors.collected_cod}
                                />
                                <FormField
                                    label={t(
                                        'delivery_outcome.ui.adjustment_reason',
                                    )}
                                    error={errors.adjustment_reason}
                                    className="sm:col-span-2"
                                >
                                    {(field) => (
                                        <Textarea
                                            {...field}
                                            rows={2}
                                            value={form.data.adjustment_reason}
                                            onChange={(event) =>
                                                form.setData(
                                                    'adjustment_reason',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    )}
                                </FormField>
                            </div>
                        )}

                        {notKept && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-1 text-sm">
                                    <p className="text-muted-foreground">
                                        {t(
                                            'delivery_outcome.ui.original_delivery',
                                        )}
                                    </p>
                                    <MoneyAmount
                                        amount={panel.original_delivery}
                                        direction="neutral"
                                    />
                                    <p className="text-muted-foreground">
                                        {t('delivery_outcome.ui.acceptance')}:{' '}
                                        {t(
                                            partial
                                                ? 'status.product_acceptance.partial'
                                                : 'status.product_acceptance.refused',
                                        )}
                                    </p>
                                </div>

                                {cod && !partial && (
                                    <MoneyInput
                                        id="delivery_charge_collected"
                                        name="delivery_charge_collected"
                                        label={t(
                                            'delivery_outcome.ui.delivery_collected',
                                        )}
                                        value={
                                            form.data.delivery_charge_collected
                                        }
                                        onChange={(value) =>
                                            form.setData(
                                                'delivery_charge_collected',
                                                value,
                                            )
                                        }
                                        error={errors.delivery_charge_collected}
                                    />
                                )}

                                <FormField
                                    label={t(
                                        'delivery_outcome.ui.return_status',
                                        {
                                            percent: panel.return_percent,
                                        },
                                    )}
                                    error={errors.return_status}
                                >
                                    {(field) => (
                                        <NativeSelect
                                            {...field}
                                            disabled={fixedReturn !== null}
                                            value={
                                                fixedReturn ??
                                                form.data.return_status
                                            }
                                            onChange={(event) =>
                                                form.setData(
                                                    'return_status',
                                                    event.target.value,
                                                )
                                            }
                                        >
                                            <option value="pending">
                                                {t(
                                                    'status.return_progress.pending',
                                                )}
                                            </option>
                                            <option value="confirmed">
                                                {t(
                                                    'status.return_progress.confirmed',
                                                )}
                                            </option>
                                        </NativeSelect>
                                    )}
                                </FormField>

                                <FormField
                                    label={t(
                                        'delivery_outcome.ui.responsibility',
                                    )}
                                    error={errors.responsibility}
                                    description={t(
                                        'delivery_outcome.ui.responsibility_help',
                                    )}
                                >
                                    {(field) => (
                                        <NativeSelect
                                            {...field}
                                            value={form.data.responsibility}
                                            onChange={(event) =>
                                                form.setData(
                                                    'responsibility',
                                                    event.target.value,
                                                )
                                            }
                                        >
                                            <option value="">
                                                {t(
                                                    'delivery_outcome.ui.choose',
                                                )}
                                            </option>
                                            {panel.responsibilities.map(
                                                (option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ),
                                            )}
                                        </NativeSelect>
                                    )}
                                </FormField>

                                {form.data.responsibility === 'shared' &&
                                    PARTIES.map((party) => (
                                        <MoneyInput
                                            key={party}
                                            id={`split_${party}`}
                                            name={`split[${party}]`}
                                            label={t(
                                                `status.charge_party.${party}`,
                                            )}
                                            value={form.data.split[party] ?? ''}
                                            onChange={(value) =>
                                                form.setData('split', {
                                                    ...form.data.split,
                                                    [party]: value,
                                                })
                                            }
                                        />
                                    ))}
                            </div>
                        )}

                        {outcome !== '' && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    label={t('delivery_outcome.ui.remarks')}
                                    error={errors.remarks}
                                >
                                    {(field) => (
                                        <Textarea
                                            {...field}
                                            rows={2}
                                            value={form.data.remarks}
                                            onChange={(event) =>
                                                form.setData(
                                                    'remarks',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('delivery_outcome.ui.evidence')}
                                    error={errors.evidence}
                                    description={t(
                                        'delivery_outcome.ui.evidence_help',
                                    )}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            type="file"
                                            accept="image/*,application/pdf"
                                            onChange={(event) =>
                                                form.setData(
                                                    'evidence',
                                                    event.target.files?.[0] ??
                                                        null,
                                                )
                                            }
                                        />
                                    )}
                                </FormField>
                            </div>
                        )}

                        {outcome !== '' && (
                            <section
                                aria-live="polite"
                                className="bg-surface-subtle space-y-3 rounded-lg border p-4"
                            >
                                <h3 className="flex items-center gap-2 text-sm font-semibold">
                                    {t('delivery_outcome.ui.preview_title')}
                                    {previewing && <Spinner />}
                                </h3>

                                {preview?.valid === false && (
                                    <Notice tone="warning" inset>
                                        {preview.message}
                                    </Notice>
                                )}

                                {preview?.valid && preview.preview && (
                                    <dl className="grid gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
                                        {PREVIEW_ROWS.map((row) => {
                                            const amount =
                                                preview.preview?.[row];

                                            // Only a partial delivery paid online refunds the customer (D67).
                                            if (
                                                row === 'customer_refund' &&
                                                !amount
                                            ) {
                                                return null;
                                            }

                                            return (
                                                <div
                                                    key={row}
                                                    className="flex justify-between gap-4"
                                                >
                                                    <dt className="text-muted-foreground">
                                                        {t(
                                                            `delivery_outcome.preview.${row}`,
                                                        )}
                                                    </dt>
                                                    <dd>
                                                        {amount ? (
                                                            <MoneyAmount
                                                                amount={amount}
                                                                direction="neutral"
                                                            />
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </dd>
                                                </div>
                                            );
                                        })}
                                    </dl>
                                )}

                                {preview?.valid && charges.length > 0 && (
                                    <ul className="space-y-1 text-sm">
                                        {charges.map((charge, index) => (
                                            <li
                                                key={`${charge.kind}-${charge.party}-${index}`}
                                                className="flex justify-between gap-4"
                                            >
                                                <span>
                                                    {charge.kind_label} —{' '}
                                                    {charge.party_label}
                                                </span>
                                                <MoneyAmount
                                                    amount={charge.amount}
                                                    direction="debit"
                                                />
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </section>
                        )}

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={close}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    outcome === '' ||
                                    !keptAnswered ||
                                    preview?.valid !== true
                                }
                            >
                                {form.processing && <Spinner />}
                                {t('delivery_outcome.ui.confirm')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
