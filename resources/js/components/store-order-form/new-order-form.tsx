import { useForm, useHttp } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import {
    Banknote,
    CreditCard,
    History,
    PackagePlus,
    Store,
    Trash2,
} from '@/components/icons';
import AreaPicker from '@/components/address-book/area-picker';
import type { AddressPlace } from '@/components/address-book/area-picker';
import type { DiallingCode } from '@/components/forms/phone-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import QuantityStepper from '@/components/forms/quantity-stepper';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import Notice from '@/components/notice';
import { OrderPhoneField } from '@/components/orders/order-address-fields';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import ProductSearchSelect, {
    ProductThumb,
} from '@/components/product-search-select';
import type { ProductOption } from '@/components/product-search-select';
import CustomerLookup from '@/components/store-order-form/customer-lookup';
import type {
    EarlierCustomer,
    OrderFormAddress,
} from '@/components/store-order-form/customer-lookup';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { useWideScreen } from '@/hooks/use-wide-screen';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';
import { uuid } from '@/lib/uuid';
import { areas, districts } from '@/routes/locations';

type PaymentMethod = 'cod' | 'online';

type Storefront = {
    value: string;
    label: string;
    /** How this storefront's customers may pay, as checkout answers it. */
    payment_methods: PaymentMethod[];
    /** The most it takes on delivery; null for no limit. */
    cod_maximum: Money | null;
};

type Quote = {
    /** The storefront coupon that gave the discount, when one did. */
    coupon?: string | null;
    lines: {
        sku: string;
        name: string;
        quantity: number;
        unit_price: Money;
        line_total: Money;
    }[];
    subtotal: Money;
    discount: Money;
    /** Null until an area is picked: the charge depends on its zone (D37, D46). */
    delivery: Money | null;
    delivery_area: { code: string; label: string } | null;
    delivery_free: boolean;
    delivery_weight: { grams: number; extra_kg: number; charge: Money } | null;
    tax: Money;
    /** The online payment fee, only when the customer pays it (D54). */
    payment_fee: Money | null;
    /** Null until the delivery charge is known. */
    total: Money | null;
};

type Line = {
    sku: string;
    label: string;
    image: string | null;
    stock: number | null;
    /** The storefront's price as the picker showed it; the quote is what counts. */
    price: Money | null;
    quantity: string;
};

type Prefill = {
    /** The order being repeated; null for one a shopper left unfinished (D99). */
    from_reference: string | null;
    storefront: string;
    customer_name: string;
    customer_phone: string;
    customer_email: string;
    address: OrderFormAddress | null;
    items: { sku: string; label: string; quantity: number }[];
};

/** What the server sends the form: its page's props, and the popup's JSON alike. */
export type NewOrderFormData = {
    storefronts: Storefront[];
    payment_windows: { minutes: number; label: string }[];
    default_payment_window: number;
    dialling_codes: DiallingCode[];
    prefill: Prefill | null;
    urls: {
        products: string;
        quote: string;
        store: string;
        customers: string;
        back: string;
    };
};

/** Where the form stands, for the popup around it. */
export type NewOrderFormState = { edited: boolean; placing: boolean };

const districtsUrl = districts.url();

// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

const MAX_QUANTITY = 10000;

/** The store of a business with no storefront: the business itself (ManualSalesChannel::VALUE). */
const BUSINESS = 'business';

/**
 * One rhythm in every card, so the rows of the customer card and the summary
 * stand level: 8px from a label to its field, and the same gap between fields.
 * On a computer that gap is the popup's spare height shared between the seven
 * rows, 24px at most: the last field always ends 16px above the card's edge.
 */
const FIELDS =
    'gap-y-4 xl:gap-y-[clamp(0.5rem,calc((100dvh-38.3125rem)/6),1.5rem)]';

/** Every card of the form: lists may open past its edge, and a slim heading. */
const CARD =
    'overflow-visible sm:[&_[data-slot=card-header]]:px-4 sm:[&_[data-slot=card-header]]:py-3 sm:[&_[data-slot=card-content]]:p-4';

const preferredMethod = (storefront: Storefront | undefined): PaymentMethod =>
    storefront?.payment_methods.includes('cod') || !storefront
        ? 'cod'
        : 'online';

/**
 * A Partner takes an order for their own customer (D68): one form, drawn in the
 * popup every New order button opens (D141) and on the page of its address.
 * What stands around it, and where its Start over button goes, is the caller's.
 *
 * The storefront (or, without one, the business's own name) and customer first
 * — typed, or an earlier customer of that store filled in with their last address — then the address, the products
 * (searched by name or BPC, shown with photo, price and stock), and how the
 * customer pays: on delivery, or online from a link sent by SMS and/or email
 * within a time the Partner picks. The summary stays beside the form.
 *
 * Nothing is priced here: every change asks the server for a quote and shows
 * exactly what it answers (§36.1). One token for the form's whole life makes a
 * double click one order.
 */
export default function NewOrderForm({
    storefronts,
    payment_windows,
    default_payment_window,
    dialling_codes,
    prefill,
    urls,
    popup = false,
    onPlaced,
    onState,
    children,
}: NewOrderFormData & {
    /** In the popup the form and its summary each scroll inside the window. */
    popup?: boolean;
    /** The order was placed, and its own page is open. */
    onPlaced?: () => void;
    /** Told whether closing now would lose something, and whether it is being placed. */
    onState?: (state: NewOrderFormState) => void;
    children: (parts: {
        body: ReactNode;
        startOver: () => void;
        /** What the order was started from, in words; null for a new one. */
        startedFrom: string | null;
    }) => ReactNode;
}) {
    const { t } = useTranslation();
    const wide = useWideScreen();
    const [token, setToken] = useState(() => uuid());
    const [connectionLost, setConnectionLost] = useState(false);
    const [startLines] = useState<Line[]>(() =>
        (prefill?.items ?? []).map((item) => ({
            sku: item.sku,
            label: item.label,
            image: null,
            stock: null,
            price: null,
            quantity: String(item.quantity),
        })),
    );
    const [lines, setLines] = useState<Line[]>(startLines);
    const [quote, setQuote] = useState<Quote | null>(null);
    const [placePicked, setPlacePicked] = useState(false);
    const [place, setPlace] = useState('');
    // The address the area picker opens on; a new key makes it open on another.
    const [address, setAddress] = useState<{
        key: number;
        initial: AddressPlace | null;
        postcode: string;
    }>({
        key: 0,
        initial: prefill?.address?.place ?? null,
        postcode: prefill?.address?.postcode ?? '',
    });
    const [phoneKey, setPhoneKey] = useState(0);
    const [filledFrom, setFilledFrom] = useState<string | null>(null);

    const initialStorefront =
        prefill?.storefront ??
        (storefronts.length === 1 ? storefronts[0].value : '');

    const form = useForm({
        storefront: initialStorefront,
        customer_name: prefill?.customer_name ?? '',
        customer_phone: prefill?.customer_phone ?? '',
        customer_email: prefill?.customer_email ?? '',
        line1: prefill?.address?.line1 ?? '',
        postcode: prefill?.address?.postcode ?? '',
        note: '',
        discount: '',
        coupon_code: '',
        payment_method: preferredMethod(
            storefronts.find((one) => one.value === initialStorefront),
        ),
        payment_window_minutes: default_payment_window,
        send_sms: true,
        send_email: true,
    });

    const quoting = useHttp<
        {
            storefront: string;
            discount: string;
            coupon_code: string;
            items: { sku: string; quantity: number }[];
            area_id: string;
            payment_method: PaymentMethod;
        },
        { data: Quote }
    >({
        storefront: '',
        discount: '',
        coupon_code: '',
        items: [],
        area_id: '',
        payment_method: 'cod',
    });
    // Only the newest quote's answer is shown.
    const quoteSequence = useRef(0);
    // Bumped to ask for a fresh quote when placing found the total had moved.
    const [requote, setRequote] = useState(0);

    const errors = form.errors as Record<string, string | undefined>;
    const quoteErrors = quoting.errors as Record<string, string | undefined>;
    const storefront = form.data.storefront;
    const store = storefronts.find((one) => one.value === storefront);
    const underBusinessName = storefront === BUSINESS;
    const method = form.data.payment_method;
    const online = method === 'online';
    const couponCode = form.data.coupon_code.trim();
    // A coupon replaces the hand discount: only one of them is ever sent.
    const discountText = couponCode === '' ? form.data.discount.trim() : '';
    const [couponText, setCouponText] = useState('');
    // Why the last code was not taken, until another is typed.
    const [couponError, setCouponError] = useState<string | undefined>();
    const hasEmail = form.data.customer_email.trim() !== '';

    const picked = useMemo(
        () =>
            lines
                .filter((line) => Number(line.quantity) > 0)
                .map((line) => ({
                    sku: line.sku,
                    quantity: Math.min(MAX_QUANTITY, Number(line.quantity)),
                })),
        [lines],
    );
    const pickedKey = JSON.stringify(picked);

    const productsUrl = useCallback(
        (term: string) =>
            `${urls.products}?${new URLSearchParams({ storefront, search: term })}`,
        [urls.products, storefront],
    );
    const customersUrl = useCallback(
        (term: string) =>
            `${urls.customers}?${new URLSearchParams({ storefront, search: term })}`,
        [urls.customers, storefront],
    );

    // A code that is not taken leaves the order: the box shows it again, marked,
    // and the order is priced without it.
    const refuseCoupon = (reason: string) => {
        setCouponText(couponCode);
        setCouponError(reason);
        form.setData('coupon_code', '');
    };

    // The price: asked of the server whenever what is bought, where it goes
    // or how it is paid changes (online may carry the gateway fee, D54).
    useEffect(() => {
        if (storefront === '' || picked.length === 0) {
            return;
        }

        quoting.transform(() => ({
            storefront,
            discount: discountText,
            coupon_code: couponCode,
            items: picked,
            area_id: place,
            payment_method: method,
        }));

        const sequence = ++quoteSequence.current;

        const timer = window.setTimeout(async () => {
            try {
                const answer = await quoting.post(urls.quote, {
                    onError: (refused) => {
                        if (
                            refused.coupon_code &&
                            sequence === quoteSequence.current
                        ) {
                            refuseCoupon(refused.coupon_code);
                        }
                    },
                });

                if (sequence === quoteSequence.current) {
                    setQuote(answer.data);
                }
            } catch {
                if (sequence === quoteSequence.current) {
                    setQuote(null);
                }
            }
        }, 300);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        storefront,
        pickedKey,
        discountText,
        couponCode,
        place,
        method,
        requote,
    ]);

    const shownQuote = picked.length === 0 ? null : quote;
    // Applied only once Banij's own price has the coupon in it, never before.
    const couponApplied =
        couponCode !== '' &&
        shownQuote?.coupon?.toLowerCase() === couponCode.toLowerCase();
    const couponChecking =
        couponCode !== '' && !couponApplied && quoting.processing;

    const applyCoupon = () => {
        const code = couponText.trim();

        if (code === '') {
            return;
        }

        if (picked.length === 0) {
            // A coupon is checked against what is bought.
            setCouponError(t('store_orders.create.coupon_products_first'));

            return;
        }

        setCouponError(undefined);
        form.setData('coupon_code', code);
        // The same code again after a dropped connection is asked again.
        setRequote((count) => count + 1);
    };
    const quoteReady =
        shownQuote !== null && shownQuote.total !== null && !quoting.processing;
    const methodOffered = store?.payment_methods.includes(method) ?? false;
    const canPlace =
        !form.processing &&
        storefront !== '' &&
        picked.length > 0 &&
        place !== '' &&
        methodOffered &&
        quoteReady;

    // What a person entered here, never what the form opened with: a storefront
    // or a way to pay is one tap to choose again, so neither counts.
    const edited =
        placePicked ||
        couponText.trim() !== '' ||
        form.data.coupon_code !== '' ||
        form.data.discount.trim() !== '' ||
        form.data.note.trim() !== '' ||
        form.data.customer_name !== (prefill?.customer_name ?? '') ||
        form.data.customer_phone !== (prefill?.customer_phone ?? '') ||
        form.data.customer_email !== (prefill?.customer_email ?? '') ||
        form.data.line1 !== (prefill?.address?.line1 ?? '') ||
        (lines !== startLines && lines.length + startLines.length > 0);
    const placing = form.processing;
    const tellState = useRef(onState);

    useEffect(() => {
        tellState.current = onState;
    });

    useEffect(() => {
        tellState.current?.({ edited, placing });
    }, [edited, placing]);

    const chooseStorefront = (value: string) => {
        const next = storefronts.find((one) => one.value === value);

        form.setData((data) => ({
            ...data,
            storefront: value,
            payment_method: next?.payment_methods.includes(data.payment_method)
                ? data.payment_method
                : preferredMethod(next),
        }));
        // Another storefront has its own prices.
        setLines([]);
        setQuote(null);
        setFilledFrom(null);
    };

    const addProduct = (option: ProductOption) =>
        setLines((previous) => {
            const existing = previous.find((line) => line.sku === option.sku);

            if (existing) {
                return previous.map((line) =>
                    line.sku === option.sku
                        ? {
                              ...line,
                              quantity: String(
                                  Math.min(
                                      MAX_QUANTITY,
                                      Number(line.quantity || 0) + 1,
                                  ),
                              ),
                          }
                        : line,
                );
            }

            return [
                ...previous,
                {
                    sku: option.sku,
                    label: option.label,
                    image: option.image ?? null,
                    stock: option.stock ?? null,
                    price: option.price,
                    quantity: '1',
                },
            ];
        });

    const setQuantity = (sku: string, quantity: string) =>
        setLines((previous) =>
            previous.map((line) =>
                line.sku === sku ? { ...line, quantity } : line,
            ),
        );

    const pickCustomer = (customer: EarlierCustomer) => {
        form.setData((data) => ({
            ...data,
            customer_name: customer.name,
            customer_phone: customer.mobile,
            customer_email: customer.email ?? '',
            line1: customer.address?.line1 ?? data.line1,
            postcode: customer.address?.postcode ?? data.postcode,
        }));

        if (customer.address) {
            setAddress((previous) => ({
                key: previous.key + 1,
                initial: customer.address?.place ?? null,
                postcode: customer.address?.postcode ?? '',
            }));
        }

        setPhoneKey((key) => key + 1);
        setFilledFrom(customer.name);
    };

    const startOver = () => {
        form.reset();
        form.clearErrors();
        setPhoneKey((key) => key + 1);
        setCouponText('');
        setCouponError(undefined);
        setLines([]);
        setQuote(null);
        setFilledFrom(null);
        setAddress((previous) => ({
            key: previous.key + 1,
            initial: null,
            postcode: '',
        }));
        setPlacePicked(false);
        setToken(uuid());
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((data) => ({
            ...data,
            token,
            area_id: place,
            items: picked,
            // A coupon replaces the hand discount: only one of them is sent.
            coupon_code: couponCode,
            discount: discountText,
            // Only compared by the server: a different total asks the
            // Partner to look again instead of placing a figure they did not see.
            expected_total: shownQuote?.total?.amount ?? '',
            ...(data.payment_method === 'online'
                ? {}
                : {
                      payment_window_minutes: undefined,
                      send_sms: undefined,
                      send_email: undefined,
                  }),
        }));

        setConnectionLost(false);
        form.post(urls.store, {
            preserveScroll: true,
            onSuccess: () => onPlaced?.(),
            // No answer reached the page: the order may still have been placed.
            // The same token places it once, so pressing Place again is safe.
            onNetworkError: () => {
                setConnectionLost(true);
            },
            onError: (formErrors) => {
                if ('expected_total' in formErrors) {
                    setRequote((count) => count + 1);
                }

                // Its limit for this customer is only known on placing.
                if (formErrors.coupon_code) {
                    refuseCoupon(formErrors.coupon_code);
                }
            },
        });
    };

    const field = (
        name: 'customer_name' | 'customer_email' | 'line1',
        label: string,
        props: { type?: string; required?: boolean; placeholder: string },
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={`new-order-${name}`}>{label}</Label>
            <Input
                id={`new-order-${name}`}
                value={form.data[name]}
                onChange={(event) => form.setData(name, event.target.value)}
                aria-invalid={errors[name] ? true : undefined}
                autoComplete="off"
                {...props}
            />
            <InputError message={errors[name]} />
        </div>
    );

    const quoteLine = (sku: string) =>
        shownQuote?.lines.find((line) => line.sku === sku.toUpperCase()) ??
        shownQuote?.lines.find((line) => line.sku === sku);

    const startedFrom =
        prefill === null
            ? null
            : prefill.from_reference === null
              ? t('store_orders.create.unfinished')
              : t('store_orders.create.repeating', {
                    reference: prefill.from_reference,
                });

    // What it comes to and the button that places it: at the end of the summary
    // on a computer, and in a bar that stays in view on anything smaller.
    const placeOrder = (
        <div className="space-y-4">
            {connectionLost && !form.processing && (
                <Notice tone="warning" role="alert" inset className="text-left">
                    <span data-test="connection-lost">
                        {t('store_orders.create.connection_lost')}
                    </span>
                </Notice>
            )}
            <InputError message={errors.expected_total} />
            <div className="flex flex-col gap-4 sm:max-xl:flex-row sm:max-xl:items-center sm:max-xl:justify-end sm:max-xl:gap-6">
                <div className="flex items-center justify-between gap-3">
                    <span className="text-sm font-semibold">
                        {online
                            ? t('store_orders.create.total_online')
                            : t('store_orders.create.total')}
                    </span>
                    {shownQuote && shownQuote.total !== null ? (
                        <span data-test="order-total" className="font-semibold">
                            <MoneyAmount
                                amount={shownQuote.total}
                                size="inherit"
                                className="text-lg tracking-tight"
                            />
                        </span>
                    ) : (
                        <NotYet />
                    )}
                </div>
                {/* As tall as Buy now on a product's page, and as wide as it on a tablet. */}
                <Button
                    type="submit"
                    size="lg"
                    data-tall=""
                    className="w-full sm:max-xl:w-55"
                    disabled={!canPlace}
                    data-test="place-store-order"
                >
                    {form.processing
                        ? t('store_orders.create.submitting')
                        : t('store_orders.create.submit')}
                </Button>
            </div>
        </div>
    );

    const cards = (
        <>
            <SectionCard
                title={t('store_orders.create.customer_and_address')}
                // The customer and area lists open over the card's edge.
                className={cn(CARD, 'lg:min-h-fit')}
                contentClassName={cn(
                    'grid grid-cols-2 content-start gap-x-3',
                    FIELDS,
                )}
            >
                <div className="grid content-start gap-2 max-sm:col-span-2 xl:col-span-2">
                    {underBusinessName ? (
                        // Nothing to choose: the order is the business's own (D144).
                        <>
                            <span className="text-sm leading-none font-medium">
                                {t('store_orders.create.sold_by')}
                            </span>
                            <p
                                className="flex min-h-10 items-center text-sm font-medium"
                                data-test="sold-by-business"
                            >
                                {store?.label}
                            </p>
                        </>
                    ) : (
                        <>
                            <Label htmlFor="new-order-storefront">
                                {t('store_orders.create.storefront')}
                            </Label>
                            <NativeSelect
                                id="new-order-storefront"
                                value={storefront}
                                onChange={(event) =>
                                    chooseStorefront(event.target.value)
                                }
                            >
                                <option value="">
                                    {t(
                                        'store_orders.create.storefront_placeholder',
                                    )}
                                </option>
                                {storefronts.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </>
                    )}
                    <InputError message={errors.storefront} />
                </div>
                <div className="min-w-0 max-sm:col-span-2 xl:col-span-2">
                    <CustomerLookup
                        searchUrl={customersUrl}
                        disabled={storefront === ''}
                        onPick={pickCustomer}
                    />
                    {filledFrom && (
                        <span
                            className="sr-only"
                            role="status"
                            data-test="customer-filled"
                        >
                            {t('store_orders.create.customer_filled', {
                                name: filledFrom,
                            })}
                        </span>
                    )}
                </div>
                <div className="max-sm:col-span-2 lg:col-span-2">
                    {field(
                        'customer_name',
                        t('store_orders.create.customer_name'),
                        {
                            required: true,
                            placeholder: t('placeholder.person'),
                        },
                    )}
                </div>
                <OrderPhoneField
                    // Opens again on the number of the customer picked, or on none.
                    key={phoneKey}
                    id="new-order-customer_phone"
                    label={t('store_orders.create.customer_phone')}
                    value={form.data.customer_phone}
                    codes={dialling_codes}
                    required
                    error={errors.customer_phone}
                    className="gap-2 max-sm:col-span-2 lg:col-span-2"
                    onChange={(value) => form.setData('customer_phone', value)}
                />
                <div className="col-span-2">
                    {field(
                        'customer_email',
                        t('store_orders.create.customer_email'),
                        { type: 'email', placeholder: 'email@example.com' },
                    )}
                </div>
                {/* District and area share a row in this card, however narrow it is. */}
                <div className="col-span-2 [&>div>div]:grid-cols-2 [&>div>div]:gap-3">
                    <AreaPicker
                        key={address.key}
                        initial={address.initial}
                        postcode={address.postcode}
                        idPrefix="new-order"
                        compact
                        districtsUrl={districtsUrl}
                        areasUrl={areasUrl}
                        onChange={setPlace}
                        onPick={() => setPlacePicked(true)}
                        error={errors.area_id ?? quoteErrors.area_id}
                        onPostcodeChange={(postcode) =>
                            form.setData('postcode', postcode)
                        }
                        postcodeError={errors.postcode}
                    />
                </div>
                <div className="col-span-2">
                    {field('line1', t('store_orders.create.line1'), {
                        placeholder: t('address.banij.detailed_placeholder'),
                        required: true,
                    })}
                </div>
            </SectionCard>

            <div className="flex min-w-0 flex-col gap-3 xl:min-h-0">
                <SectionCard
                    title={t('store_orders.create.items')}
                    className={cn(CARD, 'flex min-h-52 flex-1 flex-col')}
                    contentClassName="flex min-h-0 flex-1 flex-col gap-4"
                    actionsInline
                    actions={
                        lines.length > 0 ? (
                            <span className="bg-muted text-muted-foreground rounded-full px-2.5 py-0.5 text-xs font-medium tabular-nums">
                                {t('store_orders.create.lines_count', {
                                    count: lines.length,
                                })}
                            </span>
                        ) : undefined
                    }
                >
                    <ProductSearchSelect
                        value=""
                        selectedLabel={null}
                        searchUrl={productsUrl}
                        disabled={storefront === ''}
                        ariaLabel={t('store_orders.create.product')}
                        onSelect={addProduct}
                        onClear={() => undefined}
                    />
                    <InputError message={errors.items ?? quoteErrors.items} />
                    {lines.length === 0 ? (
                        <EmptyState
                            icon={PackagePlus}
                            title={t(
                                'store_orders.create.products_empty_title',
                            )}
                            description={
                                storefront === ''
                                    ? t(
                                          'store_orders.create.pick_storefront_first',
                                      )
                                    : t('store_orders.create.products_empty')
                            }
                            className="flex-1 rounded-lg border border-dashed py-4"
                        />
                    ) : (
                        // A long order scrolls here, so the rest stays in view.
                        <ul
                            className="@container divide-y overflow-y-auto rounded-lg border max-xl:max-h-80"
                            data-test="order-lines"
                        >
                            {lines.map((line) => (
                                <OrderLineRow
                                    key={line.sku}
                                    line={line}
                                    priced={quoteLine(line.sku)}
                                    pricing={quoting.processing}
                                    onQuantity={(quantity) =>
                                        setQuantity(line.sku, quantity)
                                    }
                                    onRemove={() =>
                                        setLines((previous) =>
                                            previous.filter(
                                                (other) =>
                                                    other.sku !== line.sku,
                                            ),
                                        )
                                    }
                                />
                            ))}
                        </ul>
                    )}
                </SectionCard>

                <SectionCard
                    title={t('store_orders.paying.title')}
                    className={CARD}
                    contentClassName="space-y-4"
                >
                    <div
                        role="radiogroup"
                        aria-label={t('store_orders.paying.title')}
                        className="grid gap-3 sm:grid-cols-2"
                    >
                        <MethodCard
                            icon={<Banknote aria-hidden="true" />}
                            title={t('store_orders.paying.cod')}
                            help={
                                store && !store.payment_methods.includes('cod')
                                    ? t('store_orders.create.cod_unavailable')
                                    : store?.cod_maximum
                                      ? t('store_orders.create.cod_maximum', {
                                            amount: store.cod_maximum.formatted,
                                        })
                                      : t('store_orders.paying.cod_short')
                            }
                            selected={method === 'cod'}
                            disabled={
                                !!store &&
                                !store.payment_methods.includes('cod')
                            }
                            onSelect={() =>
                                form.setData('payment_method', 'cod')
                            }
                            test="method-cod"
                        />
                        <MethodCard
                            icon={<CreditCard aria-hidden="true" />}
                            title={t('store_orders.paying.online')}
                            help={
                                store &&
                                !store.payment_methods.includes('online')
                                    ? t(
                                          'store_orders.create.online_unavailable',
                                      )
                                    : t('store_orders.paying.online_short')
                            }
                            selected={online}
                            disabled={
                                !!store &&
                                !store.payment_methods.includes('online')
                            }
                            onSelect={() =>
                                form.setData('payment_method', 'online')
                            }
                            test="method-online"
                        />
                    </div>
                    <InputError message={errors.payment_method} />

                    {online && (
                        <div
                            className="grid gap-x-3 gap-y-3 sm:grid-cols-2"
                            data-test="online-options"
                        >
                            <div className="grid content-start gap-2">
                                <Label htmlFor="new-order-window">
                                    {t('store_orders.paying.window')}
                                </Label>
                                <NativeSelect
                                    id="new-order-window"
                                    value={String(
                                        form.data.payment_window_minutes,
                                    )}
                                    onChange={(event) =>
                                        form.setData(
                                            'payment_window_minutes',
                                            Number(event.target.value),
                                        )
                                    }
                                >
                                    {payment_windows.map((window) => (
                                        <option
                                            key={window.minutes}
                                            value={window.minutes}
                                        >
                                            {window.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                                <InputError
                                    message={errors.payment_window_minutes}
                                />
                            </div>
                            <fieldset className="grid content-start">
                                <legend className="mb-2 text-sm leading-none font-medium">
                                    {t('store_orders.paying.send_by')}
                                </legend>
                                <div className="flex h-9 items-center gap-5 max-sm:h-10">
                                    <label className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={form.data.send_sms}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'send_sms',
                                                    checked === true,
                                                )
                                            }
                                            data-test="send-sms"
                                        />
                                        {t('store_orders.paying.send_sms')}
                                    </label>
                                    <label className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={
                                                hasEmail && form.data.send_email
                                            }
                                            disabled={!hasEmail}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'send_email',
                                                    checked === true,
                                                )
                                            }
                                            data-test="send-email"
                                        />
                                        {t('store_orders.paying.send_email')}
                                    </label>
                                </div>
                            </fieldset>
                            <p className="text-muted-foreground text-xs sm:col-span-2">
                                {!form.data.send_sms &&
                                !(hasEmail && form.data.send_email)
                                    ? t('store_orders.paying.send_none')
                                    : t('store_orders.paying.window_help')}
                            </p>
                        </div>
                    )}
                </SectionCard>
            </div>

            <SectionCard
                title={t('store_orders.create.summary')}
                className={cn(CARD, 'flex flex-col lg:min-h-fit')}
                contentClassName={cn('flex flex-1 flex-col', FIELDS)}
            >
                <div className="grid gap-2">
                    <Label htmlFor="new-order-coupon">
                        {t('store_orders.create.coupon')}
                    </Label>
                    {couponApplied ? (
                        // As high as the box it takes the place of, so no row moves.
                        <div className="bg-success-subtle flex h-9 items-center justify-between gap-2 rounded-lg ps-3 pe-1 text-sm">
                            <span
                                className="min-w-0 truncate font-medium"
                                data-test="coupon-applied"
                            >
                                {t('store_orders.create.coupon_applied', {
                                    code: shownQuote?.coupon ?? couponCode,
                                })}
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="h-7"
                                onClick={() => {
                                    form.setData('coupon_code', '');
                                    setCouponText('');
                                }}
                            >
                                {t('store_orders.create.coupon_remove')}
                            </Button>
                        </div>
                    ) : (
                        <div className="flex gap-2">
                            <Input
                                id="new-order-coupon"
                                value={couponText}
                                onChange={(event) => {
                                    setCouponText(event.target.value);
                                    setCouponError(undefined);

                                    // Another code is another question.
                                    if (couponCode !== '') {
                                        form.setData('coupon_code', '');
                                    }
                                }}
                                onKeyDown={(event) => {
                                    if (
                                        event.key === 'Enter' &&
                                        couponText.trim() !== ''
                                    ) {
                                        event.preventDefault();
                                        applyCoupon();
                                    }
                                }}
                                aria-invalid={couponError ? true : undefined}
                                placeholder={t(
                                    'store_orders.create.coupon_short',
                                )}
                                disabled={storefront === ''}
                                autoComplete="off"
                                className="uppercase placeholder:normal-case"
                                data-test="coupon-input"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                disabled={
                                    storefront === '' ||
                                    couponText.trim() === '' ||
                                    couponChecking
                                }
                                onClick={applyCoupon}
                                data-test="coupon-apply"
                            >
                                {couponChecking && <Spinner />}
                                {t('store_orders.create.coupon_apply')}
                            </Button>
                        </div>
                    )}
                    <InputError message={couponError} />
                </div>

                <div className="relative">
                    <MoneyInput
                        id="new-order-discount"
                        name="discount"
                        label={t('store_orders.create.discount')}
                        value={form.data.discount}
                        onChange={(value) => form.setData('discount', value)}
                        error={errors.discount ?? quoteErrors.discount}
                        disabled={storefront === '' || couponCode !== ''}
                    />
                    {/* On the label's own line, so the row is as high as every other. */}
                    <span className="text-muted-foreground absolute end-0 top-0 text-xs leading-3.5">
                        {t('store_orders.create.discount_short')}
                    </span>
                </div>

                <div className="flex flex-1 flex-col gap-2">
                    <Label htmlFor="new-order-note">
                        {t('store_orders.create.note')}
                    </Label>
                    <Textarea
                        id="new-order-note"
                        className="min-h-16 flex-1 resize-none"
                        value={form.data.note}
                        onChange={(event) =>
                            form.setData('note', event.target.value)
                        }
                        maxLength={1000}
                        placeholder={t('placeholder.customer_note')}
                    />
                    <InputError message={errors.note} />
                </div>

                {/* The rows are always there, so nothing moves when the price comes. */}
                <dl
                    className="space-y-2 border-t pt-4 text-sm"
                    aria-busy={quoting.processing}
                >
                    <SummaryRow label={t('store_orders.create.subtotal')}>
                        {shownQuote ? (
                            <MoneyAmount amount={shownQuote.subtotal} />
                        ) : (
                            <NotYet />
                        )}
                    </SummaryRow>
                    {shownQuote && shownQuote.discount.amount !== '0.00' && (
                        <SummaryRow label={t('store_orders.create.discount')}>
                            <MoneyAmount
                                amount={shownQuote.discount}
                                direction="debit"
                            />
                        </SummaryRow>
                    )}
                    <SummaryRow
                        label={`${t('store_orders.create.delivery')}${
                            shownQuote?.delivery_area
                                ? ` (${shownQuote.delivery_area.label})`
                                : ''
                        }`}
                    >
                        {!shownQuote ? (
                            <NotYet />
                        ) : shownQuote.delivery === null ? (
                            <span className="text-muted-foreground">
                                {t('address.select.area')}
                            </span>
                        ) : shownQuote.delivery_free ? (
                            t('delivery_charges.free')
                        ) : (
                            <MoneyAmount amount={shownQuote.delivery} />
                        )}
                    </SummaryRow>
                    {shownQuote?.delivery_weight && (
                        <p className="text-muted-foreground text-end text-xs">
                            {t('store_orders.create.delivery_weight', {
                                kg: String(
                                    shownQuote.delivery_weight.grams / 1000,
                                ),
                                amount: shownQuote.delivery_weight.charge
                                    .formatted,
                            })}
                        </p>
                    )}
                    <SummaryRow label={t('store_orders.create.tax')}>
                        {shownQuote ? (
                            <MoneyAmount amount={shownQuote.tax} />
                        ) : (
                            <NotYet />
                        )}
                    </SummaryRow>
                    {shownQuote?.payment_fee && (
                        <SummaryRow
                            label={t('store_orders.create.payment_fee')}
                        >
                            <MoneyAmount amount={shownQuote.payment_fee} />
                        </SummaryRow>
                    )}
                </dl>
                {wide && <div className="border-t pt-4">{placeOrder}</div>}
            </SectionCard>
        </>
    );

    const body =
        storefronts.length === 0 ? (
            <SectionCard className={popup ? 'm-4 sm:m-6' : undefined}>
                <EmptyState
                    icon={Store}
                    title={t('store_orders.create.no_storefronts_title')}
                    description={t('store_orders.create.no_storefronts')}
                />
            </SectionCard>
        ) : (
            <form
                onSubmit={submit}
                className={popup ? 'flex min-h-0 flex-1 flex-col' : 'space-y-3'}
                data-test="new-order-form"
            >
                <div
                    className={cn(
                        'flex flex-col gap-3',
                        popup &&
                            'bg-background min-h-0 flex-1 overflow-y-auto overscroll-contain p-3 sm:p-4',
                    )}
                >
                    {startedFrom && (
                        // In the popup on a computer its header says it instead.
                        <div
                            data-test="repeating-order"
                            className={cn(popup && 'xl:hidden')}
                        >
                            <Notice tone="info" icon={History} inset>
                                {startedFrom}
                            </Notice>
                        </div>
                    )}
                    <div
                        className={cn(
                            'grid gap-3 lg:grid-cols-2',
                            // One screen: customer 30%, products and payment 45%, summary 25%.
                            'xl:grid-cols-[minmax(0,30fr)_minmax(0,45fr)_minmax(0,25fr)]',
                            popup &&
                                'xl:min-h-0 xl:flex-1 xl:grid-rows-[minmax(0,1fr)]',
                        )}
                    >
                        {cards}
                    </div>
                </div>
                {!wide && (
                    <div
                        className={cn(
                            'bg-card px-4 py-3',
                            popup
                                ? 'shrink-0 border-t'
                                : 'rounded-xl border shadow-sm sm:px-5',
                        )}
                    >
                        {placeOrder}
                    </div>
                )}
            </form>
        );

    return children({ body, startOver, startedFrom });
}

/**
 * One product on the order: its photo, name, BPC and stock, the quantity
 * stepper, and the line total exactly as the server priced it.
 */
function OrderLineRow({
    line,
    priced,
    pricing,
    onQuantity,
    onRemove,
}: {
    line: Line;
    priced: Quote['lines'][number] | undefined;
    pricing: boolean;
    onQuantity: (quantity: string) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const quantity = Number(line.quantity);
    const each = priced?.unit_price ?? line.price;

    return (
        <li
            className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 p-3 @[30rem]:grid-cols-[minmax(0,1fr)_auto_6.5rem_auto]"
            data-test="order-line"
        >
            <div className="flex min-w-0 items-center gap-3">
                <ProductThumb
                    src={line.image}
                    label={line.label}
                    className="size-10 rounded-lg"
                />
                <div className="min-w-0 space-y-1">
                    <p
                        className="truncate text-sm font-medium"
                        title={`${line.label} · ${line.sku}`}
                    >
                        {line.label}
                    </p>
                    <div className="flex min-w-0 items-center gap-2">
                        {line.stock !== null && (
                            <span className="shrink-0">
                                <StatusPill
                                    tone={
                                        line.stock <= 0
                                            ? 'danger'
                                            : line.stock < Math.max(1, quantity)
                                              ? 'warning'
                                              : 'success'
                                    }
                                    label={
                                        line.stock <= 0
                                            ? t(
                                                  'store_orders.create.out_of_stock',
                                              )
                                            : line.stock < Math.max(1, quantity)
                                              ? t(
                                                    'store_orders.create.only_left',
                                                    {
                                                        count: line.stock,
                                                    },
                                                )
                                              : t(
                                                    'store_orders.create.in_stock',
                                                    {
                                                        count: line.stock,
                                                    },
                                                )
                                    }
                                />
                            </span>
                        )}
                        <span className="text-muted-foreground min-w-0 truncate font-mono text-xs">
                            {line.sku}
                        </span>
                    </div>
                </div>
            </div>

            <Button
                type="button"
                variant="ghost"
                size="icon"
                className="text-muted-foreground hover:text-danger size-9 self-start justify-self-end @[30rem]:order-4 @[30rem]:self-center"
                onClick={onRemove}
                aria-label={t('store_orders.create.remove_line')}
            >
                <Trash2 aria-hidden="true" />
            </Button>

            <QuantityStepper
                name={`quantity-${line.sku}`}
                min={1}
                max={MAX_QUANTITY}
                label={t('store_orders.create.quantity')}
                value={line.quantity}
                onValueChange={onQuantity}
                className="@[30rem]:order-2"
            />

            <div
                className={cn(
                    'space-y-1 text-end text-sm font-medium @[30rem]:order-3',
                    pricing && 'opacity-60',
                )}
            >
                {priced ? (
                    <MoneyAmount amount={priced.line_total} />
                ) : (
                    <span className="text-muted-foreground">—</span>
                )}
                {each && (
                    <p className="text-muted-foreground text-xs font-normal whitespace-nowrap tabular-nums">
                        {t('store_orders.create.each', {
                            amount: each.formatted,
                        })}
                    </p>
                )}
            </div>
        </li>
    );
}

/** A way to pay, as a card that is picked like a radio button. */
function MethodCard({
    icon,
    title,
    help,
    selected,
    disabled,
    onSelect,
    test,
}: {
    icon: ReactNode;
    title: string;
    help: string;
    selected: boolean;
    disabled: boolean;
    onSelect: () => void;
    test: string;
}) {
    return (
        <button
            type="button"
            role="radio"
            aria-checked={selected}
            disabled={disabled}
            onClick={onSelect}
            data-test={test}
            className={cn(
                'focus-visible:ring-ring flex min-h-18 items-center gap-3 rounded-lg border px-4 py-3 text-start transition-colors focus-visible:ring-2 focus-visible:outline-none',
                selected
                    ? 'border-brand bg-brand-subtle'
                    : 'border-input bg-card hover:bg-muted',
                disabled && 'cursor-not-allowed opacity-60',
            )}
        >
            <span className="text-muted-foreground shrink-0 [&_svg]:size-5">
                {icon}
            </span>
            <span className="min-w-0 flex-1 space-y-0.5">
                <span className="block text-sm font-semibold">{title}</span>
                <span className="text-muted-foreground block text-xs">
                    {help}
                </span>
            </span>
            <span
                aria-hidden="true"
                className={cn(
                    'flex size-4 shrink-0 items-center justify-center rounded-full border',
                    selected ? 'border-brand' : 'border-input',
                )}
            >
                {selected && <span className="bg-brand size-2 rounded-full" />}
            </span>
        </button>
    );
}

/** A figure the server has not worked out yet. */
function NotYet() {
    return <span className="text-muted-foreground">—</span>;
}

/** A label and its figure in the summary. */
function SummaryRow({
    label,
    children: value,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-end tabular-nums">{value}</dd>
        </div>
    );
}
