import { Head, Link, useForm, useHttp } from '@inertiajs/react';
import {
    ArrowLeft,
    Banknote,
    CreditCard,
    History,
    Minus,
    Plus,
    RotateCcw,
    Trash2,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import AreaPicker from '@/components/address-book/area-picker';
import type { AddressPlace } from '@/components/address-book/area-picker';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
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
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';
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
    from_reference: string;
    storefront: string;
    customer_name: string;
    customer_phone: string;
    customer_email: string;
    address: OrderFormAddress | null;
    items: { sku: string; label: string; quantity: number }[];
};

type Props = {
    storefronts: Storefront[];
    payment_windows: { minutes: number; label: string }[];
    default_payment_window: number;
    prefill: Prefill | null;
    urls: {
        products: string;
        quote: string;
        store: string;
        customers: string;
        back: string;
    };
};

const districtsUrl = districts.url();

// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

const MAX_QUANTITY = 10000;

const preferredMethod = (storefront: Storefront | undefined): PaymentMethod =>
    storefront?.payment_methods.includes('cod') || !storefront
        ? 'cod'
        : 'online';

/**
 * A Partner takes an order for their own customer (D68), on a page of its own.
 *
 * The storefront and customer first — typed, or an earlier customer of that
 * store filled in with their last address — then the address, the products
 * (searched by name or BPC, shown with photo, price and stock), and how the
 * customer pays: on delivery, or online from a link sent by SMS and/or email
 * within a time the Partner picks. The summary stays beside the form.
 *
 * Nothing is priced here: every change asks the server for a quote and shows
 * exactly what it answers (§36.1). One token for the page's whole life makes a
 * double click one order.
 */
export default function NewStoreOrder({
    storefronts,
    payment_windows,
    default_payment_window,
    prefill,
    urls,
}: Props) {
    const { t } = useTranslation();
    const [token, setToken] = useState(() => crypto.randomUUID());
    const [lines, setLines] = useState<Line[]>(() =>
        (prefill?.items ?? []).map((item) => ({
            sku: item.sku,
            label: item.label,
            image: null,
            stock: null,
            price: null,
            quantity: String(item.quantity),
        })),
    );
    const [quote, setQuote] = useState<Quote | null>(null);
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
            items: { sku: string; quantity: number }[];
            area_id: string;
            payment_method: PaymentMethod;
        },
        { data: Quote }
    >({
        storefront: '',
        discount: '',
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
    const method = form.data.payment_method;
    const online = method === 'online';
    const discountText = form.data.discount.trim();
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

    // The price: asked of the server whenever what is bought, where it goes
    // or how it is paid changes (online may carry the gateway fee, D54).
    useEffect(() => {
        if (storefront === '' || picked.length === 0) {
            return;
        }

        quoting.transform(() => ({
            storefront,
            discount: discountText,
            items: picked,
            area_id: place,
            payment_method: method,
        }));

        const sequence = ++quoteSequence.current;

        const timer = window.setTimeout(async () => {
            try {
                const answer = await quoting.post(urls.quote);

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
    }, [storefront, pickedKey, discountText, place, method, requote]);

    const shownQuote = picked.length === 0 ? null : quote;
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

    const chooseStorefront = (value: string) => {
        const next = storefronts.find((one) => one.value === value);

        form.setData((data) => ({
            ...data,
            storefront: value,
            payment_method: next?.payment_methods.includes(data.payment_method)
                ? data.payment_method
                : preferredMethod(next),
        }));
        // Another storefront sells other products, at its own prices.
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

    const step = (sku: string, by: number) =>
        setLines((previous) =>
            previous.map((line) =>
                line.sku === sku
                    ? {
                          ...line,
                          quantity: String(
                              Math.max(
                                  1,
                                  Math.min(
                                      MAX_QUANTITY,
                                      Number(line.quantity || 0) + by,
                                  ),
                              ),
                          ),
                      }
                    : line,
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

        setFilledFrom(customer.name);
    };

    const startOver = () => {
        form.reset();
        form.clearErrors();
        setLines([]);
        setQuote(null);
        setFilledFrom(null);
        setAddress((previous) => ({
            key: previous.key + 1,
            initial: null,
            postcode: '',
        }));
        setToken(crypto.randomUUID());
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((data) => ({
            ...data,
            token,
            area_id: place,
            items: picked,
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

        form.post(urls.store, {
            preserveScroll: true,
            onError: (formErrors) => {
                if ('expected_total' in formErrors) {
                    setRequote((count) => count + 1);
                }
            },
        });
    };

    const field = (
        name: 'customer_name' | 'customer_phone' | 'customer_email' | 'line1',
        label: string,
        props: { type?: string; required?: boolean; inputMode?: 'tel' } = {},
    ) => (
        <div className="grid gap-1.5">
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

    return (
        <>
            <Head title={t('store_orders.create.page_title')} />

            <PageContainer>
                <PageHeader
                    title={t('store_orders.create.page_title')}
                    description={t('store_orders.create.description')}
                    actions={
                        <div className="flex flex-wrap gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.back}>
                                    <ArrowLeft aria-hidden="true" />
                                    {t('store_orders.create.back')}
                                </Link>
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={startOver}
                            >
                                <RotateCcw aria-hidden="true" />
                                {t('store_orders.create.start_over')}
                            </Button>
                        </div>
                    }
                />

                {storefronts.length === 0 ? (
                    <p className="text-muted-foreground rounded-xl border p-6 text-sm">
                        {t('store_orders.create.no_storefronts')}
                    </p>
                ) : (
                    <form
                        onSubmit={submit}
                        className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_24rem] lg:items-start"
                    >
                        <div className="space-y-5">
                            {prefill && (
                                <p
                                    className="bg-surface-subtle flex items-center gap-2 rounded-lg border px-4 py-3 text-sm"
                                    data-test="repeating-order"
                                >
                                    <History
                                        className="text-muted-foreground size-4 shrink-0"
                                        aria-hidden="true"
                                    />
                                    {t('store_orders.create.repeating', {
                                        reference: prefill.from_reference,
                                    })}
                                </p>
                            )}

                            <Step
                                number={1}
                                title={t('store_orders.create.customer')}
                            >
                                <div className="grid gap-1.5">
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
                                    <InputError message={errors.storefront} />
                                </div>

                                <CustomerLookup
                                    searchUrl={customersUrl}
                                    disabled={storefront === ''}
                                    onPick={pickCustomer}
                                />
                                {filledFrom && (
                                    <p
                                        className="text-muted-foreground -mt-2 text-xs"
                                        data-test="customer-filled"
                                    >
                                        {t(
                                            'store_orders.create.customer_filled',
                                            {
                                                name: filledFrom,
                                            },
                                        )}
                                    </p>
                                )}

                                <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                                    {t('store_orders.create.customer_or_new')}
                                </p>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    {field(
                                        'customer_name',
                                        t('store_orders.create.customer_name'),
                                        { required: true },
                                    )}
                                    {field(
                                        'customer_phone',
                                        t('store_orders.create.customer_phone'),
                                        {
                                            type: 'tel',
                                            inputMode: 'tel',
                                            required: true,
                                        },
                                    )}
                                </div>
                                {field(
                                    'customer_email',
                                    t('store_orders.create.customer_email'),
                                    { type: 'email' },
                                )}
                            </Step>

                            <Step
                                number={2}
                                title={t('store_orders.create.address')}
                            >
                                <AreaPicker
                                    key={address.key}
                                    initial={address.initial}
                                    postcode={address.postcode}
                                    idPrefix="new-order"
                                    districtsUrl={districtsUrl}
                                    areasUrl={areasUrl}
                                    onChange={setPlace}
                                    error={
                                        errors.area_id ?? quoteErrors.area_id
                                    }
                                    onPostcodeChange={(postcode) =>
                                        form.setData('postcode', postcode)
                                    }
                                    postcodeError={errors.postcode}
                                />
                                {field(
                                    'line1',
                                    t('store_orders.create.line1'),
                                    { required: true },
                                )}
                            </Step>

                            <Step
                                number={3}
                                title={t('store_orders.create.items')}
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

                                {lines.length === 0 ? (
                                    <p className="text-muted-foreground rounded-lg border border-dashed px-4 py-6 text-center text-sm">
                                        {t(
                                            'store_orders.create.products_empty',
                                        )}
                                    </p>
                                ) : (
                                    <ul
                                        className="divide-y rounded-lg border"
                                        data-test="order-lines"
                                    >
                                        {lines.map((line) => {
                                            const priced = quoteLine(line.sku);
                                            const each =
                                                priced?.unit_price ??
                                                line.price;
                                            const quantity = Number(
                                                line.quantity,
                                            );

                                            return (
                                                <li
                                                    key={line.sku}
                                                    className="flex flex-wrap items-center gap-3 p-3 sm:flex-nowrap"
                                                    data-test="order-line"
                                                >
                                                    <ProductThumb
                                                        src={line.image}
                                                        label={line.label}
                                                        className="size-12"
                                                    />
                                                    <div className="min-w-0 flex-1">
                                                        <p className="truncate text-sm font-medium">
                                                            {line.label}
                                                        </p>
                                                        <p className="text-muted-foreground text-xs">
                                                            {line.sku}
                                                            {each &&
                                                                ` · ${t(
                                                                    'store_orders.create.each',
                                                                    {
                                                                        amount: each.formatted,
                                                                    },
                                                                )}`}
                                                        </p>
                                                        {line.stock !==
                                                            null && (
                                                            <p
                                                                className={cn(
                                                                    'text-xs',
                                                                    line.stock <
                                                                        Math.max(
                                                                            1,
                                                                            quantity,
                                                                        )
                                                                        ? 'text-destructive'
                                                                        : 'text-muted-foreground',
                                                                )}
                                                            >
                                                                {line.stock > 0
                                                                    ? t(
                                                                          'store_orders.create.in_stock',
                                                                          {
                                                                              count: line.stock,
                                                                          },
                                                                      )
                                                                    : t(
                                                                          'store_orders.create.out_of_stock',
                                                                      )}
                                                            </p>
                                                        )}
                                                    </div>

                                                    <div className="flex items-center gap-1">
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="icon"
                                                            className="size-8"
                                                            onClick={() =>
                                                                step(
                                                                    line.sku,
                                                                    -1,
                                                                )
                                                            }
                                                            disabled={
                                                                quantity <= 1
                                                            }
                                                            aria-label={t(
                                                                'store_orders.create.decrease',
                                                            )}
                                                        >
                                                            <Minus aria-hidden="true" />
                                                        </Button>
                                                        <Input
                                                            type="number"
                                                            min={1}
                                                            max={MAX_QUANTITY}
                                                            inputMode="numeric"
                                                            className="h-8 w-16 text-center tabular-nums"
                                                            value={
                                                                line.quantity
                                                            }
                                                            onChange={(event) =>
                                                                setQuantity(
                                                                    line.sku,
                                                                    event.target
                                                                        .value,
                                                                )
                                                            }
                                                            aria-label={t(
                                                                'store_orders.create.quantity',
                                                            )}
                                                        />
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="icon"
                                                            className="size-8"
                                                            onClick={() =>
                                                                step(
                                                                    line.sku,
                                                                    1,
                                                                )
                                                            }
                                                            aria-label={t(
                                                                'store_orders.create.increase',
                                                            )}
                                                        >
                                                            <Plus aria-hidden="true" />
                                                        </Button>
                                                    </div>

                                                    <div className="w-24 text-end text-sm">
                                                        {priced ? (
                                                            <MoneyAmount
                                                                amount={
                                                                    priced.line_total
                                                                }
                                                            />
                                                        ) : (
                                                            <span className="text-muted-foreground">
                                                                —
                                                            </span>
                                                        )}
                                                    </div>

                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-8"
                                                        onClick={() =>
                                                            setLines(
                                                                (previous) =>
                                                                    previous.filter(
                                                                        (
                                                                            other,
                                                                        ) =>
                                                                            other.sku !==
                                                                            line.sku,
                                                                    ),
                                                            )
                                                        }
                                                        aria-label={t(
                                                            'store_orders.create.remove_line',
                                                        )}
                                                    >
                                                        <Trash2 aria-hidden="true" />
                                                    </Button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                )}

                                <InputError
                                    message={errors.items ?? quoteErrors.items}
                                />
                            </Step>

                            <Step
                                number={4}
                                title={t('store_orders.paying.title')}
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
                                            store &&
                                            !store.payment_methods.includes(
                                                'cod',
                                            )
                                                ? t(
                                                      'store_orders.create.cod_unavailable',
                                                  )
                                                : store?.cod_maximum
                                                  ? `${t('store_orders.paying.cod_help')} ${t(
                                                        'store_orders.create.cod_maximum',
                                                        {
                                                            amount: store
                                                                .cod_maximum
                                                                .formatted,
                                                        },
                                                    )}`
                                                  : t(
                                                        'store_orders.paying.cod_help',
                                                    )
                                        }
                                        selected={method === 'cod'}
                                        disabled={
                                            !!store &&
                                            !store.payment_methods.includes(
                                                'cod',
                                            )
                                        }
                                        onSelect={() =>
                                            form.setData(
                                                'payment_method',
                                                'cod',
                                            )
                                        }
                                        test="method-cod"
                                    />
                                    <MethodCard
                                        icon={<CreditCard aria-hidden="true" />}
                                        title={t('store_orders.paying.online')}
                                        help={
                                            store &&
                                            !store.payment_methods.includes(
                                                'online',
                                            )
                                                ? t(
                                                      'store_orders.create.online_unavailable',
                                                  )
                                                : t(
                                                      'store_orders.paying.online_help',
                                                  )
                                        }
                                        selected={online}
                                        disabled={
                                            !!store &&
                                            !store.payment_methods.includes(
                                                'online',
                                            )
                                        }
                                        onSelect={() =>
                                            form.setData(
                                                'payment_method',
                                                'online',
                                            )
                                        }
                                        test="method-online"
                                    />
                                </div>
                                <InputError message={errors.payment_method} />

                                {online && (
                                    <div
                                        className="space-y-4 rounded-lg border p-4"
                                        data-test="online-options"
                                    >
                                        <div className="grid gap-2">
                                            <Label>
                                                {t(
                                                    'store_orders.paying.window',
                                                )}
                                            </Label>
                                            <div
                                                role="radiogroup"
                                                aria-label={t(
                                                    'store_orders.paying.window',
                                                )}
                                                className="flex flex-wrap gap-2"
                                            >
                                                {payment_windows.map(
                                                    (window) => (
                                                        <Button
                                                            key={window.minutes}
                                                            type="button"
                                                            role="radio"
                                                            aria-checked={
                                                                form.data
                                                                    .payment_window_minutes ===
                                                                window.minutes
                                                            }
                                                            size="sm"
                                                            variant={
                                                                form.data
                                                                    .payment_window_minutes ===
                                                                window.minutes
                                                                    ? 'default'
                                                                    : 'outline'
                                                            }
                                                            onClick={() =>
                                                                form.setData(
                                                                    'payment_window_minutes',
                                                                    window.minutes,
                                                                )
                                                            }
                                                        >
                                                            {window.label}
                                                        </Button>
                                                    ),
                                                )}
                                            </div>
                                            <p className="text-muted-foreground text-xs">
                                                {t(
                                                    'store_orders.paying.window_help',
                                                )}
                                            </p>
                                            <InputError
                                                message={
                                                    errors.payment_window_minutes
                                                }
                                            />
                                        </div>

                                        <fieldset className="grid gap-2">
                                            <legend className="mb-1 text-sm font-medium">
                                                {t(
                                                    'store_orders.paying.send_by',
                                                )}
                                            </legend>
                                            <label className="flex items-center gap-2 text-sm">
                                                <Checkbox
                                                    checked={form.data.send_sms}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        form.setData(
                                                            'send_sms',
                                                            checked === true,
                                                        )
                                                    }
                                                    data-test="send-sms"
                                                />
                                                {t(
                                                    'store_orders.paying.send_sms',
                                                )}
                                            </label>
                                            <label className="flex items-center gap-2 text-sm">
                                                <Checkbox
                                                    checked={
                                                        hasEmail &&
                                                        form.data.send_email
                                                    }
                                                    disabled={!hasEmail}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) =>
                                                        form.setData(
                                                            'send_email',
                                                            checked === true,
                                                        )
                                                    }
                                                    data-test="send-email"
                                                />
                                                {t(
                                                    'store_orders.paying.send_email',
                                                )}
                                            </label>
                                            {!hasEmail && (
                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        'store_orders.paying.send_email_needs_address',
                                                    )}
                                                </p>
                                            )}
                                            {!form.data.send_sms &&
                                                !(
                                                    hasEmail &&
                                                    form.data.send_email
                                                ) && (
                                                    <p className="text-muted-foreground text-xs">
                                                        {t(
                                                            'store_orders.paying.send_none',
                                                        )}
                                                    </p>
                                                )}
                                        </fieldset>
                                    </div>
                                )}
                            </Step>
                        </div>

                        <aside className="bg-surface-subtle space-y-4 rounded-xl border p-5 lg:sticky lg:top-4">
                            <h2 className="text-base font-semibold">
                                {t('store_orders.create.summary')}
                            </h2>

                            {shownQuote ? (
                                <ul className="divide-y text-sm">
                                    {shownQuote.lines.map((line) => (
                                        <li
                                            key={line.sku}
                                            className="flex justify-between gap-3 py-2"
                                        >
                                            <span className="min-w-0">
                                                <span className="block truncate font-medium">
                                                    {line.name}
                                                </span>
                                                <span className="text-muted-foreground text-xs">
                                                    {line.quantity} ×{' '}
                                                    {line.unit_price.formatted}
                                                </span>
                                            </span>
                                            <MoneyAmount
                                                amount={line.line_total}
                                            />
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="text-muted-foreground text-sm">
                                    {picked.length > 0 && quoting.processing
                                        ? t('store_orders.create.pricing')
                                        : t(
                                              'store_orders.create.summary_empty',
                                          )}
                                </p>
                            )}

                            <MoneyInput
                                id="new-order-discount"
                                name="discount"
                                label={t('store_orders.create.discount_label')}
                                value={form.data.discount}
                                onChange={(value) =>
                                    form.setData('discount', value)
                                }
                                helpText={t(
                                    'store_orders.create.discount_help',
                                )}
                                error={errors.discount ?? quoteErrors.discount}
                                disabled={storefront === ''}
                            />

                            {shownQuote && (
                                <dl className="space-y-1.5 border-t pt-3 text-sm">
                                    <SummaryRow
                                        label={t(
                                            'store_orders.create.subtotal',
                                        )}
                                    >
                                        <MoneyAmount
                                            amount={shownQuote.subtotal}
                                        />
                                    </SummaryRow>
                                    {shownQuote.discount.amount !== '0.00' && (
                                        <SummaryRow
                                            label={t(
                                                'store_orders.create.discount',
                                            )}
                                        >
                                            <MoneyAmount
                                                amount={shownQuote.discount}
                                                direction="debit"
                                            />
                                        </SummaryRow>
                                    )}
                                    <SummaryRow
                                        label={`${t('store_orders.create.delivery')}${
                                            shownQuote.delivery_area
                                                ? ` (${shownQuote.delivery_area.label})`
                                                : ''
                                        }`}
                                    >
                                        {shownQuote.delivery === null ? (
                                            <span className="text-muted-foreground text-xs">
                                                {t(
                                                    'store_orders.create.delivery_pick_place',
                                                )}
                                            </span>
                                        ) : shownQuote.delivery_free ? (
                                            t('delivery_charges.free')
                                        ) : (
                                            <MoneyAmount
                                                amount={shownQuote.delivery}
                                            />
                                        )}
                                    </SummaryRow>
                                    {shownQuote.delivery_weight && (
                                        <p className="text-muted-foreground text-end text-xs">
                                            {t(
                                                'store_orders.create.delivery_weight',
                                                {
                                                    kg: String(
                                                        shownQuote
                                                            .delivery_weight
                                                            .grams / 1000,
                                                    ),
                                                    amount: shownQuote
                                                        .delivery_weight.charge
                                                        .formatted,
                                                },
                                            )}
                                        </p>
                                    )}
                                    <SummaryRow
                                        label={t('store_orders.create.tax')}
                                    >
                                        <MoneyAmount amount={shownQuote.tax} />
                                    </SummaryRow>
                                    {shownQuote.payment_fee && (
                                        <SummaryRow
                                            label={t(
                                                'store_orders.create.payment_fee',
                                            )}
                                        >
                                            <MoneyAmount
                                                amount={shownQuote.payment_fee}
                                            />
                                        </SummaryRow>
                                    )}
                                    {shownQuote.total !== null && (
                                        <div className="flex items-center justify-between border-t pt-3 font-semibold">
                                            <dt>
                                                {online
                                                    ? t(
                                                          'store_orders.create.total_online',
                                                      )
                                                    : t(
                                                          'store_orders.create.total',
                                                      )}
                                            </dt>
                                            <dd data-test="order-total">
                                                <MoneyAmount
                                                    amount={shownQuote.total}
                                                    size="large"
                                                />
                                            </dd>
                                        </div>
                                    )}
                                </dl>
                            )}
                            <InputError message={errors.expected_total} />

                            <div className="grid gap-1.5">
                                <Label htmlFor="new-order-note">
                                    {t('store_orders.create.note')}
                                </Label>
                                <Textarea
                                    id="new-order-note"
                                    value={form.data.note}
                                    onChange={(event) =>
                                        form.setData('note', event.target.value)
                                    }
                                    maxLength={1000}
                                />
                                <InputError message={errors.note} />
                            </div>

                            <p className="text-muted-foreground text-xs">
                                {online
                                    ? t('store_orders.paying.window_help')
                                    : t('store_orders.create.cod_notice')}
                            </p>

                            <Button
                                type="submit"
                                className="w-full"
                                disabled={!canPlace}
                                data-test="place-store-order"
                            >
                                {form.processing
                                    ? t('store_orders.create.submitting')
                                    : t('store_orders.create.submit')}
                            </Button>
                            {!canPlace && !form.processing && (
                                <p className="text-muted-foreground text-center text-xs">
                                    {t('store_orders.create.ready_hint')}
                                </p>
                            )}
                        </aside>
                    </form>
                )}
            </PageContainer>
        </>
    );
}

/** One numbered block of the order form. */
function Step({
    number,
    title,
    children: content,
}: {
    number: number;
    title: string;
    children: ReactNode;
}) {
    return (
        <section className="bg-card space-y-4 rounded-xl border p-5">
            <h2 className="flex items-center gap-2.5 text-sm font-semibold">
                <span
                    aria-hidden="true"
                    className="bg-primary text-primary-foreground flex size-6 items-center justify-center rounded-full text-xs"
                >
                    {number}
                </span>
                {title}
            </h2>
            {content}
        </section>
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
                'focus-visible:ring-ring flex items-start gap-3 rounded-lg border p-4 text-start transition-colors focus-visible:ring-2 focus-visible:outline-none',
                selected
                    ? 'border-primary bg-primary/5 ring-primary ring-1'
                    : 'hover:bg-accent',
                disabled && 'cursor-not-allowed opacity-60',
            )}
        >
            <span
                className={cn(
                    'mt-0.5 [&_svg]:size-5',
                    selected ? 'text-primary' : 'text-muted-foreground',
                )}
            >
                {icon}
            </span>
            <span className="min-w-0">
                <span className="block text-sm font-medium">{title}</span>
                <span className="text-muted-foreground block text-xs">
                    {help}
                </span>
            </span>
        </button>
    );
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
            <dd className="text-end">{value}</dd>
        </div>
    );
}
