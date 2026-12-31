import { Form, Head, Link } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AlertTriangle } from '@/components/icons';
import EvidenceDraftUploader from '@/components/cases/evidence-draft-uploader';
import ChoiceGroup from '@/components/forms/choice-group';
import FormField from '@/components/forms/form-field';
import QuantityStepper from '@/components/forms/quantity-stepper';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import ProductSearchSelect, {
    ProductThumb,
} from '@/components/product-search-select';
import type { ProductOption } from '@/components/product-search-select';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import Bar from '@/components/skeleton/bar';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { isNegative, isZero } from '@/lib/money';
import type { Money } from '@/lib/money';
import { xsrfToken } from '@/lib/xsrf';
import {
    destroy as discardEvidence,
    store as uploadEvidence,
} from '@/routes/cases/evidence';
import {
    estimate as estimateRoute,
    index as casesIndex,
    store as storeRoute,
} from '@/routes/cases';
import type { EstimatePreview, Eligibility, EvidenceFile } from '@/types/cases';
import { uuid } from '@/lib/uuid';

type Props = {
    order: { id: string; reference: string; url: string };
    eligibility: Eligibility;
    reasons: { value: string; label: string }[];
    replacements: { sku: string; label: string }[];
    /** Where "Replace with" searches the storefront's products. */
    replacement_search: string;
    /** An exchange's choices: how the customer pays, and who pays the delivery. */
    exchange_payments?: { value: 'cod' | 'online'; label: string }[];
    delivery_bearers?: { value: string; label: string }[];
    estimate: EstimatePreview;
    drafts: EvidenceFile[];
    evidence_limits: {
        max_bytes: number;
        max_per_case: number;
        mime_types: string[];
    };
    can_request: boolean;
    /**
     * Where this form estimates and submits. Absent on a Partner's own order,
     * which uses its own routes; staff opening a case on a Partner's behalf
     * post to the admin routes instead (D35, spec §6).
     */
    urls?: { estimate: string; store: string };
    /** Staff only: who the case is opened on behalf of, and who is responsible. */
    staff?: { parties: { value: string; label: string }[] };
};

/**
 * Ask for a return or an exchange on one order (D35).
 *
 * Only what can still be asked for is offered: the lines and quantities the
 * server says may come back, within the window, on an order that was delivered.
 * The estimate beside the form is **the server's** — worked out from the order's
 * own frozen delivery charge and the delivery-charge service, recalculated each
 * time the request changes — and is only an estimate: who finally bears the cost,
 * and so what is charged, is decided by staff after the goods are inspected. The
 * Partner never says who is responsible, and never sends a figure.
 */
export default function CreateCase({
    order,
    eligibility,
    reasons,
    replacement_search,
    exchange_payments = [],
    delivery_bearers = [],
    estimate: initialEstimate,
    drafts,
    evidence_limits,
    can_request,
    urls,
    staff,
}: Props) {
    const { t, locale } = useTranslation();
    const [type, setType] = useState<'return' | 'exchange'>('return');
    const [lines, setLines] = useState<Record<string, string>>({});
    const [swaps, setSwaps] = useState<Record<string, string>>({});
    // The chosen replacement in full, to show in the picker once chosen.
    const [swapOptions, setSwapOptions] = useState<
        Record<string, ProductOption>
    >({});
    // An exchange: how the customer pays what they owe, and who pays the delivery.
    const [payment, setPayment] = useState<'cod' | 'online'>('cod');
    const [bearer, setBearer] = useState<string>('');
    const [estimate, setEstimate] = useState<EstimatePreview>(initialEstimate);
    const [estimating, setEstimating] = useState(false);
    const [estimateError, setEstimateError] = useState<string | null>(null);
    /** What the estimate on the screen is of. The page brings the first one. */
    const estimated = useRef<string | null>(null);
    // One key per form opened: a double submit is the same request, once.
    const [key] = useState(() => uuid());

    const chosen = useMemo(
        () =>
            Object.fromEntries(
                Object.entries(lines).filter(
                    ([, quantity]) => Number(quantity) > 0,
                ),
            ),
        [lines],
    );
    const chosenKey = JSON.stringify(chosen);
    const swapsKey = JSON.stringify(swaps);
    const hasLines = Object.keys(chosen).length > 0;

    // The server works the estimate out again whenever the request changes.
    useEffect(() => {
        if (!can_request) {
            return;
        }

        const asked = JSON.stringify([
            type,
            chosenKey,
            swapsKey,
            bearer,
            payment,
        ]);
        estimated.current ??= asked;

        if (estimated.current === asked) {
            setEstimateError(null);

            return;
        }

        const controller = new AbortController();
        const timer = setTimeout(async () => {
            setEstimating(true);
            setEstimateError(null);

            try {
                const response = await fetch(
                    urls?.estimate ?? estimateRoute(order.id).url,
                    {
                        method: 'POST',
                        signal: controller.signal,
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-XSRF-TOKEN': xsrfToken(),
                        },
                        body: JSON.stringify({
                            type,
                            lines: JSON.parse(chosenKey) as Record<
                                string,
                                string
                            >,
                            // Only for items coming back.
                            replacements: Object.fromEntries(
                                Object.entries(
                                    JSON.parse(swapsKey) as Record<
                                        string,
                                        string
                                    >,
                                ).filter(
                                    ([sku]) => sku in JSON.parse(chosenKey),
                                ),
                            ),
                            delivery_bearer: bearer || null,
                            exchange_payment: payment,
                        }),
                    },
                );

                if (response.ok) {
                    setEstimate((await response.json()) as EstimatePreview);
                    estimated.current = asked;
                } else {
                    const body = (await response.json().catch(() => ({}))) as {
                        message?: string;
                    };
                    setEstimateError(
                        body.message ?? t('cases.create.estimate_failed'),
                    );
                }
            } catch (error) {
                if ((error as Error).name !== 'AbortError') {
                    setEstimateError(t('cases.create.estimate_failed'));
                }
            } finally {
                setEstimating(false);
            }
        }, 300);

        return () => {
            controller.abort();
            clearTimeout(timer);
        };
    }, [type, chosenKey, swapsKey, bearer, payment, order.id, can_request, t]);

    if (!can_request) {
        return (
            <>
                <Head title={t('cases.create.title')} />
                <PageContainer>
                    <PageHeader
                        title={t('cases.create.title')}
                        description={order.reference}
                        back={{
                            href: order.url,
                            label: t('cases.create.back_to_order'),
                        }}
                    />
                    <SectionCard>
                        <div className="flex gap-3 text-sm" role="alert">
                            <AlertTriangle
                                aria-hidden="true"
                                className="text-warning mt-0.5 size-4 shrink-0"
                            />
                            <div className="space-y-1">
                                <p className="font-medium">
                                    {t('cases.create.cannot_request')}
                                </p>
                                <p className="text-muted-foreground">
                                    {eligibility.eligible
                                        ? t('cases.create.cannot_manage')
                                        : t(
                                              `cases.create.refusals.${eligibility.refusal ?? 'order_not_returnable'}`,
                                          )}
                                </p>
                            </div>
                        </div>
                    </SectionCard>
                </PageContainer>
            </>
        );
    }

    // The estimate in two parts, each amount once: the charges on the case, and
    // what is settled with the customer, each with its own result.
    const exchange = type === 'exchange' ? estimate.exchange : null;
    const customerBearsDelivery = estimate.delivery_bearer === 'customer';
    const deliveryValue = estimate.exchange_delivery ? (
        <MoneyAmount amount={estimate.exchange_delivery} />
    ) : (
        <span className="text-muted-foreground text-xs">
            {t('cases.create.choose_items_first')}
        </span>
    );
    const charges: MoneyRow[] = [
        {
            label: t('cases.financials.rows.return_charge'),
            note: t('cases.create.return_charge_from', {
                amount: estimate.original_delivery.formatted,
            }),
            value: <MoneyAmount amount={estimate.return_charge} />,
        },
        // The replacement's delivery is a charge unless the customer pays it.
        ...(type === 'exchange' && !customerBearsDelivery
            ? [
                  {
                      label: t('cases.create.replacement_delivery'),
                      note: t(
                          `cases.create.delivery_paid_by.${estimate.delivery_bearer ?? 'review'}`,
                      ),
                      value: deliveryValue,
                  },
              ]
            : []),
        // The Platform fee on the price difference, given back when it is less.
        ...(type === 'exchange' && estimate.platform_fee
            ? [
                  {
                      label: t('cases.create.platform_fee', {
                          percent: estimate.platform_fee_percent ?? '',
                      }),
                      note: t(
                          isNegative(estimate.platform_fee)
                              ? 'cases.create.platform_fee_back_note'
                              : 'cases.create.platform_fee_note',
                      ),
                      value: <MoneyAmount amount={estimate.platform_fee} />,
                  },
              ]
            : []),
        // An order from before it: the COD fee on what the courier collects.
        ...(type === 'exchange' && estimate.cod_fee
            ? [
                  {
                      label: t('cases.create.cod_fee', {
                          percent: estimate.cod_fee_percent ?? '',
                      }),
                      note: t('cases.create.cod_fee_note'),
                      value: <MoneyAmount amount={estimate.cod_fee} />,
                  },
              ]
            : []),
    ];
    const withCustomer: MoneyRow[] = exchange
        ? [
              ...(!isZero(exchange.additional_due)
                  ? [
                        {
                            label: t('cases.create.price_difference'),
                            note: t('cases.create.price_difference_more'),
                            value: (
                                <MoneyAmount amount={exchange.additional_due} />
                            ),
                        },
                    ]
                  : []),
              ...(!isZero(exchange.price_refund)
                  ? [
                        {
                            label: t('cases.create.price_difference_back'),
                            note: t('cases.create.price_difference_less'),
                            value: (
                                <MoneyAmount amount={exchange.price_refund} />
                            ),
                        },
                    ]
                  : []),
              ...(customerBearsDelivery
                  ? [
                        {
                            label: t('cases.create.replacement_delivery'),
                            note: t('cases.create.delivery_paid_by.customer'),
                            value: deliveryValue,
                        },
                    ]
                  : []),
          ]
        : [];
    const customerPays =
        exchange && estimate.customer_pays && !isZero(estimate.customer_pays)
            ? estimate.customer_pays
            : null;
    const customerGetsBack =
        exchange && !customerPays && !isZero(exchange.refund_due)
            ? exchange.refund_due
            : null;

    return (
        <>
            <Head title={t('cases.create.title')} />

            <PageContainer>
                <PageHeader
                    title={t('cases.create.title')}
                    description={t('cases.create.description', {
                        order: order.reference,
                    })}
                    back={{
                        href: order.url,
                        label: t('cases.create.back_to_order'),
                    }}
                />

                <div className="grid grid-cols-1 items-start gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <Form
                        {...(urls
                            ? { action: urls.store, method: 'post' as const }
                            : storeRoute.form(order.id))}
                        options={{ preserveScroll: true }}
                        className="min-w-0 space-y-4 sm:space-y-6"
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="idempotency_key"
                                    value={key}
                                />
                                <input type="hidden" name="type" value={type} />

                                {/* What is asked for, then which items. */}
                                <SectionCard title={t('cases.create.what')}>
                                    <ChoiceGroup
                                        // The card's title already asks; the group's own stays for screen readers.
                                        className="[&>legend]:sr-only"
                                        name="type_choice"
                                        label={t('cases.create.type')}
                                        value={type}
                                        onChange={setType}
                                        choices={(
                                            ['return', 'exchange'] as const
                                        ).map((option) => ({
                                            value: option,
                                            label: t(`cases.kinds.${option}`),
                                            hint: t(
                                                `cases.create.type_help.${option}`,
                                            ),
                                        }))}
                                    />
                                </SectionCard>

                                <SectionCard
                                    title={t('cases.create.items')}
                                    description={
                                        eligibility.eligible &&
                                        eligibility.window_closes_at
                                            ? t('cases.create.window', {
                                                  time: new Date(
                                                      eligibility.window_closes_at,
                                                  ).toLocaleString(locale),
                                              })
                                            : undefined
                                    }
                                    contentClassName="p-0"
                                >
                                    {!eligibility.eligible ? (
                                        <p
                                            className="p-4 text-sm sm:p-5"
                                            role="alert"
                                        >
                                            {t(
                                                `cases.create.refusals.${eligibility.refusal ?? 'order_not_returnable'}`,
                                            )}
                                        </p>
                                    ) : (
                                        <ul className="divide-border divide-y">
                                            {eligibility.lines.map((line) => {
                                                const quantity = Number(
                                                    lines[line.sku] ?? 0,
                                                );

                                                return (
                                                    <li
                                                        key={line.id}
                                                        className="space-y-4 px-4 py-4 sm:px-5"
                                                    >
                                                        {/* On a phone the quantity goes under the
                                                            product, leaving its name the width. */}
                                                        <div className="grid grid-cols-[3.5rem_minmax(0,1fr)] items-center gap-x-4 gap-y-3 sm:flex sm:flex-wrap sm:gap-4">
                                                            <ProductThumb
                                                                src={
                                                                    line.image ??
                                                                    null
                                                                }
                                                                label={
                                                                    line.name
                                                                }
                                                                className="size-14 shrink-0 rounded-lg"
                                                            />
                                                            <div className="min-w-0 flex-1">
                                                                <p className="leading-6 font-medium break-words">
                                                                    {line.name}
                                                                </p>
                                                                <p className="text-muted-foreground font-mono text-xs">
                                                                    {line.sku}
                                                                    {line.variant
                                                                        ? ` · ${line.variant}`
                                                                        : ''}
                                                                </p>
                                                                <p className="text-muted-foreground text-xs">
                                                                    {t(
                                                                        'cases.create.up_to',
                                                                        {
                                                                            count: String(
                                                                                line.returnable,
                                                                            ),
                                                                        },
                                                                    )}
                                                                </p>
                                                            </div>
                                                            <div className="space-y-1 max-sm:col-start-2">
                                                                <QuantityStepper
                                                                    name={`lines[${line.sku}]`}
                                                                    label={`${t('cases.create.quantity')}: ${line.name}`}
                                                                    // The current quantity, so going back to 0 counts as a change too.
                                                                    defaultValue={
                                                                        quantity
                                                                    }
                                                                    min={0}
                                                                    max={
                                                                        line.returnable
                                                                    }
                                                                    disabled={
                                                                        line.returnable ===
                                                                        0
                                                                    }
                                                                    invalid={Boolean(
                                                                        errors[
                                                                            `lines.${line.sku}`
                                                                        ],
                                                                    )}
                                                                    onCommit={(
                                                                        next,
                                                                    ) =>
                                                                        setLines(
                                                                            (
                                                                                all,
                                                                            ) => ({
                                                                                ...all,
                                                                                [line.sku]:
                                                                                    String(
                                                                                        next,
                                                                                    ),
                                                                            }),
                                                                        )
                                                                    }
                                                                />
                                                                <InputError
                                                                    message={
                                                                        errors[
                                                                            `lines.${line.sku}`
                                                                        ]
                                                                    }
                                                                />
                                                            </div>
                                                        </div>

                                                        {/* An exchange shows its replacement from the start; it is chosen once an item is coming back. */}
                                                        {type ===
                                                            'exchange' && (
                                                            <FormField
                                                                className="border-t pt-4"
                                                                label={t(
                                                                    'cases.create.replacement',
                                                                )}
                                                                hint={t(
                                                                    quantity > 0
                                                                        ? 'cases.create.replacement_help'
                                                                        : 'cases.create.replacement_first',
                                                                )}
                                                            >
                                                                {() => (
                                                                    <>
                                                                        {/* What the form sends, for an item coming back; empty sends the same product again. */}
                                                                        {quantity >
                                                                            0 && (
                                                                            <input
                                                                                type="hidden"
                                                                                name={`replacements[${line.sku}]`}
                                                                                value={
                                                                                    swaps[
                                                                                        line
                                                                                            .sku
                                                                                    ] ??
                                                                                    ''
                                                                                }
                                                                            />
                                                                        )}
                                                                        <ProductSearchSelect
                                                                            inline
                                                                            disabled={
                                                                                quantity ===
                                                                                0
                                                                            }
                                                                            // Until changed, the same product goes again; cleared, it searches.
                                                                            value={
                                                                                swaps[
                                                                                    line
                                                                                        .sku
                                                                                ] ??
                                                                                line.sku
                                                                            }
                                                                            selectedLabel={
                                                                                null
                                                                            }
                                                                            selected={
                                                                                swaps[
                                                                                    line
                                                                                        .sku
                                                                                ] ===
                                                                                undefined
                                                                                    ? {
                                                                                          sku: line.sku,
                                                                                          label: line.name,
                                                                                          price: line.unit_price,
                                                                                          image:
                                                                                              line.image ??
                                                                                              null,
                                                                                      }
                                                                                    : (swapOptions[
                                                                                          line
                                                                                              .sku
                                                                                      ] ??
                                                                                      null)
                                                                            }
                                                                            onSelect={(
                                                                                option,
                                                                            ) => {
                                                                                setSwaps(
                                                                                    (
                                                                                        all,
                                                                                    ) => ({
                                                                                        ...all,
                                                                                        [line.sku]:
                                                                                            option.sku,
                                                                                    }),
                                                                                );
                                                                                setSwapOptions(
                                                                                    (
                                                                                        all,
                                                                                    ) => ({
                                                                                        ...all,
                                                                                        [line.sku]:
                                                                                            option,
                                                                                    }),
                                                                                );
                                                                            }}
                                                                            onClear={() =>
                                                                                setSwaps(
                                                                                    (
                                                                                        all,
                                                                                    ) => ({
                                                                                        ...all,
                                                                                        [line.sku]:
                                                                                            '',
                                                                                    }),
                                                                                )
                                                                            }
                                                                            searchUrl={(
                                                                                term,
                                                                            ) =>
                                                                                `${replacement_search}?search=${encodeURIComponent(term)}`
                                                                            }
                                                                            ariaLabel={`${t('cases.create.replacement')}: ${line.name}`}
                                                                        />
                                                                        {/* Changed, but nothing chosen yet: back to sending the same product. */}
                                                                        {swaps[
                                                                            line
                                                                                .sku
                                                                        ] ===
                                                                            '' && (
                                                                            <Button
                                                                                type="button"
                                                                                variant="ghost"
                                                                                size="sm"
                                                                                className="justify-self-start"
                                                                                onClick={() =>
                                                                                    setSwaps(
                                                                                        (
                                                                                            all,
                                                                                        ) => {
                                                                                            const next =
                                                                                                {
                                                                                                    ...all,
                                                                                                };
                                                                                            delete next[
                                                                                                line
                                                                                                    .sku
                                                                                            ];

                                                                                            return next;
                                                                                        },
                                                                                    )
                                                                                }
                                                                            >
                                                                                {t(
                                                                                    'cases.create.keep_same_product',
                                                                                )}
                                                                            </Button>
                                                                        )}
                                                                    </>
                                                                )}
                                                            </FormField>
                                                        )}
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    )}
                                    {errors.lines && (
                                        <div className="px-4 pb-4 sm:px-5">
                                            <InputError
                                                message={errors.lines}
                                            />
                                        </div>
                                    )}
                                </SectionCard>

                                {/* An exchange: how the customer pays what they owe, and who pays the replacement's delivery. */}
                                {type === 'exchange' && (
                                    <SectionCard
                                        title={t('cases.create.pay.title')}
                                    >
                                        <input
                                            type="hidden"
                                            name="exchange_payment"
                                            value={payment}
                                        />
                                        <input
                                            type="hidden"
                                            name="delivery_bearer"
                                            value={bearer}
                                        />
                                        <div className="space-y-5">
                                            <ChoiceGroup
                                                name="exchange_payment_choice"
                                                label={t(
                                                    'cases.create.pay.method',
                                                )}
                                                value={payment}
                                                onChange={setPayment}
                                                choices={exchange_payments.map(
                                                    (option) => ({
                                                        value: option.value,
                                                        label: option.label,
                                                        hint: t(
                                                            `cases.create.pay.method_help.${option.value}`,
                                                        ),
                                                    }),
                                                )}
                                            />
                                            <FormField
                                                label={t(
                                                    'cases.create.pay.bearer',
                                                )}
                                                info={t(
                                                    'cases.create.pay.bearer_help',
                                                )}
                                                error={errors.delivery_bearer}
                                            >
                                                {(field) => (
                                                    <NativeSelect
                                                        {...field}
                                                        value={bearer}
                                                        onChange={(event) =>
                                                            setBearer(
                                                                event.target
                                                                    .value,
                                                            )
                                                        }
                                                        data-test="case-delivery-bearer"
                                                    >
                                                        <option value="">
                                                            {t(
                                                                'cases.create.pay.bearer_default',
                                                            )}
                                                        </option>
                                                        {delivery_bearers.map(
                                                            (option) => (
                                                                <option
                                                                    key={
                                                                        option.value
                                                                    }
                                                                    value={
                                                                        option.value
                                                                    }
                                                                >
                                                                    {
                                                                        option.label
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </NativeSelect>
                                                )}
                                            </FormField>
                                            <InputError
                                                message={
                                                    errors.exchange_payment
                                                }
                                            />
                                        </div>
                                    </SectionCard>
                                )}

                                {staff && (
                                    <SectionCard
                                        title={t('cases.create.staff.title')}
                                        description={t(
                                            'cases.create.staff.description',
                                        )}
                                    >
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            {(
                                                [
                                                    [
                                                        'on_behalf_of',
                                                        'case-on-behalf-of',
                                                    ],
                                                    [
                                                        'responsible',
                                                        'case-responsible',
                                                    ],
                                                ] as const
                                            ).map(([name, test]) => (
                                                <FormField
                                                    key={name}
                                                    label={t(
                                                        `cases.create.staff.${name}`,
                                                    )}
                                                    error={errors[name]}
                                                >
                                                    {(field) => (
                                                        <NativeSelect
                                                            {...field}
                                                            name={name}
                                                            defaultValue="partner"
                                                            data-test={test}
                                                        >
                                                            {staff.parties.map(
                                                                (party) => (
                                                                    <option
                                                                        key={
                                                                            party.value
                                                                        }
                                                                        value={
                                                                            party.value
                                                                        }
                                                                    >
                                                                        {
                                                                            party.label
                                                                        }
                                                                    </option>
                                                                ),
                                                            )}
                                                        </NativeSelect>
                                                    )}
                                                </FormField>
                                            ))}
                                        </div>
                                    </SectionCard>
                                )}

                                <SectionCard title={t('cases.create.why')}>
                                    <div className="grid gap-4">
                                        <FormField
                                            label={t('cases.create.reason')}
                                            error={errors.reason}
                                            required
                                        >
                                            {(field) => (
                                                <NativeSelect
                                                    {...field}
                                                    name="reason"
                                                    required
                                                    defaultValue=""
                                                >
                                                    <option value="" disabled>
                                                        {t(
                                                            'cases.create.choose_reason',
                                                        )}
                                                    </option>
                                                    {reasons.map((reason) => (
                                                        <option
                                                            key={reason.value}
                                                            value={reason.value}
                                                        >
                                                            {reason.label}
                                                        </option>
                                                    ))}
                                                </NativeSelect>
                                            )}
                                        </FormField>
                                        <FormField
                                            label={t(
                                                'cases.create.description_label',
                                            )}
                                            error={errors.description}
                                        >
                                            {(field) => (
                                                <Textarea
                                                    {...field}
                                                    name="description"
                                                    rows={4}
                                                    maxLength={2000}
                                                    placeholder={t(
                                                        'placeholder.happened',
                                                    )}
                                                />
                                            )}
                                        </FormField>
                                    </div>
                                </SectionCard>

                                {/* Staff add evidence on the case page itself, once it is open. */}
                                {!staff && (
                                    <SectionCard
                                        title={t('cases.create.evidence')}
                                        description={t(
                                            'cases.create.evidence_help',
                                        )}
                                    >
                                        <EvidenceDraftUploader
                                            orderId={order.id}
                                            uploadUrl={uploadEvidence().url}
                                            deleteUrl={(id) =>
                                                discardEvidence(id).url
                                            }
                                            limits={evidence_limits}
                                            initial={drafts}
                                            error={errors.evidence}
                                        />
                                    </SectionCard>
                                )}

                                {/* What sending it means, the agreement, and the buttons. */}
                                <SectionCard
                                    title={t('cases.create.confirm')}
                                    footer={
                                        <>
                                            {/* On a phone, the full width:
                                                sending first, cancelling
                                                under it. */}
                                            <Button
                                                asChild
                                                variant="ghost"
                                                className="max-sm:w-full"
                                            >
                                                <Link href={casesIndex()}>
                                                    {t('common.actions.cancel')}
                                                </Link>
                                            </Button>
                                            <Button
                                                type="submit"
                                                className="max-sm:order-first max-sm:w-full"
                                                disabled={
                                                    processing ||
                                                    !hasLines ||
                                                    !eligibility.eligible
                                                }
                                            >
                                                {processing && <Spinner />}
                                                {t(
                                                    `cases.create.submit.${type}`,
                                                )}
                                            </Button>
                                        </>
                                    }
                                >
                                    <div className="space-y-4">
                                        <Notice tone="info" inset>
                                            {t(
                                                `cases.create.confirm_text.${type}`,
                                            )}
                                        </Notice>
                                        <label className="flex cursor-pointer items-start gap-3 text-sm">
                                            <input
                                                type="checkbox"
                                                name="confirmed"
                                                value="1"
                                                required
                                                className="accent-brand mt-0.5 size-4"
                                            />
                                            <span>
                                                {t(
                                                    'cases.create.confirm_label',
                                                )}
                                            </span>
                                        </label>
                                        <InputError
                                            message={errors.confirmed}
                                        />
                                    </div>
                                </SectionCard>
                            </>
                        )}
                    </Form>

                    <aside
                        aria-label={t('cases.create.estimate')}
                        className="min-w-0 lg:sticky lg:top-4"
                    >
                        <SectionCard
                            title={t('cases.create.estimate')}
                            description={t('cases.create.estimate_help')}
                        >
                            <div aria-busy={estimating} className="space-y-4">
                                <div className="space-y-3">
                                    <MoneyRows rows={charges} />
                                    <div className="flex items-baseline justify-between gap-4 border-t pt-3">
                                        <span className="font-semibold">
                                            {t('cases.create.charges_total')}
                                        </span>
                                        {estimating ? (
                                            <Bar words={[4]} />
                                        ) : (
                                            <MoneyAmount
                                                amount={
                                                    estimate.estimated_total
                                                }
                                                className="font-semibold"
                                            />
                                        )}
                                    </div>
                                </div>
                                {withCustomer.length > 0 && (
                                    <div className="space-y-3 border-t pt-4">
                                        <p className="text-muted-foreground text-xs font-medium">
                                            {t('cases.create.with_customer')}
                                        </p>
                                        <MoneyRows rows={withCustomer} />
                                    </div>
                                )}
                                {(customerPays ?? customerGetsBack) && (
                                    <div className="bg-brand-subtle/50 border-brand/20 flex items-start justify-between gap-4 rounded-lg border px-3 py-2.5 text-sm">
                                        <div className="min-w-0">
                                            <p className="font-medium">
                                                {customerPays
                                                    ? t(
                                                          'cases.create.pay.customer_pays',
                                                      )
                                                    : t(
                                                          'cases.create.customer_gets_back',
                                                      )}
                                            </p>
                                            <p className="text-muted-foreground text-xs">
                                                {customerPays
                                                    ? t(
                                                          `cases.create.pay.method_help.${payment}`,
                                                      )
                                                    : t(
                                                          'cases.create.gets_back_help',
                                                      )}
                                            </p>
                                        </div>
                                        <MoneyAmount
                                            amount={
                                                (customerPays ??
                                                    customerGetsBack) as Money
                                            }
                                            className="font-semibold"
                                        />
                                    </div>
                                )}
                                {estimateError && (
                                    <InputError message={estimateError} />
                                )}
                                <div className="text-muted-foreground space-y-1 border-t pt-3 text-xs">
                                    <p>
                                        {t(
                                            `cases.create.estimate_notes.${type}`,
                                        )}
                                    </p>
                                    {type === 'return' && (
                                        <p>
                                            {t(
                                                'cases.create.refund_after_inspection',
                                            )}
                                        </p>
                                    )}
                                </div>
                            </div>
                        </SectionCard>
                    </aside>
                </div>
            </PageContainer>
        </>
    );
}

CreateCase.layout = {
    breadcrumbs: [{ title: 'nav.returns_exchanges', href: casesIndex() }],
};

type MoneyRow = { label: string; note?: string; value: React.ReactNode };

/** The estimate's money lines: the label and its note on the left, the amount on the right. */
function MoneyRows({ rows }: { rows: MoneyRow[] }) {
    return (
        <dl className="space-y-3 text-sm">
            {rows.map((row) => (
                <div
                    key={row.label}
                    className="flex items-start justify-between gap-4"
                >
                    <dt className="min-w-0">
                        <span className="text-muted-foreground block">
                            {row.label}
                        </span>
                        {row.note && (
                            <span className="text-muted-foreground/80 block text-xs">
                                {row.note}
                            </span>
                        )}
                    </dt>
                    <dd className="text-right tabular-nums">{row.value}</dd>
                </div>
            ))}
        </dl>
    );
}
