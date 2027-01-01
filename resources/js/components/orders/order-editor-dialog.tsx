import type { UrlMethodPair } from '@inertiajs/core';
import { useForm, useHttp } from '@inertiajs/react';
import {
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
    type FormEvent,
    type ReactNode,
} from 'react';
import { Pencil, Trash2, Undo2 } from '@/components/icons';
import type { AddressPlace } from '@/components/address-book/area-picker';
import QuantityStepper from '@/components/forms/quantity-stepper';
import ReasonTextarea from '@/components/forms/reason-textarea';
import Textarea from '@/components/forms/textarea';
import type { DiallingCode } from '@/components/forms/phone-field';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import {
    ChangePaymentChoices,
    SettlementSummary,
    type ChangePaymentMethod,
    type ChangePaymentOptions,
    type PayerAddressInput,
    type ChangeSettlement,
} from '@/components/orders/change-settlement';
import OrderAddressFields, {
    keyOf,
    OrderPhoneField,
} from '@/components/orders/order-address-fields';
import ProductSearchSelect, {
    ProductThumb,
    type ProductOption,
} from '@/components/product-search-select';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { isPositive, type Money } from '@/lib/money';
import type { PlatformFeeLine } from '@/types/orders';
import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { orderFieldExample } from '@/lib/order-field-example';

type Fields = Record<string, string | null>;

type Totals = Record<
    'subtotal' | 'discount' | 'delivery' | 'tax' | 'total',
    Money
> & { extra_charge?: Money; platform_fee?: PlatformFeeLine | null };

/** A request the editor sends: a Wayfinder route, or a URL posted to. */
export type EditorRequest = UrlMethodPair;

/** Who the order is for and where it goes, as the editor starts from it. */
export type OrderEditorDetails = {
    number: number;
    form: {
        customer: Fields | null;
        shipping_address: Fields | null;
        billing_address: Fields | null;
        customer_note: string | null;
    };
    places?: {
        shipping_address: AddressPlace | null;
        billing_address: AddressPlace | null;
    };
    dialling_codes?: DiallingCode[];
};

/** The Products, Pricing, Payment and Fulfilment tabs' starting point. */
export type OrderEditorAmend = {
    reference: string;
    lines_editable: boolean;
    lines: {
        id: string;
        sku: string;
        name: string;
        variant: string | null;
        quantity: number;
        /** Exact decimal string, as the server holds it. */
        unit_price: string;
        line_total: Money;
        price?: Money | null;
        image?: string | null;
    }[];
    discount: string;
    delivery: string;
    /** A wholesale order's one additional charge; null where there is none to set (D71). */
    extra_charge?: { amount: string; label: string | null } | null;
    totals: Totals;
    /** Saving moves money at once, so it waits for the total to be shown (D71). */
    settles_at_once?: boolean;
    /** How a business may pay for a change its wallet cannot cover (D71). */
    payment_options?: ChangePaymentOptions | null;
    payment?: {
        status: string;
        method: 'cod' | 'online' | 'partner_gateway';
        amount: Money;
    } | null;
    fulfilment?: { courier: string; delivery: string };
};

/** What this person may change; the server holds each of these again. */
export type OrderEditorPermissions = {
    edit_customer: boolean;
    edit_address: boolean;
    revise_items: boolean;
    revise_prices: boolean;
    edit_delivery: boolean;
};

type Line = {
    key: string;
    id: string | null;
    sku: string;
    name: string;
    variant: string | null;
    image: string | null;
    quantity: number;
    unitPrice: string;
    /** Whether the price was typed here; an untouched price is the server's to set. */
    priceTouched: boolean;
    removed: boolean;
    lineTotal: Money | null;
    /** The price as the server wrote it, where nobody here may change it. */
    price: Money | null;
};

type Preview =
    | {
          ok: true;
          totals: Record<
              | 'subtotal'
              | 'discount'
              | 'delivery'
              | 'tax'
              | 'total'
              | 'total_before'
              | 'difference',
              Money
          > & {
              extra_charge?: Money;
              platform_fee?: PlatformFeeLine | null;
              /** The delivery charge before, which follows the quantity and the address (D161). */
              delivery_before?: Money;
          };
          /** What a paid wholesale order's change takes or gives back (D71). */
          settlement?: ChangeSettlement;
          payment_consequence?: string;
          payment_consequence_label?: string;
          stock?: { sku: string; before: number; after: number }[];
          profit?: {
              net_selling: Money;
              product_base_price: Money | null;
              delivery_charge: Money;
              /** The Platform fee (D140); none on an order paid online before it. */
              platform_fee?: Money | null;
              platform_fee_percent?: string | null;
              gateway_fee?: Money;
              partner_profit: Money | null;
              banij_receivable: Money | null;
              unproven: boolean;
              negative: boolean;
          } | null;
      }
    | { ok: false; refusal?: string; field?: string; message: string };

type Tab =
    | 'customer'
    | 'address'
    | 'items'
    | 'pricing'
    | 'payment'
    | 'fulfilment';

const newKey = (): string =>
    typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? uuid()
        : `${Date.now()}-${Math.random().toString(36).slice(2)}`;

const initialLines = (amend: OrderEditorAmend | null): Line[] =>
    (amend?.lines ?? []).map((line) => ({
        key: line.id,
        id: line.id,
        sku: line.sku,
        name: line.name,
        variant: line.variant,
        image: line.image ?? null,
        quantity: line.quantity,
        unitPrice: line.unit_price,
        priceTouched: false,
        removed: false,
        lineTotal: line.line_total,
        price: line.price ?? null,
    }));

// A field saved empty and one never saved are the same: neither is a change.
const changedFields = (before: Fields | null, after: Fields | null): Fields =>
    Object.fromEntries(
        Object.entries(after ?? {}).filter(
            ([field, value]) => ((before ?? {})[field] ?? '') !== (value ?? ''),
        ),
    );

/**
 * What an order must keep filled in, as the server holds it
 * (ReviseOrderDetails::REQUIRED): each group is met by any one of its fields,
 * and a group the order never had is not asked for.
 */
const REQUIRED = {
    customer: [
        ['name', 'contact_name', 'business_name'],
        ['mobile', 'phone'],
    ],
    address: [
        ['line1', 'line_1', 'detailed_address'],
        ['name', 'contact_name'],
        ['mobile', 'contact_mobile', 'phone'],
    ],
};

/** The first field left empty from a group that must stay filled, or null. */
const emptiedField = (values: Fields, groups: string[][]): string | null => {
    for (const group of groups) {
        const present = group.filter((field) => field in values);

        if (
            present.length > 0 &&
            present.every((field) => (values[field] ?? '').trim() === '')
        ) {
            return present[0];
        }
    }

    return null;
};

const searchUrlFor = (base: string) => (term: string) =>
    `${base}${base.includes('?') ? '&' : '?'}search=${encodeURIComponent(term)}`;

/**
 * Edit order: one dialog for Banij staff and for the business that owns the
 * order (D38, D68), each seeing only what they may change.
 *
 * Customer, Address, Products (with photos, a quantity stepper and a product
 * search), Pricing and — for staff — Payment and Fulfilment. Nothing here
 * computes money: each change asks the server what saving would do, by doing
 * it and rolling it back, and the summary shows that answer. Every save is one
 * revision with a reason. There is no status control.
 */
export default function OrderEditorDialog({
    reference,
    details: currentDetails,
    amend: currentAmend,
    can,
    urls,
    staff = false,
    description,
    open: openProp,
    onOpenChange,
    size = 'default',
}: {
    reference: string;
    details: OrderEditorDetails;
    /** Null where the products and prices are not this person's to change. */
    amend: OrderEditorAmend | null;
    can: OrderEditorPermissions;
    urls: {
        save: EditorRequest;
        /** Null when there is nothing to work out before saving (details only). */
        preview: EditorRequest | null;
        /** Where the product picker searches; null when nothing can be added. */
        products: string | null;
    };
    /** Banij staff: the internal note, Payment and Fulfilment. */
    staff?: boolean;
    description?: string;
    /** When given, the page opens the editor too; otherwise it opens itself. */
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
    size?: 'default' | 'sm';
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const [ownOpen, setOwnOpen] = useState(false);
    const open = openProp ?? ownOpen;
    const setOpen = (next: boolean) =>
        onOpenChange ? onOpenChange(next) : setOwnOpen(next);
    // The order as the person sees it here: taken when the editor opens, and held
    // until it opens again. The page behind may move on to a newer version; what is
    // compared and sent stays against this one, so saving over somebody else's
    // change is refused every time, never only the first.
    const [{ details, amend }, setStart] = useState({
        details: currentDetails,
        amend: currentAmend,
    });
    const [tab, setTab] = useState<Tab>('customer');
    const [customer, setCustomer] = useState<Fields>(
        details.form.customer ?? {},
    );
    const [shipping, setShipping] = useState<Fields>(
        details.form.shipping_address ?? {},
    );
    const [billing, setBilling] = useState<Fields>(
        details.form.billing_address ?? {},
    );
    const [note, setNote] = useState(details.form.customer_note ?? '');
    const [lines, setLines] = useState<Line[]>(() => initialLines(amend));
    const [discount, setDiscount] = useState(amend?.discount ?? '0.00');
    const [delivery, setDelivery] = useState(amend?.delivery ?? '0.00');
    const extraStart = amend?.extra_charge ?? null;
    const [extra, setExtra] = useState(extraStart?.amount ?? '0.00');
    const [extraLabel, setExtraLabel] = useState(extraStart?.label ?? '');
    // Bumped on every reset, so the quantity steppers start again from the order.
    const [round, setRound] = useState(0);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewing, setPreviewing] = useState(false);
    // What the preview on screen was worked out for, and whether the last one failed.
    const [previewedFor, setPreviewedFor] = useState<unknown>(null);
    const [previewFailed, setPreviewFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const sequence = useRef(0);
    const submitting = useRef(false);
    const form = useForm({
        reason: '',
        internal_note: '',
        idempotency_key: newKey(),
    });
    // The request body is the editor's payload, set just before each preview.
    const http = useHttp<
        { base_revision: number },
        Preview | { data: Preview }
    >({ base_revision: details.number });
    const errors = form.errors as Record<string, string | undefined>;

    const hasLines = amend !== null && amend.lines_editable;
    const canItems = hasLines && can.revise_items;
    const canPrices = hasLines && can.revise_prices;
    const canDelivery = hasLines && can.edit_delivery;

    const reset = () => {
        const from = { details: currentDetails, amend: currentAmend };
        const charge = currentAmend?.extra_charge ?? null;
        setStart(from);
        setCustomer(from.details.form.customer ?? {});
        setShipping(from.details.form.shipping_address ?? {});
        setBilling(from.details.form.billing_address ?? {});
        setNote(from.details.form.customer_note ?? '');
        setLines(initialLines(from.amend));
        setDiscount(from.amend?.discount ?? '0.00');
        setDelivery(from.amend?.delivery ?? '0.00');
        setExtra(charge?.amount ?? '0.00');
        setExtraLabel(charge?.label ?? '');
        setRound((value) => value + 1);
        setPreview(null);
        setPreviewedFor(null);
        setTab('customer');
        form.setData({
            reason: '',
            internal_note: '',
            idempotency_key: newKey(),
        });
        form.clearErrors();
    };

    // It starts from the order as it stands each time it opens, so a save before
    // never comes back. While it is open, nothing typed is touched.
    const wasOpen = useRef(open);
    useLayoutEffect(() => {
        if (open && !wasOpen.current) {
            reset();
        }

        wasOpen.current = open;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const linesChanged = useMemo(() => {
        const start = initialLines(amend);

        return (
            lines.length !== start.length ||
            lines.some((line, index) => {
                const was = start[index];

                return (
                    !was ||
                    line.removed ||
                    line.id !== was.id ||
                    line.quantity !== was.quantity ||
                    line.unitPrice !== was.unitPrice
                );
            })
        );
    }, [lines, amend]);

    const extraChanged =
        extraStart !== null &&
        (extra !== extraStart.amount ||
            extraLabel.trim() !== (extraStart.label ?? ''));

    const changes = {
        customer:
            Object.keys(changedFields(details.form.customer, customer)).length >
                0 || note !== (details.form.customer_note ?? ''),
        address:
            Object.keys(changedFields(details.form.shipping_address, shipping))
                .length > 0 ||
            Object.keys(changedFields(details.form.billing_address, billing))
                .length > 0,
        items: linesChanged,
        pricing:
            extraChanged ||
            (amend !== null &&
                (discount !== amend.discount || delivery !== amend.delivery)),
    };

    const payload = useMemo(() => {
        const data: Record<string, unknown> = {
            base_revision: details.number,
            idempotency_key: form.data.idempotency_key,
        };
        const customerChanges = changedFields(details.form.customer, customer);
        const shippingChanges = changedFields(
            details.form.shipping_address,
            shipping,
        );
        const billingChanges = changedFields(
            details.form.billing_address,
            billing,
        );

        if (Object.keys(customerChanges).length > 0) {
            data.customer = customerChanges;
        }

        if (Object.keys(shippingChanges).length > 0) {
            data.shipping_address = shippingChanges;
        }

        if (Object.keys(billingChanges).length > 0) {
            data.billing_address = billingChanges;
        }

        if (note !== (details.form.customer_note ?? '')) {
            data.customer_note = note;
        }

        if (linesChanged) {
            data.lines = lines
                .filter((line) => !line.removed)
                .map((line) => {
                    const was = amend?.lines.find(
                        (original) => original.id === line.id,
                    );
                    const priced =
                        line.id === null
                            ? line.priceTouched
                            : was !== undefined &&
                              line.unitPrice !== was.unit_price;

                    return {
                        id: line.id,
                        sku: line.id === null ? line.sku : null,
                        quantity: line.quantity,
                        unit_price: priced
                            ? line.unitPrice.trim() || null
                            : null,
                    };
                });
        }

        if (amend !== null && discount !== amend.discount) {
            data.discount = discount.trim() || '0';
        }

        if (amend !== null && delivery !== amend.delivery) {
            data.delivery = delivery.trim() || '0';
        }

        if (extraChanged) {
            data.extra_charge = extra.trim() || '0';
            data.extra_charge_label = extraLabel.trim() || null;
        }

        return data;
    }, [
        customer,
        shipping,
        billing,
        note,
        lines,
        linesChanged,
        discount,
        delivery,
        extra,
        extraLabel,
        extraChanged,
        details,
        amend,
        form.data.idempotency_key,
    ]);

    const dirty = Object.keys(payload).length > 2;

    // Name, mobile and address stay filled in; the server refuses them empty too.
    const emptiedCustomer = changes.customer
        ? emptiedField(customer, REQUIRED.customer)
        : null;
    const emptiedAddress = changes.address
        ? emptiedField(shipping, REQUIRED.address)
        : null;
    const requiredMissing = emptiedCustomer !== null || emptiedAddress !== null;

    // Ask the server what saving would do, a moment after the last change.
    useEffect(() => {
        if (!open || !dirty || urls.preview === null) {
            setPreview(null);

            return;
        }

        const ticket = ++sequence.current;
        setPreviewFailed(false);
        const timer = window.setTimeout(() => {
            setPreviewing(true);
            http.transform(() => payload as { base_revision: number });
            http.submit(urls.preview as EditorRequest)
                .then((answer) => {
                    if (ticket === sequence.current) {
                        // The business's endpoint wraps its answer in `data`.
                        setPreview(
                            'data' in answer && answer.data
                                ? answer.data
                                : (answer as Preview),
                        );
                        setPreviewedFor(payload);
                    }
                })
                .catch(() => {
                    if (ticket === sequence.current) {
                        setPreview(null);
                        setPreviewFailed(true);
                    }
                })
                .finally(() => {
                    if (ticket === sequence.current) {
                        setPreviewing(false);
                    }
                });
        }, 450);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [payload, open, dirty, urls.preview?.url, attempt]);

    const close = async () => {
        if (form.processing) {
            return;
        }

        if (dirty || form.data.reason.trim() !== '') {
            const discard = await confirm({
                title: t('orders.amend.discard_title'),
                description: t('orders.amend.discard_body'),
                confirmLabel: t('orders.amend.discard'),
            });

            if (!discard) {
                return;
            }
        }

        setOpen(false);
        reset();
    };

    // What the change takes or gives back, on a paid wholesale order (D71).
    const settlement = preview?.ok ? (preview.settlement ?? null) : null;
    // Money is never moved on a total nobody has seen: what is on screen must be
    // for exactly what would be sent.
    const unseen =
        amend?.settles_at_once === true &&
        (linesChanged || changes.pricing || changes.address) &&
        (preview === null || previewedFor !== payload);
    const short = settlement !== null && settlement.shortfall !== null;
    // The business pays for such a change another way: that button takes Save's place.
    const paysInstead = !staff && short && amend?.payment_options != null;

    const send = (
        url: EditorRequest,
        more: Record<string, string | null | PayerAddressInput> = {},
    ) => {
        submitting.current = true;
        form.transform((data) => ({
            ...payload,
            // The total that was shown: saving stops if it no longer comes to that.
            ...(settlement !== null && preview?.ok
                ? { expected_total: preview.totals.total.amount }
                : {}),
            ...more,
            reason: data.reason.trim(),
            internal_note: staff ? data.internal_note.trim() || null : null,
            idempotency_key: data.idempotency_key,
        }));
        form.submit(url, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
            onError: (failed: Record<string, string>) => {
                // The figures on screen are no longer the server's: ask again.
                // They stay until the answer is in, so a method chosen to pay with, or
                // an address typed for it, is kept; nothing is sent meanwhile.
                if (amend?.settles_at_once === true) {
                    setPreviewedFor(null);
                    setAttempt((value) => value + 1);
                }

                if (
                    failed.discount ||
                    failed.delivery ||
                    failed.extra_charge ||
                    failed.extra_charge_label
                ) {
                    setTab('pricing');
                } else if (failed.lines) {
                    setTab('items');
                }
            },
            onFinish: () => {
                submitting.current = false;
            },
        });
    };

    const save = async (event: FormEvent) => {
        event.preventDefault();

        if (
            submitting.current ||
            form.processing ||
            !dirty ||
            short ||
            unseen
        ) {
            return;
        }

        // Money moves the moment this is saved, so it is said in so many words.
        const more = settlement?.additional ?? null;
        const less = settlement?.refund ?? null;

        if (more !== null || less !== null) {
            submitting.current = true;
            const yes = await confirm(
                more !== null
                    ? {
                          title: t('orders.changes.confirm_more_title', {
                              amount: more.formatted,
                          }),
                          description: t('orders.changes.confirm_more_body', {
                              amount: more.formatted,
                              available:
                                  settlement?.wallet_available?.formatted ?? '',
                          }),
                          confirmLabel: t('orders.changes.confirm_button'),
                          destructive: false,
                      }
                    : {
                          title: t('orders.changes.confirm_less_title', {
                              amount: less?.formatted ?? '',
                          }),
                          description: t('orders.changes.confirm_less_body', {
                              amount: less?.formatted ?? '',
                          }),
                          confirmLabel: t('orders.changes.confirm_button'),
                          destructive: false,
                      },
            );
            submitting.current = false;

            if (!yes) {
                return;
            }
        }

        send(urls.save);
    };

    // A business whose wallet is short pays another way; nothing changes until then.
    const payFor = (
        method: ChangePaymentMethod,
        gateway: string | null,
        address: PayerAddressInput | null,
    ) => {
        const options = amend?.payment_options;

        if (options && !submitting.current && !form.processing && !unseen) {
            send(
                { url: options.store, method: 'post' },
                { method, gateway, ...(address ? { address } : {}) },
            );
        }
    };

    const updateLine = (key: string, next: Partial<Line>) =>
        setLines((current) =>
            current.map((line) =>
                line.key === key ? { ...line, ...next } : line,
            ),
        );

    const addProduct = (option: ProductOption) =>
        setLines((current) => {
            const existing = current.find(
                (line) =>
                    !line.removed &&
                    line.sku.toUpperCase() === option.sku.toUpperCase(),
            );

            if (existing) {
                setRound((value) => value + 1);

                return current.map((line) =>
                    line.key === existing.key
                        ? { ...line, quantity: line.quantity + 1 }
                        : line,
                );
            }

            return [
                ...current,
                {
                    key: newKey(),
                    id: null,
                    sku: option.sku,
                    name: option.label,
                    variant: null,
                    image: option.image ?? null,
                    // The least it is sold in, on a wholesale order.
                    quantity: option.minimum ?? 1,
                    unitPrice: option.price.amount,
                    priceTouched: false,
                    removed: false,
                    lineTotal: null,
                    price: option.price,
                },
            ];
        });

    const removeLine = (line: Line) =>
        line.id === null
            ? setLines((current) =>
                  current.filter((other) => other.key !== line.key),
              )
            : updateLine(line.key, { removed: !line.removed });

    const codes = details.dialling_codes ?? [];

    // A wholesale order keeps the person's name as `contact_name`.
    const nameField = keyOf(details.form.customer ?? {}, [
        'name',
        'contact_name',
    ]);

    const customerText = (field: string) => (
        <div key={field} className="grid min-w-0 content-start gap-1.5">
            <Label htmlFor={`customer-${field}`}>
                {t(
                    `orders.revision.fields.${field === nameField ? 'name' : field}`,
                )}
            </Label>
            <Input
                id={`customer-${field}`}
                type={field === 'email' ? 'email' : 'text'}
                value={customer[field] ?? ''}
                disabled={!can.edit_customer || form.processing}
                onChange={(event) =>
                    setCustomer({ ...customer, [field]: event.target.value })
                }
                aria-invalid={errors[`customer.${field}`] ? true : undefined}
                autoComplete="off"
                placeholder={orderFieldExample(field, t)}
            />
            <InputError
                message={
                    errors[`customer.${field}`] ??
                    (emptiedCustomer === field
                        ? t('orders.revision.refused.name_required')
                        : undefined)
                }
            />
        </div>
    );

    const tabs: { key: Tab; label: string; hasError?: boolean }[] = [
        {
            key: 'customer',
            label: t('orders.amend.tabs.customer'),
            hasError:
                emptiedCustomer !== null ||
                Object.keys(errors).some((key) => key.startsWith('customer')),
        },
        {
            key: 'address',
            label: t('orders.amend.tabs.address'),
            hasError:
                emptiedAddress !== null ||
                Object.keys(errors).some((key) => key.includes('address')),
        },
        ...(amend !== null
            ? ([
                  {
                      key: 'items',
                      label: t('orders.amend.tabs.products'),
                      hasError: Boolean(errors.lines),
                  },
              ] as const)
            : []),
        // Nothing to set there for a business whose prices are Banij's.
        ...(amend !== null && (staff || canPrices || canDelivery)
            ? ([
                  {
                      key: 'pricing',
                      label: t('orders.amend.tabs.pricing'),
                      hasError: Boolean(
                          errors.discount ||
                          errors.delivery ||
                          errors.extra_charge ||
                          errors.extra_charge_label,
                      ),
                  },
              ] as const)
            : []),
        ...(staff && amend !== null
            ? ([
                  { key: 'payment', label: t('orders.amend.tabs.payment') },
                  {
                      key: 'fulfilment',
                      label: t('orders.amend.tabs.fulfilment'),
                  },
              ] as const)
            : []),
    ];

    const refusal = preview && !preview.ok ? preview.message : null;
    const changedSections = (
        Object.keys(changes) as (keyof typeof changes)[]
    ).filter((section) => changes[section]);
    const reasonShort = form.data.reason.trim().length < 10;

    return (
        <>
            <Button
                variant="outline"
                size={size}
                onClick={() => setOpen(true)}
                data-test="edit-order"
            >
                <Pencil className="size-4" aria-hidden="true" />
                {t('orders.amend.open')}
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => {
                    if (next) {
                        setOpen(true);
                    } else {
                        void close();
                    }
                }}
            >
                <DialogContent className="flex max-h-[94vh] w-[calc(100vw-1rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-5xl">
                    <DialogHeader className="border-b px-4 py-4 sm:px-6">
                        <DialogTitle className="text-lg break-words">
                            {t('orders.amend.title', { reference })}
                        </DialogTitle>
                        <DialogDescription className="sr-only">
                            {description ?? t('orders.amend.description')}
                        </DialogDescription>
                    </DialogHeader>

                    {/*
                        On a phone the whole form scrolls under the title — the
                        fields, the preview, the reason, then the buttons at its
                        end — rather than the fields squeezing into what a tall
                        fixed footer leaves of the sheet.
                    */}
                    <form
                        onSubmit={(event) => void save(event)}
                        className="flex min-h-0 flex-1 flex-col max-sm:overflow-y-auto max-sm:overscroll-contain"
                    >
                        <SectionTabs
                            className="shrink-0 scroll-px-4 px-4 sm:scroll-px-6 sm:px-6"
                            items={tabs}
                            active={tab}
                            onChange={(key) => setTab(key as Tab)}
                        />

                        <div className="grid min-h-0 flex-1 overflow-y-auto max-sm:flex-none max-sm:overflow-visible lg:grid-cols-[minmax(0,1fr)_19rem] lg:overflow-hidden">
                            <div className="min-w-0 space-y-6 p-4 sm:p-6 lg:overflow-y-auto">
                                <SectionTabPanel tab="customer" active={tab}>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {customerText(nameField)}
                                        {customerText('email')}
                                        <OrderPhoneField
                                            id="customer-mobile"
                                            label={t('orders.amend.mobile')}
                                            value={customer.mobile ?? null}
                                            codes={codes}
                                            disabled={
                                                !can.edit_customer ||
                                                form.processing
                                            }
                                            error={
                                                errors['customer.mobile'] ??
                                                (emptiedCustomer === 'mobile' ||
                                                emptiedCustomer === 'phone'
                                                    ? t(
                                                          'orders.revision.refused.mobile_required',
                                                      )
                                                    : undefined)
                                            }
                                            onChange={(value) =>
                                                setCustomer({
                                                    ...customer,
                                                    mobile: value,
                                                })
                                            }
                                        />
                                        {Object.keys(customer)
                                            .filter(
                                                (field) =>
                                                    ![
                                                        nameField,
                                                        'email',
                                                        'mobile',
                                                    ].includes(field),
                                            )
                                            .map((field) =>
                                                customerText(field),
                                            )}
                                    </div>
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="amend-note">
                                            {t('orders.revision.customer_note')}
                                        </Label>
                                        <Textarea
                                            id="amend-note"
                                            value={note}
                                            maxLength={2000}
                                            disabled={
                                                !can.edit_customer ||
                                                form.processing
                                            }
                                            onChange={(event) =>
                                                setNote(event.target.value)
                                            }
                                            placeholder={t(
                                                'placeholder.customer_note',
                                            )}
                                        />
                                        <InputError
                                            message={errors.customer_note}
                                        />
                                    </div>
                                </SectionTabPanel>

                                <SectionTabPanel tab="address" active={tab}>
                                    <section className="space-y-3">
                                        <h3 className="text-sm font-medium">
                                            {t(
                                                'orders.revision.shipping_address',
                                            )}
                                        </h3>
                                        <OrderAddressFields
                                            prefix="shipping_address"
                                            values={shipping}
                                            place={
                                                details.places
                                                    ?.shipping_address ?? null
                                            }
                                            codes={codes}
                                            editable={
                                                can.edit_address &&
                                                !form.processing
                                            }
                                            errors={errors}
                                            onChange={setShipping}
                                        />
                                    </section>
                                    {Object.keys(billing).length > 0 && (
                                        <section className="space-y-3">
                                            <h3 className="text-sm font-medium">
                                                {t(
                                                    'orders.revision.billing_address',
                                                )}
                                            </h3>
                                            <OrderAddressFields
                                                prefix="billing_address"
                                                values={billing}
                                                place={
                                                    details.places
                                                        ?.billing_address ??
                                                    null
                                                }
                                                codes={codes}
                                                editable={
                                                    can.edit_address &&
                                                    !form.processing
                                                }
                                                errors={errors}
                                                onChange={setBilling}
                                            />
                                        </section>
                                    )}
                                </SectionTabPanel>

                                {amend !== null && (
                                    <SectionTabPanel tab="items" active={tab}>
                                        {!amend.lines_editable && (
                                            <p className="text-muted-foreground text-sm">
                                                {t(
                                                    'orders.amend.items_read_only',
                                                )}
                                            </p>
                                        )}
                                        {canPrices && (
                                            <p className="text-muted-foreground text-xs">
                                                {staff
                                                    ? t(
                                                          'orders.amend.staff_price_hint',
                                                      )
                                                    : t(
                                                          'orders.amend.price_limits',
                                                      )}
                                            </p>
                                        )}
                                        <ul
                                            className="space-y-2"
                                            data-test="editor-lines"
                                        >
                                            {lines.map((line) => (
                                                <EditorLine
                                                    key={line.key}
                                                    line={line}
                                                    round={round}
                                                    canItems={canItems}
                                                    canPrices={canPrices}
                                                    disabled={form.processing}
                                                    onQuantity={(quantity) =>
                                                        updateLine(line.key, {
                                                            quantity,
                                                        })
                                                    }
                                                    onPrice={(value) =>
                                                        updateLine(line.key, {
                                                            unitPrice: value,
                                                            priceTouched: true,
                                                        })
                                                    }
                                                    onRemove={() =>
                                                        removeLine(line)
                                                    }
                                                />
                                            ))}
                                        </ul>
                                        <InputError message={errors.lines} />
                                        {canItems && urls.products && (
                                            <div className="bg-surface-subtle space-y-2 rounded-xl border border-dashed p-3">
                                                <Label>
                                                    {t(
                                                        'orders.amend.add_product',
                                                    )}
                                                </Label>
                                                <ProductSearchSelect
                                                    value=""
                                                    selectedLabel={null}
                                                    searchUrl={searchUrlFor(
                                                        urls.products,
                                                    )}
                                                    disabled={form.processing}
                                                    ariaLabel={t(
                                                        'orders.amend.add_product',
                                                    )}
                                                    onSelect={addProduct}
                                                    onClear={() => undefined}
                                                    inline
                                                />
                                            </div>
                                        )}
                                    </SectionTabPanel>
                                )}

                                {amend !== null && (
                                    <SectionTabPanel tab="pricing" active={tab}>
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <MoneyInput
                                                id="amend-discount"
                                                name="discount"
                                                label={t(
                                                    'orders.amend.fields.discount',
                                                )}
                                                value={discount}
                                                onChange={setDiscount}
                                                disabled={
                                                    !canPrices ||
                                                    form.processing
                                                }
                                                error={errors.discount}
                                            />
                                            <MoneyInput
                                                id="amend-delivery"
                                                name="delivery"
                                                label={t(
                                                    'orders.amend.fields.delivery',
                                                )}
                                                value={delivery}
                                                onChange={setDelivery}
                                                disabled={
                                                    !canDelivery ||
                                                    form.processing
                                                }
                                                error={errors.delivery}
                                            />
                                            {extraStart !== null && (
                                                <>
                                                    <MoneyInput
                                                        id="amend-extra"
                                                        name="extra_charge"
                                                        label={t(
                                                            'orders.amend.fields.extra_charge',
                                                        )}
                                                        value={extra}
                                                        onChange={setExtra}
                                                        disabled={
                                                            !canPrices ||
                                                            form.processing
                                                        }
                                                        error={
                                                            errors.extra_charge
                                                        }
                                                    />
                                                    <div className="grid content-start gap-2">
                                                        <Label htmlFor="amend-extra-label">
                                                            {t(
                                                                'orders.amend.fields.extra_charge_label',
                                                            )}
                                                        </Label>
                                                        <Input
                                                            id="amend-extra-label"
                                                            value={extraLabel}
                                                            maxLength={80}
                                                            disabled={
                                                                !canPrices ||
                                                                form.processing
                                                            }
                                                            onChange={(event) =>
                                                                setExtraLabel(
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder={t(
                                                                'placeholder.extra_charge',
                                                            )}
                                                        />
                                                        <InputError
                                                            message={
                                                                errors.extra_charge_label
                                                            }
                                                        />
                                                    </div>
                                                </>
                                            )}
                                        </div>
                                        <TotalsList
                                            totals={
                                                preview?.ok
                                                    ? preview.totals
                                                    : amend.totals
                                            }
                                        />
                                    </SectionTabPanel>
                                )}

                                {staff && amend !== null && (
                                    <SectionTabPanel tab="payment" active={tab}>
                                        {amend.payment && (
                                            <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                                <Fact
                                                    label={t(
                                                        'orders.amend.payment.status',
                                                    )}
                                                >
                                                    {amend.payment.status}
                                                </Fact>
                                                <Fact
                                                    label={t(
                                                        'orders.amend.payment.method',
                                                    )}
                                                >
                                                    {t(
                                                        `orders.amend.payment.${amend.payment.method}`,
                                                    )}
                                                </Fact>
                                                <Fact
                                                    label={t(
                                                        'orders.amend.payment.amount',
                                                    )}
                                                >
                                                    <MoneyAmount
                                                        amount={
                                                            amend.payment.amount
                                                        }
                                                    />
                                                </Fact>
                                                {preview?.ok &&
                                                    preview.payment_consequence_label && (
                                                        <Fact
                                                            label={t(
                                                                'orders.amend.payment.consequence',
                                                            )}
                                                        >
                                                            {
                                                                preview.payment_consequence_label
                                                            }
                                                        </Fact>
                                                    )}
                                            </dl>
                                        )}
                                    </SectionTabPanel>
                                )}

                                {staff && amend?.fulfilment && (
                                    <SectionTabPanel
                                        tab="fulfilment"
                                        active={tab}
                                    >
                                        <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                            <Fact
                                                label={t(
                                                    'orders.amend.fulfilment.courier',
                                                )}
                                            >
                                                {amend.fulfilment.courier}
                                            </Fact>
                                            <Fact
                                                label={t(
                                                    'orders.amend.fulfilment.delivery',
                                                )}
                                            >
                                                {amend.fulfilment.delivery}
                                            </Fact>
                                        </dl>
                                    </SectionTabPanel>
                                )}
                            </div>

                            <aside
                                aria-live="polite"
                                className="bg-muted/40 min-w-0 space-y-4 border-t p-4 text-sm sm:p-6 lg:overflow-y-auto lg:border-t-0 lg:border-l"
                            >
                                {/* Beside the title, so the figures never move for it. */}
                                <h3 className="flex items-center gap-2 font-medium">
                                    {t('orders.amend.preview.title')}
                                    {dirty && previewing && (
                                        <Spinner
                                            aria-label={t(
                                                'orders.amend.preview.calculating',
                                            )}
                                        />
                                    )}
                                </h3>
                                {!dirty && (
                                    <p className="text-muted-foreground">
                                        {t('orders.amend.preview.unchanged')}
                                    </p>
                                )}
                                {changedSections.length > 0 && (
                                    <ul
                                        className="flex flex-wrap gap-1.5"
                                        aria-label={t(
                                            'orders.amend.changes.title',
                                        )}
                                    >
                                        {changedSections.map((section) => (
                                            <li key={section}>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setTab(section)
                                                    }
                                                    className="bg-background hover:bg-accent rounded-full border px-2.5 py-0.5 text-xs font-medium"
                                                >
                                                    {t(
                                                        `orders.amend.changes.${section}`,
                                                    )}
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {refusal && (
                                    <p className="text-danger" role="alert">
                                        {refusal}
                                    </p>
                                )}
                                {dirty && preview?.ok && (
                                    <PreviewSummary
                                        preview={preview}
                                        staff={staff}
                                    />
                                )}
                            </aside>
                        </div>

                        <div className="space-y-3 border-t px-4 py-4 sm:px-6">
                            <div className="grid gap-3 md:grid-cols-2">
                                <div className="grid content-start gap-2">
                                    <Label htmlFor="amend-reason">
                                        {t('orders.amend.reason')}
                                    </Label>
                                    <ReasonTextarea
                                        context="order_amend"
                                        id="amend-reason"
                                        value={form.data.reason}
                                        maxLength={1000}
                                        disabled={form.processing}
                                        onChange={(event) =>
                                            form.setData(
                                                'reason',
                                                event.target.value,
                                            )
                                        }
                                        aria-invalid={
                                            errors.reason ? true : undefined
                                        }
                                    />
                                    <InputError
                                        message={
                                            errors.reason ?? errors.revision
                                        }
                                    />
                                </div>
                                {staff && (
                                    <div className="grid gap-1.5 md:col-span-2">
                                        <Label htmlFor="amend-internal-note">
                                            {t('orders.amend.internal_note')}
                                        </Label>
                                        <Input
                                            id="amend-internal-note"
                                            value={form.data.internal_note}
                                            maxLength={2000}
                                            disabled={form.processing}
                                            onChange={(event) =>
                                                form.setData(
                                                    'internal_note',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder={t(
                                                'support.note_placeholder',
                                            )}
                                        />
                                    </div>
                                )}
                            </div>
                            {!staff &&
                                short &&
                                settlement &&
                                amend?.payment_options && (
                                    <ChangePaymentChoices
                                        key={settlement.shortfall?.amount}
                                        settlement={settlement}
                                        options={amend.payment_options}
                                        processing={form.processing}
                                        disabled={
                                            reasonShort ||
                                            requiredMissing ||
                                            unseen
                                        }
                                        errors={errors}
                                        onChoose={payFor}
                                    />
                                )}
                            <InputError message={errors.wallet} />
                            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end">
                                {requiredMissing ? (
                                    <p
                                        className="text-danger text-xs sm:me-auto"
                                        role="alert"
                                        data-test="required-missing"
                                    >
                                        {t('orders.amend.required_missing')}
                                    </p>
                                ) : (
                                    dirty &&
                                    (reasonShort ? (
                                        <p className="text-muted-foreground text-xs sm:me-auto">
                                            {t('orders.amend.reason_needed')}
                                        </p>
                                    ) : unseen && previewFailed ? (
                                        <p
                                            className="text-danger flex items-center gap-2 text-xs sm:me-auto"
                                            role="alert"
                                        >
                                            {t('orders.amend.preview_failed')}
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    setAttempt(
                                                        (value) => value + 1,
                                                    )
                                                }
                                            >
                                                {t(
                                                    'orders.amend.preview_again',
                                                )}
                                            </Button>
                                        </p>
                                    ) : (
                                        unseen && (
                                            <p className="text-muted-foreground text-xs sm:me-auto">
                                                {t(
                                                    'orders.amend.preview_needed',
                                                )}
                                            </p>
                                        )
                                    ))
                                )}
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => void close()}
                                    disabled={form.processing}
                                >
                                    {t('orders.amend.cancel')}
                                </Button>
                                {!paysInstead && (
                                    <Button
                                        type="submit"
                                        data-test="save-order-edit"
                                        disabled={
                                            form.processing ||
                                            !dirty ||
                                            reasonShort ||
                                            requiredMissing ||
                                            short ||
                                            unseen ||
                                            (preview !== null && !preview.ok)
                                        }
                                    >
                                        {form.processing && <Spinner />}
                                        {form.processing
                                            ? t('orders.amend.saving')
                                            : t('orders.amend.save')}
                                    </Button>
                                )}
                            </div>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** One product on the order: photo, name, quantity, price and remove. */
function EditorLine({
    line,
    round,
    canItems,
    canPrices,
    disabled,
    onQuantity,
    onPrice,
    onRemove,
}: {
    line: Line;
    round: number;
    canItems: boolean;
    canPrices: boolean;
    disabled: boolean;
    onQuantity: (quantity: number) => void;
    onPrice: (value: string) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const label = line.variant ? `${line.name} — ${line.variant}` : line.name;

    return (
        <li
            className={cn(
                'bg-card flex flex-wrap items-center gap-3 rounded-xl border p-3',
                line.removed && 'bg-muted/40 opacity-70',
            )}
            data-test="editor-line"
        >
            <ProductThumb
                src={line.image}
                label={label}
                className="size-14 rounded-lg"
            />
            <div className="min-w-0 flex-1 basis-44 space-y-0.5">
                <p
                    className={cn(
                        'text-sm font-medium break-words',
                        line.removed && 'line-through',
                    )}
                >
                    {label}
                    {line.id === null && (
                        <span className="bg-brand-subtle text-brand ms-2 rounded-full px-2 py-0.5 text-[11px] font-medium">
                            {t('orders.amend.new_line')}
                        </span>
                    )}
                </p>
                <p className="text-muted-foreground font-mono text-xs break-all">
                    {line.sku}
                </p>
                {line.removed ? (
                    <p className="text-muted-foreground text-xs">
                        {t('orders.amend.removed')}
                    </p>
                ) : (
                    line.lineTotal &&
                    !line.priceTouched && (
                        <p className="text-muted-foreground text-xs">
                            {t('orders.amend.fields.line_total')}:{' '}
                            <MoneyAmount amount={line.lineTotal} />
                        </p>
                    )
                )}
            </div>
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-1">
                    <span className="text-muted-foreground text-xs">
                        {t('orders.amend.fields.quantity')}
                    </span>
                    <QuantityStepper
                        key={`${line.key}-${round}`}
                        name={`quantity-${line.key}`}
                        defaultValue={line.quantity}
                        min={1}
                        max={9999}
                        label={t('orders.amend.quantity_of', {
                            product: label,
                        })}
                        disabled={!canItems || line.removed || disabled}
                        onCommit={onQuantity}
                    />
                </div>
                {canPrices ? (
                    <MoneyInput
                        id={`price-${line.key}`}
                        name={`price-${line.key}`}
                        label={t('orders.amend.fields.unit_price')}
                        value={line.unitPrice}
                        onChange={onPrice}
                        disabled={line.removed || disabled}
                        className="w-32"
                    />
                ) : (
                    <div className="grid gap-1">
                        <span className="text-muted-foreground text-xs">
                            {t('orders.amend.fields.unit_price')}
                        </span>
                        <span className="py-2 text-sm tabular-nums">
                            {line.price ? (
                                <MoneyAmount amount={line.price} />
                            ) : (
                                line.unitPrice
                            )}
                        </span>
                    </div>
                )}
                {canItems && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className={cn(
                            'size-9 shrink-0',
                            !line.removed && 'text-danger hover:text-danger',
                        )}
                        disabled={disabled}
                        onClick={onRemove}
                        aria-label={t(
                            line.removed
                                ? 'orders.amend.restore'
                                : 'orders.amend.remove',
                            { product: label },
                        )}
                        title={t(
                            line.removed
                                ? 'orders.amend.restore'
                                : 'orders.amend.remove',
                            { product: label },
                        )}
                    >
                        {line.removed ? (
                            <Undo2 className="size-4" aria-hidden="true" />
                        ) : (
                            <Trash2 className="size-4" aria-hidden="true" />
                        )}
                    </Button>
                )}
            </div>
        </li>
    );
}

/** What saving would do, exactly as the server answered. */
function PreviewSummary({
    preview,
    staff,
}: {
    preview: Extract<Preview, { ok: true }>;
    staff: boolean;
}) {
    const { t } = useTranslation();
    const profit = preview.profit;
    const deliveryBefore = preview.totals.delivery_before;

    return (
        <>
            <dl className="space-y-1.5">
                <Fact label={t('orders.amend.fields.total_before')} inline>
                    <MoneyAmount amount={preview.totals.total_before} />
                </Fact>
                <Fact label={t('orders.amend.fields.total')} inline>
                    <span className="font-semibold">
                        <MoneyAmount amount={preview.totals.total} />
                    </span>
                </Fact>
                {/* Staff have it with the other charges, on the Pricing tab. */}
                {!staff && preview.totals.platform_fee && (
                    <Fact label={t('platform_fee.included')} inline>
                        <MoneyAmount
                            amount={preview.totals.platform_fee.amount}
                        />
                    </Fact>
                )}
                {deliveryBefore &&
                    deliveryBefore.amount !==
                        preview.totals.delivery.amount && (
                        <Fact label={t('orders.amend.fields.delivery')} inline>
                            <MoneyAmount amount={deliveryBefore} />
                            {' → '}
                            <MoneyAmount amount={preview.totals.delivery} />
                        </Fact>
                    )}
                <Fact label={t('orders.amend.fields.difference')} inline>
                    <MoneyAmount amount={preview.totals.difference} />
                </Fact>
                {!preview.settlement && preview.payment_consequence_label && (
                    <Fact label={t('orders.amend.payment.consequence')} inline>
                        {preview.payment_consequence_label}
                    </Fact>
                )}
            </dl>
            {staff && preview.stock && preview.stock.length > 0 && (
                <ul className="text-muted-foreground space-y-1 text-xs">
                    {preview.stock.map((change) => (
                        <li key={change.sku} className="break-all">
                            {t('orders.amend.preview.stock', {
                                sku: change.sku,
                                before: change.before,
                                after: change.after,
                            })}
                        </li>
                    ))}
                </ul>
            )}
            {preview.settlement && (
                <SettlementSummary settlement={preview.settlement} />
            )}
            {profit && (
                <div className="space-y-1.5 border-t pt-3">
                    <h4 className="font-medium">
                        {staff
                            ? t('orders.amend.profit.title')
                            : t('orders.amend.profit.title_own')}
                    </h4>
                    <dl className="space-y-1.5">
                        <Fact
                            label={t('orders.amend.profit.net_selling')}
                            inline
                        >
                            <MoneyAmount amount={profit.net_selling} />
                        </Fact>
                        {profit.product_base_price && (
                            <Fact
                                label={t(
                                    'orders.amend.profit.product_base_price',
                                )}
                                inline
                            >
                                <MoneyAmount
                                    amount={profit.product_base_price}
                                />
                            </Fact>
                        )}
                        <Fact
                            label={t('orders.amend.profit.delivery_charge')}
                            inline
                        >
                            <MoneyAmount amount={profit.delivery_charge} />
                        </Fact>
                        {profit.platform_fee &&
                            isPositive(profit.platform_fee) && (
                                <Fact
                                    label={t(
                                        'orders.amend.profit.platform_fee',
                                        {
                                            percent:
                                                profit.platform_fee_percent ??
                                                '',
                                        },
                                    )}
                                    inline
                                >
                                    <MoneyAmount amount={profit.platform_fee} />
                                </Fact>
                            )}
                        {profit.gateway_fee &&
                            isPositive(profit.gateway_fee) && (
                                <Fact
                                    label={t('orders.amend.profit.gateway_fee')}
                                    inline
                                >
                                    <MoneyAmount amount={profit.gateway_fee} />
                                </Fact>
                            )}
                        {profit.partner_profit && (
                            <Fact
                                label={
                                    staff
                                        ? t(
                                              'orders.amend.profit.partner_profit',
                                          )
                                        : t('orders.amend.profit.your_profit')
                                }
                                inline
                            >
                                <span className="font-semibold">
                                    <MoneyAmount
                                        amount={profit.partner_profit}
                                    />
                                </span>
                            </Fact>
                        )}
                        {staff && profit.banij_receivable && (
                            <Fact
                                label={t(
                                    'orders.amend.profit.banij_receivable',
                                )}
                                inline
                            >
                                <MoneyAmount amount={profit.banij_receivable} />
                            </Fact>
                        )}
                    </dl>
                    {profit.unproven && (
                        <p className="text-muted-foreground text-xs">
                            {t('orders.amend.profit.unproven')}
                        </p>
                    )}
                    {profit.negative && (
                        <p className="text-danger text-xs">
                            {t('orders.amend.profit.negative')}
                        </p>
                    )}
                </div>
            )}
        </>
    );
}

function TotalsList({ totals }: { totals: Totals }) {
    const { t } = useTranslation();

    return (
        <dl className="max-w-sm space-y-1.5 text-sm">
            {(['subtotal', 'discount', 'delivery', 'tax'] as const).map(
                (key) => (
                    <Fact
                        key={key}
                        label={t(`orders.amend.fields.${key}`)}
                        inline
                    >
                        <MoneyAmount amount={totals[key]} />
                    </Fact>
                ),
            )}
            {totals.extra_charge && isPositive(totals.extra_charge) && (
                <Fact label={t('orders.amend.fields.extra_charge')} inline>
                    <MoneyAmount amount={totals.extra_charge} />
                </Fact>
            )}
            {totals.platform_fee && (
                <Fact
                    label={t('platform_fee.line', {
                        percent: totals.platform_fee.percent,
                    })}
                    inline
                >
                    <MoneyAmount amount={totals.platform_fee.amount} />
                </Fact>
            )}
            <Fact label={t('orders.amend.fields.total')} inline>
                <span className="font-semibold">
                    <MoneyAmount amount={totals.total} />
                </span>
            </Fact>
        </dl>
    );
}

function Fact({
    label,
    children,
    inline = false,
}: {
    label: string;
    children: ReactNode;
    inline?: boolean;
}) {
    return inline ? (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-end tabular-nums">{children}</dd>
        </div>
    ) : (
        <div className="space-y-0.5">
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}
