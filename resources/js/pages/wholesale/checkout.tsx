import { ArrowLeft, MapPin, Plus } from '@/components/icons';
import { RestrictedPage } from '@/components/restrictions/restricted-state';
import type { RestrictedPageProp } from '@/lib/restrictions';
import type { ComponentProps } from 'react';
import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import AddressController from '@/actions/App/Http/Controllers/Erp/AddressController';
import CheckoutCoupon from '@/components/checkout-coupon';
import WholesaleCheckoutController from '@/actions/App/Http/Controllers/Erp/WholesaleCheckoutController';
import AddressChoice from '@/components/address-book/address-choice';
import AddressDialog from '@/components/address-book/address-dialog';
import WholesaleOrderController from '@/actions/App/Http/Controllers/Erp/WholesaleOrderController';
import BackLink from '@/components/back-link';
import ChoiceGroup from '@/components/forms/choice-group';
import Textarea from '@/components/forms/textarea';
import InputError from '@/components/input-error';
import LineThumb from '@/components/line-thumb';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { isPositive } from '@/lib/money';
import { cn } from '@/lib/utils';
import { index as addressesIndex } from '@/routes/addresses';
import { areas, districts } from '@/routes/locations';
import { show as cartShow } from '@/routes/wholesale/cart';
import { show } from '@/routes/wholesale/checkout';
import { show as orderShow } from '@/routes/wholesale/orders';
import type { CheckoutSummary, WholesaleDestination } from '@/types/wholesale';
import PaymentMethodOption from '@/components/payment-method-option';

type Props = {
    checkout: CheckoutSummary;
};

/**
 * ERP wholesale checkout (§14).
 *
 * A review of what the server priced on this request. The page never totals,
 * discounts, taxes or charges delivery on anything: a coupon is sent as a code, an
 * address as the address, and every figure shown comes back from the server.
 */
function WholesaleCheckoutPage({ checkout }: Props) {
    const { t } = useTranslation();
    const { errors } = usePage().props;
    const coupon = checkout.coupon;

    return (
        <>
            <Head title={t('wholesale.checkout.title')} />

            <PageContainer>
                <BackLink
                    href={cartShow()}
                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-sm"
                >
                    <ArrowLeft className="size-4" aria-hidden="true" />
                    {t('wholesale.checkout.back_to_cart')}
                </BackLink>

                <PageHeader title={t('wholesale.checkout.title')} />

                <div className="grid grid-cols-1 items-start gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="min-w-0 space-y-4 sm:space-y-6">
                        {/*
                            Back from paying an order the Platform fee had moved
                            on from (D140): it was closed, nothing was charged,
                            and this page has the new total.
                        */}
                        {errors.platform_fee && (
                            <Notice tone="warning" role="alert">
                                {errors.platform_fee}
                            </Notice>
                        )}

                        <SectionCard
                            title={t('wholesale.checkout.items')}
                            contentClassName="p-0"
                        >
                            <ul className="divide-border divide-y">
                                {checkout.lines.map((line) => (
                                    <li
                                        key={line.id}
                                        className="flex items-center gap-3 px-4 py-4 sm:gap-4 sm:px-5"
                                    >
                                        <LineThumb
                                            name={line.name}
                                            quantity={line.quantity}
                                            image={line.image}
                                            className="size-16"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <p className="leading-snug font-medium break-words">
                                                {line.name}
                                            </p>
                                            <p className="text-muted-foreground font-mono text-xs">
                                                {line.sku}
                                                {line.variant
                                                    ? ` · ${line.variant}`
                                                    : ''}
                                            </p>
                                            <p className="text-muted-foreground text-xs tabular-nums">
                                                {t(
                                                    'wholesale.checkout.quantity_each',
                                                    {
                                                        quantity: line.quantity,
                                                        amount: line.unit_price
                                                            .formatted,
                                                    },
                                                )}
                                            </p>
                                        </div>
                                        <MoneyAmount
                                            amount={line.line_total}
                                            className="shrink-0 font-semibold"
                                        />
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>

                        {/* Only when there is a choice: a wholesale-only
                            package has its purchases delivered (D136). */}
                        {!checkout.pending_order &&
                            checkout.destinations.length > 1 && (
                                <DestinationPicker checkout={checkout} />
                            )}

                        <AddressPicker checkout={checkout} />

                        {/* Sent with Place order: the field belongs to its form by id. */}
                        {!checkout.pending_order && (
                            <SectionCard title={t('orders.pay.note')}>
                                <Textarea
                                    id="order-note"
                                    name="customer_note"
                                    form={PLACE_ORDER_FORM}
                                    rows={3}
                                    maxLength={1000}
                                    aria-label={t('orders.pay.note')}
                                    placeholder={t('placeholder.customer_note')}
                                />
                            </SectionCard>
                        )}

                        {/* A coupon code (D124): typed, or one Banij applied on its own. */}
                        <SectionCard title={t('wholesale.checkout.coupon')}>
                            <CheckoutCoupon
                                form={WholesaleCheckoutController.applyCoupon.form()}
                                coupon={coupon}
                                given={checkout.given_coupons ?? []}
                            />
                        </SectionCard>
                    </div>

                    <div className="min-w-0 space-y-4 lg:sticky lg:top-20 lg:self-start">
                        <SectionCard title={t('wholesale.checkout.summary')}>
                            <dl className="space-y-3 text-sm">
                                <SummaryRow
                                    label={t('wholesale.checkout.subtotal')}
                                >
                                    <MoneyAmount amount={checkout.subtotal} />
                                </SummaryRow>
                                {isPositive(checkout.discount) && (
                                    <SummaryRow
                                        label={t('wholesale.checkout.discount')}
                                    >
                                        <MoneyAmount
                                            amount={checkout.discount}
                                            direction="debit"
                                        />
                                    </SummaryRow>
                                )}
                                <SummaryRow
                                    label={`${t('wholesale.checkout.delivery')}${
                                        checkout.delivery_area
                                            ? ` (${checkout.delivery_area})`
                                            : ''
                                    }`}
                                >
                                    {!checkout.delivery_priced ? (
                                        <span className="text-muted-foreground">
                                            {t(
                                                checkout.delivery_problem
                                                    ? 'delivery_charges.not_set'
                                                    : 'wholesale.checkout.delivery_needs_address',
                                            )}
                                        </span>
                                    ) : checkout.delivery_free ? (
                                        t('delivery_charges.free')
                                    ) : (
                                        <MoneyAmount
                                            amount={
                                                checkout.delivery_charge ??
                                                checkout.delivery
                                            }
                                        />
                                    )}
                                </SummaryRow>
                                {checkout.delivery_weight && (
                                    <p className="text-muted-foreground text-end text-xs">
                                        {t(
                                            'store_orders.create.delivery_weight',
                                            {
                                                kg: String(
                                                    checkout.delivery_weight
                                                        .grams / 1000,
                                                ),
                                                amount: checkout.delivery_weight
                                                    .charge.formatted,
                                            },
                                        )}
                                    </p>
                                )}
                                {checkout.delivery_discount &&
                                    isPositive(checkout.delivery_discount) && (
                                        <SummaryRow
                                            label={t(
                                                'wholesale.checkout.delivery_discount',
                                            )}
                                        >
                                            <MoneyAmount
                                                amount={
                                                    checkout.delivery_discount
                                                }
                                                direction="debit"
                                            />
                                        </SummaryRow>
                                    )}
                                {isPositive(checkout.tax_added) && (
                                    <SummaryRow
                                        label={t('wholesale.checkout.tax')}
                                    >
                                        <MoneyAmount
                                            amount={checkout.tax_added}
                                        />
                                    </SummaryRow>
                                )}
                                {checkout.platform_fee && (
                                    <SummaryRow
                                        label={t('platform_fee.line', {
                                            percent:
                                                checkout.platform_fee.percent,
                                        })}
                                    >
                                        <MoneyAmount
                                            amount={
                                                checkout.platform_fee.amount
                                            }
                                        />
                                    </SummaryRow>
                                )}
                                <div className="bg-muted/60 -mx-4 flex items-baseline justify-between gap-3 border-t px-4 py-4 sm:-mx-5 sm:px-5">
                                    <dt className="font-medium">
                                        {t('wholesale.checkout.total')}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={checkout.total}
                                            size="large"
                                        />
                                    </dd>
                                </div>
                            </dl>

                            {/*
                                Tax per rate (D19). Inclusive tax appears here and
                                nowhere else: it is already inside the prices above,
                                and a second line would read as a second charge.
                            */}
                            {checkout.tax.length > 0 && (
                                <div className="border-border mt-4 border-t pt-3">
                                    <p className="text-muted-foreground mb-2 text-xs font-medium">
                                        {t('wholesale.checkout.tax_breakdown')}
                                    </p>
                                    <dl className="space-y-1.5">
                                        {checkout.tax.map((charge) => (
                                            <div
                                                key={`${charge.code}-${charge.rate_basis_points}-${charge.mode}`}
                                                className="text-muted-foreground flex items-start justify-between gap-3 text-xs"
                                            >
                                                <dt>
                                                    {t(
                                                        'billing.tax.checkout_line',
                                                        {
                                                            label: charge.label,
                                                            net: charge.net
                                                                .formatted,
                                                        },
                                                    )}
                                                    {charge.mode ===
                                                        'inclusive' &&
                                                        ` · ${t('billing.tax.checkout_included', { amount: charge.tax.formatted })}`}
                                                </dt>
                                                <dd className="tabular-nums">
                                                    {charge.tax.formatted}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </div>
                            )}
                        </SectionCard>

                        {checkout.pending_order && (
                            <PendingOrderNotice
                                order={checkout.pending_order}
                            />
                        )}

                        {!checkout.pending_order && (
                            <PlaceOrderPanel checkout={checkout} />
                        )}
                    </div>
                </div>
            </PageContainer>
        </>
    );
}

/** The Place order form, which the note in the left column belongs to. */
const PLACE_ORDER_FORM = 'wholesale-place-order';

/**
 * Choose how to pay and place the order in one step (P4-8, P4-9, amended
 * 2026-12-13): online goes straight to the payment page, the wallet takes the
 * total and the order is placed at once.
 *
 * Sends the method and the fingerprint of the summary on this page, never a
 * figure. The server confirms that summary and places the order in the same
 * request; if anything changed since the page opened, it refuses and says why
 * here, and the page shows the new summary.
 */
function PlaceOrderPanel({ checkout }: { checkout: CheckoutSummary }) {
    const { t } = useTranslation();
    const methods = checkout.payment_methods;
    const previous = checkout.confirmation?.payment_method.name;
    const usableMethods = methods.filter(
        (option) => option.sufficient !== false,
    );
    const [method, setMethod] = useState(
        usableMethods.some((option) => option.name === previous)
            ? (previous ?? '')
            : (usableMethods[0]?.name ?? ''),
    );
    const chosen = methods.find((option) => option.name === method);
    // The wallet carries a balance; a gateway never does.
    const byWallet = chosen?.balance !== undefined && chosen?.balance !== null;
    // Short, with something to spend: it pays that and the gateway the rest (D138).
    const walletPart = checkout.wallet_part ?? null;
    const [usePart, setUsePart] = useState(
        walletPart !== null &&
            checkout.confirmation?.pay_part_from_wallet === true,
    );
    const splitting = usePart && walletPart !== null && !byWallet;
    const total = splitting
        ? walletPart.online.formatted
        : checkout.total.formatted;

    return (
        <SectionCard title={t('orders.pay.title')}>
            <Form
                {...WholesaleOrderController.store.form()}
                id={PLACE_ORDER_FORM}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <input
                            type="hidden"
                            name="fingerprint"
                            value={checkout.fingerprint}
                        />

                        <fieldset className="space-y-2">
                            <legend className="mb-2 text-sm font-medium">
                                {t('wholesale.checkout.payment.legend')}
                            </legend>

                            {methods.map((option) => {
                                const part =
                                    option.balance &&
                                    option.sufficient === false
                                        ? (walletPart?.wallet ?? null)
                                        : null;

                                return (
                                    <PaymentMethodOption
                                        key={option.name}
                                        option={option}
                                        part={part}
                                        selected={
                                            part
                                                ? usePart
                                                : method === option.name
                                        }
                                        onSelect={() =>
                                            part
                                                ? setUsePart(!usePart)
                                                : setMethod(option.name)
                                        }
                                    />
                                );
                            })}

                            {usableMethods.length === 0 && (
                                <p className="text-danger text-sm">
                                    {t('wholesale.checkout.payment.none')}
                                </p>
                            )}
                        </fieldset>

                        {splitting && (
                            <>
                                <input
                                    type="hidden"
                                    name="wallet_part"
                                    value={walletPart.wallet.amount}
                                />
                                <dl
                                    className="space-y-3 border-t pt-4 text-sm"
                                    data-test="wallet-part"
                                >
                                    <SummaryRow
                                        label={t('wholesale.checkout.total')}
                                    >
                                        <MoneyAmount amount={checkout.total} />
                                    </SummaryRow>
                                    {walletPart.balance && (
                                        <SummaryRow
                                            label={t(
                                                'wholesale.checkout.split.balance',
                                            )}
                                        >
                                            <MoneyAmount
                                                amount={walletPart.balance}
                                            />
                                        </SummaryRow>
                                    )}
                                    <SummaryRow
                                        label={t(
                                            'wholesale.checkout.split.wallet',
                                        )}
                                    >
                                        <MoneyAmount
                                            amount={walletPart.wallet}
                                            direction="debit"
                                        />
                                    </SummaryRow>
                                    <SummaryRow
                                        label={t(
                                            'wholesale.checkout.split.online',
                                        )}
                                    >
                                        <MoneyAmount
                                            amount={walletPart.online}
                                            className="font-semibold"
                                        />
                                    </SummaryRow>
                                </dl>
                            </>
                        )}

                        <InputError
                            message={
                                errors.payment_method ??
                                errors.stock ??
                                errors.fingerprint ??
                                errors.confirmation ??
                                errors.coupon ??
                                errors.order ??
                                errors.cart ??
                                errors.addresses ??
                                errors.wallet ??
                                errors.customer_note
                            }
                        />

                        <Button
                            type="submit"
                            size="lg"
                            className="w-full"
                            disabled={
                                processing ||
                                method === '' ||
                                !checkout.ready_to_confirm
                            }
                            data-test="place-order"
                            data-tall
                        >
                            {processing && <Spinner />}
                            {processing
                                ? t('orders.pay.submitting')
                                : byWallet
                                  ? t('wholesale.checkout.place.wallet', {
                                        total,
                                    })
                                  : t('wholesale.checkout.place.online', {
                                        total,
                                    })}
                        </Button>
                        {checkout.delivery_problem && (
                            <Notice tone="warning" role="alert" inset>
                                {checkout.delivery_problem}
                            </Notice>
                        )}
                        {!checkout.ready_to_confirm &&
                            !checkout.delivery_problem && (
                                <p className="text-muted-foreground text-center text-xs">
                                    {checkout.destination === null
                                        ? t(
                                              'wholesale.checkout.place.needs_destination',
                                          )
                                        : checkout.destination === 'warehouse'
                                          ? t(
                                                'wholesale.checkout.place.needs_billing',
                                            )
                                          : t(
                                                'wholesale.checkout.place.needs_address',
                                            )}
                                </p>
                            )}
                    </>
                )}
            </Form>
        </SectionCard>
    );
}

/**
 * An order from this cart is already waiting for payment: the way to it, instead
 * of a second way to pay.
 */
function PendingOrderNotice({
    order,
}: {
    order: NonNullable<CheckoutSummary['pending_order']>;
}) {
    const { t } = useTranslation();

    return (
        <Notice
            tone="warning"
            role="status"
            title={t('orders.pay.pending_title')}
            action={
                <Link
                    href={orderShow(order.id)}
                    className="font-medium underline underline-offset-4"
                >
                    {t('orders.pay.pending_link', {
                        reference: order.reference,
                    })}
                </Link>
            }
        >
            <p>
                {t('orders.pay.pending_body', { reference: order.reference })}
            </p>
        </Notice>
    );
}

function SummaryRow({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}

/** Stable on purpose: the area picker refetches whenever this changes. */
const districtsUrl = districts.url();
const areasUrl = (district: string) => areas.url({ query: { district } });

/**
 * Where this order goes: one of the Partner's saved addresses, or a new one
 * added here with the address book's own form (saved to Addresses, then chosen).
 *
 * Choosing an address sets both billing and delivery. The page sends the chosen
 * address's identifier and nothing else; the delivery charge comes back from the
 * server.
 */
/**
 * Store at Banij Warehouse, or deliver to my address (D34, amended 2026-12-14):
 * the one choice the Partner makes, never a warehouse. Choosing saves it at
 * once, and the summary comes back priced for it.
 */
function DestinationPicker({ checkout }: { checkout: CheckoutSummary }) {
    const { t } = useTranslation();
    const [saving, setSaving] = useState(false);

    const choose = (destination: WholesaleDestination) => {
        if (destination === checkout.destination) {
            return;
        }

        router.put(
            WholesaleCheckoutController.chooseDestination.url(),
            { destination },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <SectionCard title={t('wholesale.checkout.destination.title')}>
            <ChoiceGroup<WholesaleDestination>
                name="destination"
                label={t('wholesale.checkout.destination.title')}
                className="[&_legend]:sr-only"
                tall
                value={checkout.destination ?? ''}
                onChange={choose}
                disabled={saving}
                choices={checkout.destinations.map((option) => ({
                    value: option.value,
                    label: option.label,
                    hint: option.hint,
                }))}
            />
            {saving && (
                <p
                    className="text-muted-foreground mt-3 flex items-center gap-2 text-xs"
                    role="status"
                >
                    <Spinner />
                    {t('wholesale.checkout.destination.saving')}
                </p>
            )}
        </SectionCard>
    );
}

function AddressPicker({ checkout }: { checkout: CheckoutSummary }) {
    const { t } = useTranslation();
    // Kept at Banij Warehouse, the address is only for the invoice and the payment.
    const billingOnly = checkout.destination === 'warehouse';
    const book = checkout.address_book;
    const [mode, setMode] = useState<'saved' | 'new'>(
        book.length === 0 ? 'new' : 'saved',
    );
    const [adding, setAdding] = useState(false);
    const [justAdded, setJustAdded] = useState<string | null>(null);
    const known = useRef(new Set(book.map((entry) => entry.id)));
    // Only the one in use: delivery is priced for it, and one that only looked
    // chosen could not be chosen.
    const [chosen, setChosen] = useState(checkout.selected_address_id ?? '');

    const [applying, setApplying] = useState(false);
    const [error, setError] = useState<string | undefined>(undefined);

    // Choosing an address puts it in use at once; there is no separate button.
    const apply = (id: string) => {
        setChosen(id);
        setError(undefined);

        if (id === checkout.selected_address_id) {
            return;
        }

        router.put(
            WholesaleCheckoutController.useAddress.url(),
            { address: id },
            {
                preserveScroll: true,
                onStart: () => setApplying(true),
                onFinish: () => setApplying(false),
                onError: (errors) => {
                    setError(errors.address);
                    setChosen(checkout.selected_address_id ?? '');
                },
            },
        );
    };

    // An address just added from here comes back in the book: put it in use.
    useEffect(() => {
        const fresh = book.find((entry) => !known.current.has(entry.id));
        book.forEach((entry) => known.current.add(entry.id));

        if (fresh) {
            setJustAdded(fresh.id);
            setMode('saved');
            apply(fresh.id);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [book]);

    const choices = [
        {
            key: 'saved' as const,
            icon: MapPin,
            title: t('wholesale.checkout.address.saved_tab'),
            help: t('wholesale.checkout.address.saved_tab_help', {
                count: book.length,
            }),
        },
        {
            key: 'new' as const,
            icon: Plus,
            title: t('wholesale.checkout.address.new_tab'),
            help: t('wholesale.checkout.address.new_tab_help'),
        },
    ];

    return (
        <SectionCard
            title={
                billingOnly
                    ? t('wholesale.checkout.destination.billing_title')
                    : t('wholesale.checkout.address.choose')
            }
            description={
                billingOnly
                    ? t('wholesale.checkout.destination.billing_hint')
                    : t('wholesale.checkout.address.choose_help')
            }
            actions={
                <Button
                    asChild
                    variant="ghost"
                    size="sm"
                    className="max-sm:-ml-3"
                >
                    <Link href={addressesIndex()}>
                        {t('wholesale.checkout.address.manage')}
                    </Link>
                </Button>
            }
        >
            <div
                role="radiogroup"
                aria-label={t('wholesale.checkout.address.choose')}
                className="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-2"
            >
                {choices.map((choice) => {
                    const selected = mode === choice.key;
                    const Icon = choice.icon;

                    return (
                        <button
                            key={choice.key}
                            type="button"
                            role="radio"
                            aria-checked={selected}
                            onClick={() => setMode(choice.key)}
                            data-test={`delivery-${choice.key}`}
                            className={cn(
                                'focus-visible:ring-ring flex items-center gap-3 rounded-xl border p-4 text-left transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                selected
                                    ? 'border-brand bg-brand-subtle ring-brand/20 ring-2'
                                    : 'border-border hover:bg-muted/60',
                            )}
                        >
                            <span
                                className={cn(
                                    'flex size-10 shrink-0 items-center justify-center rounded-lg',
                                    selected
                                        ? 'bg-brand text-brand-foreground'
                                        : 'bg-muted text-muted-foreground',
                                )}
                            >
                                <Icon className="size-5" aria-hidden="true" />
                            </span>
                            <span className="min-w-0">
                                <span className="block text-sm font-semibold">
                                    {choice.title}
                                </span>
                                <span className="text-muted-foreground block text-xs">
                                    {choice.help}
                                </span>
                            </span>
                        </button>
                    );
                })}
            </div>

            {mode === 'saved' &&
                (book.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('wholesale.checkout.address.none_saved')}
                    </p>
                ) : (
                    <div className="space-y-4">
                        {(() => (
                            <>
                                {justAdded && (
                                    <Notice
                                        tone="success"
                                        inset
                                        title={t(
                                            'wholesale.checkout.address.just_added_title',
                                        )}
                                    >
                                        {t(
                                            'wholesale.checkout.address.just_added',
                                        )}
                                    </Notice>
                                )}
                                <fieldset className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <legend className="sr-only">
                                        {t('wholesale.checkout.address.choose')}
                                    </legend>
                                    {book.map((entry) => {
                                        const selected = chosen === entry.id;

                                        return (
                                            <AddressChoice
                                                key={entry.id}
                                                address={entry}
                                                selected={selected}
                                                disabled={applying}
                                                onSelect={() => apply(entry.id)}
                                                data-test="checkout-address"
                                            >
                                                <span className="mt-1 flex flex-wrap gap-1.5">
                                                    {entry.is_default && (
                                                        <StatusPill
                                                            tone="neutral"
                                                            label={t(
                                                                'wholesale.checkout.address.default',
                                                            )}
                                                        />
                                                    )}
                                                    {entry.id ===
                                                        checkout.selected_address_id && (
                                                        <StatusPill
                                                            tone="success"
                                                            label={t(
                                                                'wholesale.checkout.address.in_use',
                                                            )}
                                                        />
                                                    )}
                                                </span>
                                                {!entry.has_postcode && (
                                                    <span className="text-warning text-xs">
                                                        {t(
                                                            'wholesale.checkout.address.postcode_missing',
                                                        )}
                                                    </span>
                                                )}
                                            </AddressChoice>
                                        );
                                    })}
                                </fieldset>

                                <InputError message={error} />
                                {applying && (
                                    <p className="text-muted-foreground flex items-center gap-2 text-xs">
                                        <Spinner />
                                        {t(
                                            'wholesale.checkout.address.applying',
                                        )}
                                    </p>
                                )}
                            </>
                        ))()}
                    </div>
                ))}

            {mode === 'new' && (
                <div className="border-border bg-muted/30 flex flex-col items-start gap-3 rounded-xl border border-dashed p-5">
                    <div className="space-y-1">
                        <p className="font-semibold">
                            {t('wholesale.checkout.address.new_title')}
                        </p>
                        <p className="text-muted-foreground text-sm">
                            {checkout.new_address?.can_create
                                ? t('wholesale.checkout.address.new_help')
                                : t('wholesale.checkout.address.no_permission')}
                        </p>
                    </div>
                    {checkout.new_address?.can_create && (
                        <Button
                            type="button"
                            onClick={() => setAdding(true)}
                            data-test="add-checkout-address"
                        >
                            <Plus aria-hidden="true" />
                            {t('wholesale.checkout.address.add_new')}
                        </Button>
                    )}
                </div>
            )}

            {checkout.new_address?.can_create && (
                <AddressDialog
                    open={adding}
                    onOpenChange={setAdding}
                    types={checkout.new_address.types}
                    diallingCodes={checkout.new_address.dialling_codes}
                    form={AddressController.store.form()}
                    districtsUrl={districtsUrl}
                    areasUrl={areasUrl}
                />
            )}
        </SectionCard>
    );
}

/**
 * Restricted by staff (D137), the page holds only the locked state, under its
 * own heading; none of its data was sent.
 */
export default function WholesaleCheckout(
    props: ComponentProps<typeof WholesaleCheckoutPage> & {
        restricted?: RestrictedPageProp;
    },
) {
    const { t } = useTranslation();

    if (props.restricted) {
        return (
            <RestrictedPage
                title={t('wholesale.checkout.title')}
                restriction={props.restricted}
            />
        );
    }

    return <WholesaleCheckoutPage {...props} />;
}

WholesaleCheckout.layout = {
    breadcrumbs: [
        {
            title: 'wholesale.checkout.title',
            href: show(),
        },
    ],
};
