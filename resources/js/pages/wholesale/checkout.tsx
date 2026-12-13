import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft, Check, CreditCard, MapPin, Plus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import AddressController from '@/actions/App/Http/Controllers/Erp/AddressController';
import WholesaleCheckoutController from '@/actions/App/Http/Controllers/Erp/WholesaleCheckoutController';
import AddressDialog from '@/components/address-book/address-dialog';
import WholesaleOrderController from '@/actions/App/Http/Controllers/Erp/WholesaleOrderController';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import LineThumb from '@/components/line-thumb';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { isPositive } from '@/lib/money';
import { cn } from '@/lib/utils';
import { index as addressesIndex } from '@/routes/addresses';
import { areas, districts } from '@/routes/locations';
import { show as cartShow } from '@/routes/wholesale/cart';
import { show } from '@/routes/wholesale/checkout';
import { show as orderShow } from '@/routes/wholesale/orders';
import type { CheckoutSummary } from '@/types/wholesale';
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
export default function WholesaleCheckout({ checkout }: Props) {
    const { t } = useTranslation();
    const coupon = checkout.coupon;

    return (
        <>
            <Head title={t('wholesale.checkout.title')} />

            <PageContainer>
                <Link
                    href={cartShow()}
                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-sm"
                >
                    <ArrowLeft className="size-4" aria-hidden="true" />
                    {t('wholesale.checkout.back_to_cart')}
                </Link>

                <PageHeader
                    title={t('wholesale.checkout.title')}
                    description={t('wholesale.checkout.description')}
                />

                <CheckoutSteps checkout={checkout} />

                <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="min-w-0 space-y-6">
                        <SectionCard
                            title={t('wholesale.checkout.items')}
                            contentClassName="p-0"
                        >
                            <ul className="divide-border divide-y">
                                {checkout.lines.map((line) => (
                                    <li
                                        key={line.id}
                                        className="flex items-center gap-4 px-5 py-4"
                                    >
                                        <LineThumb
                                            name={line.name}
                                            quantity={line.quantity}
                                            image={line.image}
                                            className="size-16"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <p className="leading-snug font-medium">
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

                        <AddressPicker checkout={checkout} />

                        {/* A code kept on the cart from before: shown so it can be taken off. */}
                        {coupon && (
                            <SectionCard title={t('wholesale.checkout.coupon')}>
                                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                                    <div className="space-y-1">
                                        <StatusPill
                                            tone={
                                                coupon.accepted
                                                    ? 'success'
                                                    : 'warning'
                                            }
                                            label={coupon.entered}
                                        />
                                        <p className="text-sm">
                                            {coupon.accepted && coupon.discount
                                                ? t(
                                                      'wholesale.checkout.coupon_accepted',
                                                      {
                                                          code: coupon.entered,
                                                          amount: coupon
                                                              .discount
                                                              .formatted,
                                                      },
                                                  )
                                                : t(
                                                      'wholesale.checkout.coupon_no_longer_applies',
                                                      {
                                                          code: coupon.entered,
                                                          reason:
                                                              coupon.reason ??
                                                              '',
                                                      },
                                                  )}
                                        </p>
                                    </div>
                                    <Form
                                        {...WholesaleCheckoutController.removeCoupon.form()}
                                        options={{ preserveScroll: true }}
                                    >
                                        {({ processing }) => (
                                            <ConfirmButton
                                                type="submit"
                                                variant="ghost"
                                                size="sm"
                                                disabled={processing}
                                            >
                                                {t(
                                                    'wholesale.checkout.remove_coupon',
                                                )}
                                            </ConfirmButton>
                                        )}
                                    </Form>
                                </div>
                            </SectionCard>
                        )}
                    </div>

                    <div className="space-y-4 lg:sticky lg:top-20 lg:self-start">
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
                                    label={t('wholesale.checkout.delivery')}
                                >
                                    <MoneyAmount amount={checkout.delivery} />
                                </SummaryRow>
                                {isPositive(checkout.tax_added) && (
                                    <SummaryRow
                                        label={t('wholesale.checkout.tax')}
                                    >
                                        <MoneyAmount
                                            amount={checkout.tax_added}
                                        />
                                    </SummaryRow>
                                )}
                                <div className="bg-muted/60 -mx-5 flex items-baseline justify-between gap-3 border-t px-5 py-4">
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

                        <ConfirmationPanel checkout={checkout} />

                        {checkout.confirmation?.status === 'confirmed' &&
                            !checkout.pending_order && (
                                <PayPanel checkout={checkout} />
                            )}
                    </div>
                </div>
            </PageContainer>
        </>
    );
}

/**
 * Address → Confirm → Pay, read from what the server already says: an address
 * is chosen when the checkout is ready to confirm, confirmed when a standing
 * confirmation exists, and payment is the step left.
 */
function CheckoutSteps({ checkout }: { checkout: CheckoutSummary }) {
    const { t } = useTranslation();
    const confirmed = checkout.confirmation?.status === 'confirmed';
    const steps = [
        { key: 'address', done: checkout.ready_to_confirm },
        { key: 'confirm', done: confirmed },
        { key: 'pay', done: false },
    ];
    const current = steps.findIndex((step) => !step.done);

    return (
        <ol
            aria-label={t('wholesale.checkout.steps.label')}
            className="grid grid-cols-3 gap-2"
        >
            {steps.map((step, position) => (
                <li
                    key={step.key}
                    aria-current={position === current ? 'step' : undefined}
                    className="flex flex-col gap-2"
                >
                    <span
                        className={cn(
                            'h-1 rounded-full',
                            step.done
                                ? 'bg-brand'
                                : position === current
                                  ? 'bg-brand/35'
                                  : 'bg-border',
                        )}
                    />
                    <span className="flex items-center gap-1.5 text-sm font-medium">
                        {step.done ? (
                            <Check
                                className="text-brand size-4"
                                aria-hidden="true"
                            />
                        ) : (
                            <span
                                aria-hidden="true"
                                className="text-muted-foreground text-xs tabular-nums"
                            >
                                {position + 1}
                            </span>
                        )}
                        <span
                            className={
                                step.done || position === current
                                    ? 'text-foreground'
                                    : 'text-muted-foreground'
                            }
                        >
                            {t(`wholesale.checkout.steps.${step.key}`)}
                        </span>
                    </span>
                </li>
            ))}
        </ol>
    );
}
/**
 * Payment method and checkout confirmation (P4-8).
 *
 * Sends the chosen method and the fingerprint of the summary on this page, never
 * a figure. If the order has changed since, the server refuses and the page shows
 * the new summary to confirm instead.
 */
function ConfirmationPanel({ checkout }: { checkout: CheckoutSummary }) {
    const { t, locale } = useTranslation();
    const confirmation = checkout.confirmation;
    const methods = checkout.payment_methods;
    const previous = confirmation?.payment_method.name;
    const usableMethods = methods.filter(
        (option) => option.sufficient !== false,
    );
    const [method, setMethod] = useState(
        usableMethods.some((option) => option.name === previous)
            ? (previous ?? '')
            : (usableMethods[0]?.name ?? ''),
    );

    if (confirmation?.status === 'confirmed') {
        return (
            <SectionCard title={t('wholesale.checkout.confirmation.title')}>
                <div className="space-y-3">
                    <StatusPill
                        tone="success"
                        label={t('wholesale.checkout.confirmation.confirmed')}
                    />
                    <p className="text-sm">
                        {t('wholesale.checkout.confirmation.confirmed_detail', {
                            at: new Date(
                                confirmation.confirmed_at,
                            ).toLocaleString(locale),
                            amount: confirmation.total.formatted,
                            method: confirmation.payment_method.label,
                        })}
                    </p>
                    <Form
                        {...WholesaleCheckoutController.withdrawConfirmation.form()}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <ConfirmButton
                                type="submit"
                                variant="outline"
                                className="w-full"
                                disabled={processing}
                                confirm={{
                                    confirmLabel: t(
                                        'wholesale.checkout.confirmation.change',
                                    ),
                                }}
                            >
                                {processing && <Spinner />}
                                {t('wholesale.checkout.confirmation.change')}
                            </ConfirmButton>
                        )}
                    </Form>
                </div>
            </SectionCard>
        );
    }

    return (
        <SectionCard
            title={t('wholesale.checkout.confirmation.title')}
            description={t('wholesale.checkout.confirmation.help')}
        >
            {confirmation?.status === 'stale' && (
                <Notice
                    tone="warning"
                    inset
                    role="status"
                    className="mb-4"
                    title={
                        <StatusPill
                            tone="warning"
                            label={t('wholesale.checkout.confirmation.stale')}
                        />
                    }
                >
                    <p>
                        {t('wholesale.checkout.confirmation.stale_detail', {
                            amount: confirmation.total.formatted,
                        })}
                    </p>
                </Notice>
            )}

            <Form
                {...WholesaleCheckoutController.confirm.form()}
                options={{ preserveScroll: true }}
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

                            {methods.map((option) => (
                                <PaymentMethodOption
                                    key={option.name}
                                    option={option}
                                    selected={method === option.name}
                                    onSelect={() => setMethod(option.name)}
                                />
                            ))}

                            {usableMethods.length === 0 && (
                                <p className="text-danger text-sm">
                                    {t('wholesale.checkout.payment.none')}
                                </p>
                            )}
                        </fieldset>

                        <InputError
                            message={
                                errors.payment_method ??
                                errors.fingerprint ??
                                errors.addresses ??
                                errors.cart
                            }
                        />

                        <Button
                            type="submit"
                            className="w-full"
                            disabled={
                                processing ||
                                method === '' ||
                                !checkout.ready_to_confirm
                            }
                        >
                            {processing && <Spinner />}
                            {t('wholesale.checkout.confirmation.confirm')}
                        </Button>
                    </>
                )}
            </Form>
        </SectionCard>
    );
}

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Pay for the confirmed summary, which places the order (P4-9, P4-14).
 *
 * Sends the fingerprint of the summary on this page, an optional note and an
 * optional resale channel — never a figure. The server prices the order again,
 * reserves its stock and sends the person to the gateway; if anything changed, it
 * refuses and says why here.
 */
function PayPanel({ checkout }: { checkout: CheckoutSummary }) {
    const { t } = useTranslation();
    // Every order is paid in full, whatever the account's type (D34).
    const total = checkout.confirmation?.total.formatted ?? '';
    const gateway = checkout.confirmation?.payment_method.label ?? '';

    return (
        <SectionCard title={t('orders.pay.title')}>
            <Form
                {...WholesaleOrderController.store.form()}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <input
                            type="hidden"
                            name="fingerprint"
                            value={checkout.fingerprint}
                        />

                        <p className="text-sm">
                            {t('orders.pay.body', { total, gateway })}
                        </p>

                        <div className="grid gap-1.5">
                            <Label htmlFor="order-note">
                                {t('orders.pay.note')}
                            </Label>
                            <textarea
                                id="order-note"
                                name="customer_note"
                                rows={3}
                                maxLength={1000}
                                className={controlClass}
                            />
                            <InputError message={errors.customer_note} />
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="order-resale-channel">
                                {t('orders.resale.label')}
                            </Label>
                            <select
                                id="order-resale-channel"
                                name="intended_resale_channel"
                                defaultValue=""
                                className={controlClass}
                            >
                                <option value="">
                                    {t('orders.resale.none')}
                                </option>
                                {checkout.resale_channels.map((channel) => (
                                    <option key={channel} value={channel}>
                                        {t(`orders.resale.channels.${channel}`)}
                                    </option>
                                ))}
                            </select>
                            <p className="text-muted-foreground text-xs">
                                {t('orders.resale.help')}
                            </p>
                            <InputError
                                message={errors.intended_resale_channel}
                            />
                        </div>

                        <InputError
                            message={
                                errors.stock ??
                                errors.fingerprint ??
                                errors.confirmation ??
                                errors.coupon ??
                                errors.order ??
                                errors.cart ??
                                errors.addresses ??
                                errors.payment_method
                            }
                        />

                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                        >
                            {processing ? (
                                <Spinner />
                            ) : (
                                <CreditCard
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            {processing
                                ? t('orders.pay.submitting')
                                : t('orders.pay.submit', { total })}
                        </Button>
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
function AddressPicker({ checkout }: { checkout: CheckoutSummary }) {
    const { t } = useTranslation();
    const book = checkout.address_book;
    const [mode, setMode] = useState<'saved' | 'new'>(
        book.length === 0 ? 'new' : 'saved',
    );
    const [adding, setAdding] = useState(false);
    const [justAdded, setJustAdded] = useState<string | null>(null);
    const known = useRef(new Set(book.map((entry) => entry.id)));
    const [chosen, setChosen] = useState(
        checkout.selected_address_id ??
            book.find((entry) => entry.is_default)?.id ??
            book[0]?.id ??
            '',
    );

    // An address just added from here comes back in the book: choose it.
    useEffect(() => {
        const fresh = book.find((entry) => !known.current.has(entry.id));
        book.forEach((entry) => known.current.add(entry.id));

        if (fresh) {
            setChosen(fresh.id);
            setJustAdded(fresh.id);
            setMode('saved');
        }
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
            title={t('wholesale.checkout.address.choose')}
            description={t('wholesale.checkout.address.choose_help')}
            actions={
                <Button asChild variant="ghost" size="sm">
                    <Link href={addressesIndex()}>
                        {t('wholesale.checkout.address.manage')}
                    </Link>
                </Button>
            }
        >
            <div
                role="radiogroup"
                aria-label={t('wholesale.checkout.address.choose')}
                className="mb-5 grid gap-3 sm:grid-cols-2"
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
                    <Form
                        {...WholesaleCheckoutController.useAddress.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ errors, processing }) => (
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
                                <fieldset className="grid gap-3 sm:grid-cols-2">
                                    <legend className="sr-only">
                                        {t('wholesale.checkout.address.choose')}
                                    </legend>
                                    {book.map((entry) => {
                                        const selected = chosen === entry.id;

                                        return (
                                            <label
                                                key={entry.id}
                                                className={cn(
                                                    'relative flex cursor-pointer flex-col gap-1 rounded-xl border p-4 text-sm transition-colors',
                                                    selected
                                                        ? 'border-brand bg-brand-subtle ring-brand/20 ring-2'
                                                        : 'border-border hover:bg-muted/60',
                                                )}
                                                data-test="checkout-address"
                                            >
                                                <input
                                                    type="radio"
                                                    name="address"
                                                    value={entry.id}
                                                    checked={selected}
                                                    onChange={() =>
                                                        setChosen(entry.id)
                                                    }
                                                    className="sr-only"
                                                />
                                                <span className="flex items-start justify-between gap-2">
                                                    <span className="min-w-0 font-semibold">
                                                        {entry.contact_name}
                                                    </span>
                                                    <span
                                                        aria-hidden="true"
                                                        className={cn(
                                                            'flex size-5 shrink-0 items-center justify-center rounded-full border',
                                                            selected
                                                                ? 'border-brand bg-brand text-brand-foreground'
                                                                : 'border-input',
                                                        )}
                                                    >
                                                        {selected && (
                                                            <Check className="size-3.5" />
                                                        )}
                                                    </span>
                                                </span>
                                                <span className="text-muted-foreground tabular-nums">
                                                    {entry.contact_mobile}
                                                </span>
                                                <span className="leading-snug">
                                                    {entry.line}
                                                </span>
                                                <span className="text-muted-foreground leading-snug">
                                                    {entry.place}
                                                </span>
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
                                            </label>
                                        );
                                    })}
                                </fieldset>

                                <InputError message={errors.address} />

                                <Button
                                    type="submit"
                                    size="lg"
                                    className="w-full sm:w-auto"
                                    disabled={
                                        processing ||
                                        chosen === '' ||
                                        chosen === checkout.selected_address_id
                                    }
                                    data-test="use-address"
                                >
                                    {processing ? (
                                        <Spinner />
                                    ) : (
                                        <MapPin aria-hidden="true" />
                                    )}
                                    {t('wholesale.checkout.address.use')}
                                </Button>
                            </>
                        )}
                    </Form>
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

WholesaleCheckout.layout = {
    breadcrumbs: [
        {
            title: 'wholesale.checkout.title',
            href: show(),
        },
    ],
};
