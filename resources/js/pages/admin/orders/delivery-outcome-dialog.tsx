import { useForm, useHttp } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { PackageSend } from '@/components/icons';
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
import ChoiceGroup from '@/components/forms/choice-group';
import QuantityStepper from '@/components/forms/quantity-stepper';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import OrderDeliveryOutcomeController from '@/actions/App/Http/Controllers/Admin/OrderDeliveryOutcomeController';

type Option = { value: string; label: string };

export type DeliveryPanel = {
    can_record: boolean;
    /** Partly delivered, and nobody has recorded what the customer kept (D74). */
    awaits_count?: boolean;
    /** Whether a Partner earns a profit on the order. */
    earns_profit?: boolean;
    /** What was credited for it before anybody counted. */
    paid_profit?: Money | null;
    delivery_status: Option;
    payment_method: 'cod' | 'online';
    /** The price of what was not kept goes into the business's wallet (D159). */
    refund_to_wallet?: boolean;
    original_cod: Money;
    original_delivery: Money;
    return_percent: string;
    /** What the parcel coming back will cost, by today's setting. */
    return_charge?: Money;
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

/** What the customer kept of a partial delivery, as it is asked. */
type PartialKind = 'paid_delivery' | 'none' | 'all' | 'some';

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

/** The settlement figures, in the order staff read them. */
const PREVIEW_ROWS = [
    'total_collected',
    'product_cost',
    'delivery_charge',
    'return_charge',
    'platform_fee',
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
 * Left out when they do not apply: only a partial delivery paid online refunds
 * the customer (D67), and an order has the Platform fee or the COD charge from
 * before it, never both (D140).
 */
const ONLY_WHEN_GIVEN: readonly string[] = [
    'customer_refund',
    'platform_fee',
    'cod_charge',
];

/**
 * Update delivery status (D55): staff confirm what happened to a shipped order
 * and what it cost, and see the whole settlement before confirming.
 *
 * An order already partly delivered whose kept units nobody has recorded (D74)
 * opens it to ask only that: no status is chosen, and the customer may turn out
 * to have kept nothing, or everything.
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

    // "Partially delivered" asks what happened, and each answer is recorded as
    // the outcome it is (D55, amended 2026-12-14): the customer kept nothing
    // and paid the delivery charge or less (a failed delivery); kept it all
    // and paid less (delivered, with what was collected); or kept some items.
    const counting = panel.awaits_count === true;
    const firstKind = counting ? 'some' : 'paid_delivery';
    const [partialKind, setPartialKind] = useState<PartialKind>(firstKind);
    const chosen = counting ? 'partially_delivered' : form.data.outcome;
    const outcome =
        chosen === 'partially_delivered' && !counting
            ? partialKind === 'none' || partialKind === 'paid_delivery'
                ? 'failed_delivery'
                : partialKind === 'all'
                  ? 'delivered'
                  : 'partially_delivered'
            : chosen;
    // Kept nothing but paid the whole delivery charge: nothing to type.
    const paidDelivery =
        chosen === 'partially_delivered' && partialKind === 'paid_delivery';
    const delivered = outcome === 'delivered';
    const partial = outcome === 'partially_delivered';
    // Counted after the courier's word (D74), it may also be nothing, or everything.
    const countedNothing =
        counting && (partialKind === 'none' || partialKind === 'paid_delivery');
    // A partial delivery (D65): the customer kept some units and paid for them.
    const asksItems =
        partial && !countedNothing && !(counting && partialKind === 'all');
    const paysForGoods = delivered || (partial && !countedNothing);
    const lines = panel.lines ?? [];
    const keptOf = (line: { id: string }) => form.data.kept[line.id] ?? '';
    const itemsAnswered =
        lines.length > 0 && lines.every((line) => keptOf(line) !== '');
    // Counted item by item it may still come to everything. Nothing is an answer of
    // its own: it asks what was paid for the delivery instead.
    const countedAll =
        counting &&
        (partialKind === 'all' ||
            (asksItems &&
                itemsAnswered &&
                lines.every((line) => Number(keptOf(line)) >= line.quantity)));
    const countedZero =
        counting &&
        asksItems &&
        itemsAnswered &&
        lines.every((line) => Number(keptOf(line)) === 0);
    // Every line answered before a partial delivery can be confirmed.
    const keptAnswered =
        !asksItems ||
        (!countedZero && lines.every((line) => keptOf(line) !== ''));
    const notKept = NOT_KEPT.includes(outcome) && !countedAll;
    const asksDeliveryCharge = notKept && (!partial || countedNothing) && cod;
    // A failed delivery always waits for the parcel to come back; Receive
    // return then records its condition (D55, amended 2026-12-14).
    const fixedReturn =
        outcome === 'returned'
            ? 'confirmed'
            : outcome === 'return_in_progress' || outcome === 'failed_delivery'
              ? 'pending'
              : null;

    // What the server needs to work the settlement out: the form, without the file.
    const payload = useMemo((): PreviewPayload => {
        const data = form.data;

        return {
            outcome,
            collected_cod: paysForGoods && cod ? data.collected_cod : '',
            adjustment_reason: paysForGoods ? data.adjustment_reason : '',
            delivery_charge_collected: asksDeliveryCharge
                ? paidDelivery
                    ? panel.original_delivery.amount
                    : data.delivery_charge_collected
                : '',
            return_status: notKept ? (fixedReturn ?? data.return_status) : '',
            responsibility: data.responsibility,
            split: data.responsibility === 'shared' ? data.split : {},
            courier_reference: data.courier_reference,
            remarks: data.remarks,
            // Only the lines answered so far; the server says what is missing.
            kept: !partial
                ? {}
                : countedNothing || countedAll
                  ? Object.fromEntries(
                        (panel.lines ?? []).map((line) => [
                            line.id,
                            countedAll ? String(line.quantity) : '0',
                        ]),
                    )
                  : Object.fromEntries(
                        Object.entries(data.kept).filter(
                            ([, value]) => value !== '',
                        ),
                    ),
        };
    }, [
        form.data,
        outcome,
        paidDelivery,
        panel.original_delivery.amount,
        panel.lines,
        paysForGoods,
        asksDeliveryCharge,
        partial,
        countedNothing,
        countedAll,
        notKept,
        cod,
        fixedReturn,
    ]);

    // Ask the server what confirming would do, a moment after the last change.
    useEffect(() => {
        // What was kept comes first: until it is answered there is nothing to work out.
        if (!open || outcome === '' || (counting && !keptAnswered)) {
            sequence.current += 1;
            setPreview(null);

            return;
        }

        const ticket = ++sequence.current;
        const timer = window.setTimeout(() => {
            setPreviewing(true);
            http.transform(() => payload);
            http.submit(OrderDeliveryOutcomeController.preview(orderId), {
                // Refused before it was worked out: say why, as for any other refusal.
                onError: (refused) => {
                    if (ticket === sequence.current) {
                        setPreview({
                            valid: false,
                            message: String(Object.values(refused)[0] ?? ''),
                        });
                    }
                },
            })
                .then((answer) => {
                    if (ticket === sequence.current && answer) {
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
    }, [payload, open, orderId, counting, keptAnswered]);

    const close = () => {
        if (form.processing) {
            return;
        }

        setOpen(false);
        form.reset();
        setPartialKind(firstKind);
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
    // Paid online, the delivery charge was paid with the order: nothing to tell apart.
    const countChoices: { value: PartialKind; label: string }[] = [
        { value: 'some', label: t('delivery_outcome.ui.kept_some') },
        ...(cod
            ? ([
                  {
                      value: 'paid_delivery',
                      label: t('delivery_outcome.bulk.kept_none_paid_delivery'),
                  },
                  {
                      value: 'none',
                      label: t('delivery_outcome.bulk.kept_none_paid_less'),
                  },
              ] as const)
            : ([
                  {
                      value: 'none',
                      label: t('delivery_outcome.bulk.kept_none'),
                  },
              ] as const)),
        { value: 'all', label: t('delivery_outcome.ui.count_everything') },
    ];
    const charges = preview?.charges ?? [];

    return (
        <>
            <Button
                type="button"
                variant="outline"
                onClick={() => setOpen(true)}
            >
                <PackageSend aria-hidden />
                {t(
                    counting
                        ? 'delivery_outcome.ui.count_open'
                        : 'delivery_outcome.ui.open',
                )}
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => (next ? setOpen(true) : close())}
            >
                <DialogContent className="flex max-h-[92vh] w-[calc(100vw-1rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-4xl">
                    <DialogHeader className="border-b px-4 py-4 sm:px-6">
                        <DialogTitle>
                            {t(
                                counting
                                    ? 'delivery_outcome.ui.count_open'
                                    : 'delivery_outcome.ui.title',
                            )}
                        </DialogTitle>
                        <DialogDescription>
                            {counting
                                ? t('delivery_outcome.ui.count_description')
                                : t('delivery_outcome.ui.current', {
                                      status: panel.delivery_status.label,
                                  })}
                        </DialogDescription>
                    </DialogHeader>

                    <form
                        onSubmit={submit}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <div className="grid min-h-0 flex-1 overflow-y-auto lg:grid-cols-[minmax(0,1fr)_18rem] lg:overflow-hidden">
                            <div className="min-w-0 space-y-4 p-4 sm:space-y-6 sm:px-6 sm:py-5 lg:overflow-y-auto">
                                {counting && (
                                    <InputError message={errors.outcome} />
                                )}

                                {!counting && (
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label={t(
                                                'delivery_outcome.ui.new_status',
                                            )}
                                            error={errors.outcome}
                                            required
                                        >
                                            {(field) => (
                                                <NativeSelect
                                                    {...field}
                                                    value={chosen}
                                                    onChange={(event) =>
                                                        form.setData(
                                                            'outcome',
                                                            event.target.value,
                                                        )
                                                    }
                                                >
                                                    <option value="">
                                                        {t(
                                                            'delivery_outcome.ui.choose',
                                                        )}
                                                    </option>
                                                    {panel.outcomes.map(
                                                        (option) => (
                                                            <option
                                                                key={
                                                                    option.value
                                                                }
                                                                value={
                                                                    option.value
                                                                }
                                                            >
                                                                {option.label}
                                                            </option>
                                                        ),
                                                    )}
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
                                                    value={
                                                        form.data
                                                            .courier_reference
                                                    }
                                                    onChange={(event) =>
                                                        form.setData(
                                                            'courier_reference',
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder={t(
                                                        'placeholder.tracking',
                                                    )}
                                                />
                                            )}
                                        </FormField>
                                    </div>
                                )}

                                {chosen === 'partially_delivered' && (
                                    <ChoiceGroup<PartialKind>
                                        name="partial_kind"
                                        label={t('delivery_outcome.bulk.kept')}
                                        value={partialKind}
                                        onChange={setPartialKind}
                                        choices={
                                            counting
                                                ? countChoices
                                                : [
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
                                                      {
                                                          value: 'some',
                                                          label: t(
                                                              'delivery_outcome.ui.kept_some',
                                                          ),
                                                      },
                                                  ]
                                        }
                                    />
                                )}

                                {!cod && outcome !== '' && (
                                    <Notice tone="info" inset>
                                        {t(
                                            !partial || countedAll
                                                ? 'delivery_outcome.ui.online_note'
                                                : panel.refund_to_wallet
                                                  ? 'delivery_outcome.ui.partial_wallet_refund'
                                                  : 'delivery_outcome.ui.partial_online_refund',
                                        )}
                                    </Notice>
                                )}

                                {asksItems && lines.length > 0 && (
                                    <div
                                        className="min-w-0 space-y-2"
                                        data-test="partial-kept"
                                    >
                                        <span className="block text-sm font-medium">
                                            {t(
                                                'delivery_outcome.ui.kept_title',
                                            )}
                                        </span>
                                        <ul className="divide-border divide-y rounded-lg border">
                                            {lines.map((line) => (
                                                <li
                                                    key={line.id}
                                                    className="flex items-center gap-3 px-3 py-2.5 text-sm"
                                                >
                                                    <span className="min-w-0 flex-1">
                                                        <span className="block truncate font-medium">
                                                            {line.product}
                                                        </span>
                                                        <span className="text-muted-foreground text-xs">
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
                                                        </span>
                                                    </span>
                                                    <QuantityStepper
                                                        className="shrink-0"
                                                        name={`kept[${line.id}]`}
                                                        min={0}
                                                        max={line.quantity}
                                                        label={t(
                                                            'delivery_outcome.ui.kept_label',
                                                            {
                                                                product:
                                                                    line.product,
                                                            },
                                                        )}
                                                        value={
                                                            form.data.kept[
                                                                line.id
                                                            ] ?? ''
                                                        }
                                                        onValueChange={(text) =>
                                                            form.setData(
                                                                'kept',
                                                                {
                                                                    ...form.data
                                                                        .kept,
                                                                    [line.id]:
                                                                        text,
                                                                },
                                                            )
                                                        }
                                                    />
                                                </li>
                                            ))}
                                        </ul>
                                        {countedZero && (
                                            <p
                                                role="status"
                                                className="text-warning text-sm"
                                            >
                                                {t(
                                                    'delivery_outcome.ui.count_none_hint',
                                                )}
                                            </p>
                                        )}
                                        <InputError message={errors.kept} />
                                    </div>
                                )}

                                {paysForGoods && cod && (
                                    <div className="grid gap-4 sm:grid-cols-2">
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
                                                form.setData(
                                                    'collected_cod',
                                                    value,
                                                )
                                            }
                                            helpText={t(
                                                'delivery_outcome.ui.total_of',
                                                {
                                                    amount: panel.original_cod
                                                        .formatted,
                                                },
                                            )}
                                            error={errors.collected_cod}
                                        />
                                        <FormField
                                            label={t(
                                                'delivery_outcome.ui.adjustment_reason',
                                            )}
                                            error={errors.adjustment_reason}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    value={
                                                        form.data
                                                            .adjustment_reason
                                                    }
                                                    onChange={(event) =>
                                                        form.setData(
                                                            'adjustment_reason',
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder={t(
                                                        'placeholder.less_collected',
                                                    )}
                                                />
                                            )}
                                        </FormField>
                                    </div>
                                )}

                                {notKept && (
                                    <div className="space-y-4">
                                        {asksDeliveryCharge &&
                                            !paidDelivery && (
                                                <MoneyInput
                                                    id="delivery_charge_collected"
                                                    name="delivery_charge_collected"
                                                    label={t(
                                                        'delivery_outcome.ui.delivery_collected',
                                                    )}
                                                    value={
                                                        form.data
                                                            .delivery_charge_collected
                                                    }
                                                    onChange={(value) =>
                                                        form.setData(
                                                            'delivery_charge_collected',
                                                            value,
                                                        )
                                                    }
                                                    helpText={t(
                                                        'delivery_outcome.ui.delivery_of',
                                                        {
                                                            amount: panel
                                                                .original_delivery
                                                                .formatted,
                                                        },
                                                    )}
                                                    error={
                                                        errors.delivery_charge_collected
                                                    }
                                                    className="sm:max-w-[calc(50%-0.5rem)]"
                                                />
                                            )}

                                        <div className="grid gap-1.5">
                                            <ChoiceGroup
                                                name="responsibility"
                                                label={t(
                                                    paidDelivery
                                                        ? 'delivery_outcome.ui.who_pays_return'
                                                        : 'delivery_outcome.ui.responsibility',
                                                )}
                                                value={form.data.responsibility}
                                                onChange={(value) =>
                                                    form.setData(
                                                        'responsibility',
                                                        value,
                                                    )
                                                }
                                                choices={panel.responsibilities.map(
                                                    (option) => ({
                                                        value: option.value,
                                                        label: option.label,
                                                    }),
                                                )}
                                            />
                                            {panel.return_charge && (
                                                <p
                                                    className="text-muted-foreground text-xs"
                                                    data-test="return-charge-hint"
                                                >
                                                    {t(
                                                        'delivery_outcome.ui.return_charge_hint',
                                                        {
                                                            amount: panel
                                                                .return_charge
                                                                .formatted,
                                                        },
                                                    )}
                                                </p>
                                            )}
                                            <InputError
                                                message={errors.responsibility}
                                            />
                                        </div>
                                    </div>
                                )}

                                {outcome !== '' && (
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label={t(
                                                'delivery_outcome.ui.remarks',
                                            )}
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
                                                    placeholder={t(
                                                        'placeholder.remarks',
                                                    )}
                                                />
                                            )}
                                        </FormField>
                                        <FormField
                                            label={t(
                                                'delivery_outcome.ui.evidence',
                                            )}
                                            error={errors.evidence}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    type="file"
                                                    accept="image/*,application/pdf"
                                                    onChange={(event) =>
                                                        form.setData(
                                                            'evidence',
                                                            event.target
                                                                .files?.[0] ??
                                                                null,
                                                        )
                                                    }
                                                />
                                            )}
                                        </FormField>
                                    </div>
                                )}
                            </div>

                            <aside
                                aria-live="polite"
                                className="bg-muted/40 min-w-0 space-y-4 border-t p-4 text-sm sm:px-6 sm:py-5 lg:overflow-y-auto lg:border-t-0 lg:border-l"
                            >
                                <h3 className="flex items-center gap-2 font-medium">
                                    {t('delivery_outcome.ui.preview_title')}
                                    {previewing && <Spinner />}
                                </h3>

                                {(outcome === '' ||
                                    (counting && !keptAnswered)) && (
                                    <p className="text-muted-foreground">
                                        {t(
                                            counting
                                                ? 'delivery_outcome.ui.count_preview_empty'
                                                : 'delivery_outcome.ui.preview_empty',
                                        )}
                                    </p>
                                )}

                                {preview?.valid === false && (
                                    <p className="text-danger" role="alert">
                                        {preview.message}
                                    </p>
                                )}

                                {outcome !== '' &&
                                    preview?.valid &&
                                    preview.preview && (
                                        <dl className="space-y-1.5">
                                            {PREVIEW_ROWS.map((row) => {
                                                const amount =
                                                    preview.preview?.[row];

                                                if (
                                                    ONLY_WHEN_GIVEN.includes(
                                                        row,
                                                    ) &&
                                                    !amount
                                                ) {
                                                    return null;
                                                }

                                                return (
                                                    <div
                                                        key={row}
                                                        className="flex items-baseline justify-between gap-3"
                                                    >
                                                        <dt className="text-muted-foreground">
                                                            {t(
                                                                `delivery_outcome.preview.${row}`,
                                                            )}
                                                        </dt>
                                                        <dd className="text-end tabular-nums">
                                                            {amount ? (
                                                                <MoneyAmount
                                                                    amount={
                                                                        amount
                                                                    }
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

                                {outcome !== '' &&
                                    preview?.valid &&
                                    charges.length > 0 && (
                                        <div className="space-y-1.5 border-t pt-3">
                                            <h4 className="font-medium">
                                                {t(
                                                    'delivery_outcome.ui.charges',
                                                )}
                                            </h4>
                                            <ul className="space-y-1.5">
                                                {charges.map(
                                                    (charge, index) => (
                                                        <li
                                                            key={`${charge.kind}-${charge.party}-${index}`}
                                                            className="flex items-baseline justify-between gap-3"
                                                        >
                                                            <span className="text-muted-foreground">
                                                                {
                                                                    charge.kind_label
                                                                }{' '}
                                                                ·{' '}
                                                                {
                                                                    charge.party_label
                                                                }
                                                            </span>
                                                            <MoneyAmount
                                                                amount={
                                                                    charge.amount
                                                                }
                                                                direction="debit"
                                                            />
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </div>
                                    )}
                            </aside>
                        </div>

                        <DialogFooter className="border-t px-4 py-4 sm:px-6">
                            <Button
                                type="button"
                                variant="outline"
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
                                    (notKept &&
                                        form.data.responsibility === '') ||
                                    preview?.valid !== true
                                }
                            >
                                {form.processing && <Spinner />}
                                {t(
                                    counting
                                        ? 'delivery_outcome.ui.count_save'
                                        : 'delivery_outcome.ui.confirm',
                                )}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
