import {
    AlertTriangle,
    ArrowLeft,
    Check,
    CheckCircle2,
    Clock,
    CreditCard,
    Download,
    FileText,
    MapPin,
    Receipt,
    PackageSend,
    XCircle,
    type LucideIcon,
} from '@/components/icons';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Form, Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import WholesaleOrderController from '@/actions/App/Http/Controllers/Erp/WholesaleOrderController';
import BackLink from '@/components/back-link';
import { openedFrom, PARTNER_ORDER_LISTS } from '@/lib/back-navigation';
import ConfirmDialog from '@/components/forms/confirm-dialog';
import InputError from '@/components/input-error';
import LineThumb from '@/components/line-thumb';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import Notice from '@/components/notice';
import OrderChangesCard, {
    type OrderChangeEntry,
} from '@/components/orders/order-changes-card';
import PartnerCancelOrder from '@/components/orders/partner-cancel-order';
import PartnerEditOrderDialog, {
    type PartnerOrderEditorData,
} from '@/components/orders/partner-edit-order-dialog';
import WaitingChange, {
    type WaitingChangeData,
} from '@/components/orders/waiting-change';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import {
    PartnerCourierCard,
    type PartnerCourierData,
} from '@/components/store-order-courier';
import StoreOrderTimeline from '@/components/store-order-timeline';
import type { StoreOrderTimelineData } from '@/components/store-order-timeline';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { isPositive } from '@/lib/money';
import { cn } from '@/lib/utils';
import {
    pdf as invoicePdf,
    show as invoiceShow,
} from '@/routes/subscription/invoices';
import { index } from '@/routes/wholesale/orders';
import type {
    WholesaleOrderAbilities,
    WholesaleOrderDetail,
} from '@/types/orders';
import type { CheckoutAddress } from '@/types/wholesale';
import PaymentMethodOption, {
    type PaymentMethodChoice,
} from '@/components/payment-method-option';

type Props = {
    order: WholesaleOrderDetail;
    payment_methods?: PaymentMethodChoice[];
};

/**
 * One wholesale order, followed by the account that placed it (§10.2, P4-9–P4-12).
 *
 * The first thing on the page is where the order stands and what, if anything,
 * the buyer can expect next — waiting for payment with the stock held, the
 * payment being confirmed, paid, held for review, or cancelled — in words, not
 * colour alone, with the actions the server allows now. Everything below it is
 * the order as it was recorded.
 */
export default function WholesaleOrder({
    order,
    payment_methods = [],
    can = { pay: false, cancel: false },
    timeline,
    editor,
    courier = null,
    change = null,
    changes = [],
}: Props & {
    can?: WholesaleOrderAbilities;
    /** Correcting where it goes and the note until packing starts. */
    editor?: PartnerOrderEditorData | null;
    /** The same step-by-step progress a storefront order's page shows. */
    timeline?: StoreOrderTimelineData;
    /** Its courier and tracking number, once a parcel is booked; null until then. */
    courier?: PartnerCourierData | null;
    /** A change asked for and not paid for yet (D71). */
    change?: WaitingChangeData | null;
    /** Every change made since it was placed, newest first. */
    changes?: OrderChangeEntry[];
}) {
    const { t, locale } = useTranslation();
    // Back to the list this order was opened from (All Orders, My Products'
    // sends…) as it was left; else the wholesale orders.
    const [cameFrom] = useState(() => openedFrom(PARTNER_ORDER_LISTS));
    const backLabel =
        cameFrom === null ? t('orders.back') : t('common.actions.back');
    const title = t('orders.order_title', { reference: order.reference });
    const placed = [
        t('orders.placed_on', {
            date: new Date(order.placed_at).toLocaleString(locale),
        }),
        order.placed_by
            ? t('orders.placed_by', { name: order.placed_by })
            : null,
    ]
        .filter(Boolean)
        .join(' ');
    // With the order's own changes beside it, the way back is its arrow on
    // a phone, so all of them fit the one row.
    const crowded = Boolean(editor?.can_edit) || Boolean(can.cancel_refunds);

    return (
        <>
            <Head title={title} />

            <PageContainer>
                <PageHeader
                    title={title}
                    description={
                        order.ships_partner_stock
                            ? `${t('my_products_order.sent_from_my_products')} · ${placed}`
                            : placed
                    }
                    actions={
                        <>
                            {crowded && (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="icon"
                                    className="size-8 sm:hidden"
                                >
                                    <BackLink
                                        href={cameFrom ?? index()}
                                        aria-label={backLabel}
                                    >
                                        <ArrowLeft aria-hidden="true" />
                                    </BackLink>
                                </Button>
                            )}
                            <Button
                                asChild
                                variant="outline"
                                size="sm"
                                className={cn(crowded && 'max-sm:hidden')}
                            >
                                <BackLink href={cameFrom ?? index()}>
                                    <ArrowLeft aria-hidden="true" />
                                    {backLabel}
                                </BackLink>
                            </Button>
                            {editor?.can_edit && (
                                <PartnerEditOrderDialog
                                    editor={editor}
                                    reference={order.reference}
                                    size="sm"
                                />
                            )}
                            {can.cancel_refunds && (
                                <PartnerCancelOrder
                                    url={WholesaleOrderController.cancel.url(
                                        order.id,
                                    )}
                                    help={t('orders.wholesale_cancel.help', {
                                        amount: order.total.formatted,
                                    })}
                                    reasons="wholesale"
                                />
                            )}
                        </>
                    }
                />
                <RestrictionNotices features={['order_modification']} />

                {editor && !editor.can_edit && editor.closed_message && (
                    <Notice
                        tone="info"
                        title={t('orders.partner_view.edit_closed_title')}
                    >
                        <p data-test="edit-closed">{editor.closed_message}</p>
                    </Notice>
                )}

                <OrderState order={order} />

                <div className="grid grid-cols-1 items-start gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="min-w-0 space-y-4 sm:space-y-6">
                        <SectionCard
                            title={t('store_orders.timeline')}
                            actions={
                                <StatusPill
                                    tone={order.status_tone}
                                    label={t(`orders.statuses.${order.status}`)}
                                />
                            }
                        >
                            {timeline ? (
                                <StoreOrderTimeline timeline={timeline} />
                            ) : null}
                        </SectionCard>

                        <SectionCard
                            title={t('orders.sections.items')}
                            description={t('orders.lines.count', {
                                count: order.lines.length,
                            })}
                            contentClassName="p-0"
                        >
                            <ul className="divide-border divide-y">
                                {order.lines.map((line) => (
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
                                        <div className="min-w-0 flex-1 space-y-0.5">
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
                                                {order.ships_partner_stock
                                                    ? t(
                                                          'my_products_order.from_your_stock',
                                                          {
                                                              quantity: String(
                                                                  line.quantity,
                                                              ),
                                                          },
                                                      )
                                                    : t(
                                                          'orders.lines.quantity_each',
                                                          {
                                                              quantity:
                                                                  line.quantity,
                                                              amount: line
                                                                  .unit_price
                                                                  .formatted,
                                                          },
                                                      )}
                                                {isPositive(line.discount) &&
                                                    ` · ${t('orders.lines.discount', { amount: line.discount.formatted })}`}
                                                {isPositive(line.tax) &&
                                                    ` · ${t('orders.lines.tax', { amount: line.tax.formatted })}`}
                                            </p>
                                            {line.resale_amount && (
                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        'orders.lines.resale_amount',
                                                        {
                                                            amount: line
                                                                .resale_amount
                                                                .formatted,
                                                        },
                                                    )}
                                                </p>
                                            )}
                                        </div>
                                        {!order.ships_partner_stock && (
                                            <MoneyAmount
                                                amount={line.total}
                                                className="shrink-0 font-semibold"
                                            />
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>

                        <div className="grid grid-cols-1 gap-4 sm:gap-6 md:grid-cols-2">
                            <AddressCard
                                title={t('orders.sections.billing')}
                                icon={Receipt}
                                address={order.addresses.billing}
                            />
                            <AddressCard
                                title={t('orders.sections.shipping')}
                                icon={PackageSend}
                                address={order.addresses.shipping}
                            />
                        </div>

                        {order.customer_note && (
                            <SectionCard title={t('orders.sections.note')}>
                                <p className="text-sm whitespace-pre-line">
                                    {order.customer_note}
                                </p>
                            </SectionCard>
                        )}

                        {order.intended_resale_channel && (
                            <SectionCard title={t('orders.resale.section')}>
                                <p className="text-sm">
                                    {t(
                                        `orders.resale.channels.${order.intended_resale_channel}`,
                                    )}
                                </p>
                            </SectionCard>
                        )}

                        <OrderChangesCard changes={changes} />

                        <Timeline order={order} />
                    </div>

                    <div className="min-w-0 space-y-4 sm:space-y-6 lg:sticky lg:top-20 lg:self-start">
                        {(can.pay || (can.cancel && !can.cancel_refunds)) && (
                            <OrderActions
                                order={order}
                                can={can}
                                methods={payment_methods}
                            />
                        )}
                        {change && <WaitingChange change={change} />}
                        <Summary order={order} />
                        {courier && <PartnerCourierCard courier={courier} />}
                        <PaymentCard order={order} />
                    </div>
                </div>
            </PageContainer>
        </>
    );
}

/**
 * Where the order stands, and what the buyer can expect next.
 */
function OrderState({ order }: Props) {
    const { t, locale } = useTranslation();
    const at = (value: string | null) =>
        value ? new Date(value).toLocaleString(locale) : '';

    let tone: 'info' | 'success' | 'warning' | 'danger' = 'info';
    let Icon: LucideIcon = Clock;
    let heading = '';
    let body = '';

    if (order.status === 'payment_pending') {
        if (order.payment_state === 'confirming') {
            heading = t('orders.states.confirming_title');
            body = t('orders.states.confirming_body', {
                gateway: order.payment?.gateway ?? '',
            });
        } else if (order.on_hold && order.payment?.window_open === false) {
            tone = 'warning';
            heading = t('orders.states.held_title');
            body = t('orders.states.held_body');
        } else {
            const held =
                order.stock.state === 'held' &&
                order.stock.held_until !== null &&
                order.payment?.window_open !== false;

            tone = held ? 'info' : 'warning';
            heading = t('orders.states.awaiting_title');
            body = held
                ? t('orders.states.awaiting_held', {
                      time: at(order.stock.held_until),
                  })
                : t('orders.states.awaiting_lapsed');
        }
    } else if (order.status === 'on_hold') {
        tone = 'warning';
        Icon = AlertTriangle;
        heading = t('orders.states.on_hold_title');
        body = t('orders.states.on_hold_body');
    } else if (order.status === 'cancelled') {
        if (order.payment_state === 'reconciliation') {
            tone = 'warning';
            Icon = AlertTriangle;
            heading = t('orders.states.reconciliation_title');
            body = t('orders.states.reconciliation_body');
        } else {
            tone = 'danger';
            Icon = XCircle;
            heading = t('orders.states.cancelled_title');
            body = t('orders.states.cancelled_body');
        }
    } else if (order.cancelled_at) {
        // Cancelled, and its money went back: never "its stock is set aside for you", as a paid order reads.
        Icon = XCircle;
        heading = t('orders.states.cancelled_title');
        body =
            order.status !== 'refunded'
                ? t('orders.states.refunding_body')
                : t(
                      order.paid_too_late
                          ? 'orders.states.late_payment_body'
                          : 'orders.states.refunded_body',
                  );
    } else if (order.paid_at) {
        tone = 'success';
        Icon = CheckCircle2;
        heading = t('orders.states.paid_title');
        body = t('orders.states.paid_body', { date: at(order.paid_at) });
    }

    if (heading === '') {
        return null;
    }

    return (
        <div
            role="status"
            data-state={order.status}
            className={cn(
                'flex gap-3 rounded-xl border p-4',
                tone === 'success' && 'border-success bg-success-subtle',
                tone === 'warning' && 'border-warning bg-warning-subtle',
                tone === 'danger' && 'border-danger bg-danger-subtle',
                tone === 'info' && 'border-info bg-info-subtle',
            )}
        >
            <Icon className="mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <div className="space-y-1">
                <p className="font-medium">{heading}</p>
                <p className="text-muted-foreground text-sm">{body}</p>
            </div>
        </div>
    );
}

/**
 * Continue to payment, or cancel before paying — only what the server allows now.
 *
 * Paying sends the order and the chosen method; the amount was fixed when it was
 * placed. Cancelling asks first, because it gives the held stock back.
 */
function OrderActions({
    order,
    can,
    methods,
}: Props & { can: WholesaleOrderAbilities; methods: PaymentMethodChoice[] }) {
    const { t } = useTranslation();
    const currentGateway = order.payment?.gateway;
    const usable = methods.filter((option) => option.sufficient !== false);
    const [method, setMethod] = useState(
        usable.find(
            (option) =>
                option.label === currentGateway ||
                option.name === currentGateway,
        )?.name ??
            usable[0]?.name ??
            '',
    );
    const cancelForm = useForm({});
    // The refusal comes back under the order, not under a field of this empty form.
    const cancelErrors: Partial<Record<string, string>> = cancelForm.errors;

    return (
        <SectionCard
            title={t(
                can.pay ? 'orders.pay_panel.title' : 'orders.sections.actions',
            )}
            description={can.pay ? t('orders.pay_panel.help') : undefined}
            className="border-brand-border"
        >
            <div className="space-y-4">
                {can.pay && (
                    <Form {...WholesaleOrderController.pay.form(order.id)}>
                        {({ errors, processing }) => (
                            <div className="space-y-4">
                                {methods.length > 0 && (
                                    <fieldset className="space-y-2">
                                        <legend className="mb-1 text-sm font-medium">
                                            {t('orders.actions.method')}
                                        </legend>
                                        <p className="text-muted-foreground text-xs">
                                            {t('orders.actions.method_help')}
                                        </p>
                                        {methods.map((option) => (
                                            <PaymentMethodOption
                                                key={option.name}
                                                option={option}
                                                selected={
                                                    method === option.name
                                                }
                                                onSelect={() =>
                                                    setMethod(option.name)
                                                }
                                            />
                                        ))}
                                        <InputError
                                            message={errors.payment_method}
                                        />
                                    </fieldset>
                                )}
                                <Button
                                    type="submit"
                                    size="lg"
                                    className="w-full"
                                    disabled={processing || method === ''}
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
                                        ? t('orders.actions.paying')
                                        : t('orders.actions.pay')}
                                </Button>
                                <InputError message={errors.order} />
                            </div>
                        )}
                    </Form>
                )}

                {can.cancel && (
                    <div className="space-y-1">
                        <ConfirmDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="w-full"
                                >
                                    {t('orders.actions.cancel')}
                                </Button>
                            }
                            title={t('orders.actions.cancel')}
                            summary={t('orders.actions.cancel_confirm')}
                            confirmLabel={t('orders.actions.cancel')}
                            destructive
                            processing={cancelForm.processing}
                            onConfirm={() =>
                                cancelForm.post(
                                    WholesaleOrderController.cancel.url(
                                        order.id,
                                    ),
                                    { preserveScroll: true },
                                )
                            }
                        />
                        <InputError message={cancelErrors.order} />
                    </div>
                )}
            </div>
        </SectionCard>
    );
}

function Summary({ order }: Props) {
    const { t } = useTranslation();
    const { totals } = order;

    return (
        <SectionCard title={t('orders.sections.summary')}>
            <dl className="space-y-3 text-sm">
                <Row label={t('orders.summary.subtotal')}>
                    <MoneyAmount amount={totals.subtotal} />
                </Row>
                {isPositive(totals.discount) && (
                    <Row
                        label={
                            order.coupon_code
                                ? t('orders.summary.coupon', {
                                      code: order.coupon_code,
                                  })
                                : t('orders.summary.discount')
                        }
                    >
                        <MoneyAmount
                            amount={totals.discount}
                            direction="debit"
                        />
                    </Row>
                )}
                <Row
                    label={
                        totals.delivery_area
                            ? `${t('orders.summary.delivery')} (${totals.delivery_area})`
                            : t('orders.summary.delivery')
                    }
                >
                    <MoneyAmount amount={totals.delivery} />
                </Row>
                {totals.extra_charge && (
                    <Row label={totals.extra_charge.label}>
                        <MoneyAmount amount={totals.extra_charge.amount} />
                    </Row>
                )}
                {isPositive(totals.tax) && (
                    <Row label={t('orders.summary.tax')}>
                        <MoneyAmount amount={totals.tax} />
                    </Row>
                )}
                {totals.platform_fee && (
                    <Row
                        label={t('platform_fee.line', {
                            percent: totals.platform_fee.percent,
                        })}
                    >
                        <MoneyAmount amount={totals.platform_fee.amount} />
                    </Row>
                )}
                <div className="bg-muted/60 -mx-4 -mb-1 flex items-baseline justify-between gap-3 border-t px-4 py-4 sm:-mx-5 sm:px-5">
                    <dt className="font-medium">{t('orders.summary.total')}</dt>
                    <dd>
                        <MoneyAmount amount={totals.total} size="large" />
                    </dd>
                </div>
            </dl>
            {isPositive(totals.tax_included) && (
                <p className="text-muted-foreground mt-4 text-xs">
                    {t('orders.summary.tax_included', {
                        amount: totals.tax_included.formatted,
                    })}
                </p>
            )}
        </SectionCard>
    );
}

function PaymentCard({ order }: Props) {
    const { t } = useTranslation();

    return (
        <SectionCard title={t('orders.sections.payment')}>
            <dl className="space-y-3 text-sm">
                {order.payment_state && (
                    <Row label={t('orders.payment.status')}>
                        {t(`orders.payment_states.${order.payment_state}`)}
                    </Row>
                )}
                {order.payment?.gateway && (
                    <Row label={t('orders.payment.method')}>
                        {order.payment.gateway}
                    </Row>
                )}
                {order.payment?.wallet_amount && (
                    <Row
                        label={t(
                            order.payment.parts_paid
                                ? 'wholesale.checkout.split.wallet'
                                : 'orders.payment.wallet_held',
                        )}
                    >
                        <MoneyAmount amount={order.payment.wallet_amount} />
                    </Row>
                )}
                {order.payment?.online_amount && (
                    <Row
                        label={t(
                            order.payment.parts_paid
                                ? 'orders.payment.online_part'
                                : 'wholesale.checkout.split.online',
                        )}
                    >
                        <MoneyAmount amount={order.payment.online_amount} />
                    </Row>
                )}
                {order.payment && (
                    <Row label={t('orders.payment.reference')}>
                        <span className="font-mono text-xs">
                            {order.payment.reference}
                        </span>
                    </Row>
                )}
                <Row label={t('orders.payment.stock')}>
                    {t(`orders.stock_states.${order.stock.state}`)}
                </Row>
            </dl>

            <div className="border-border mt-4 space-y-2 border-t pt-4">
                {order.invoice ? (
                    <InvoiceButtons invoice={order.invoice} />
                ) : (
                    <p className="text-muted-foreground text-xs">
                        {t('orders.invoice.none')}
                    </p>
                )}
                {order.wallet_invoice && (
                    <InvoiceButtons invoice={order.wallet_invoice} walletPart />
                )}
            </div>
        </SectionCard>
    );
}

/**
 * View and download one invoice. An order paid part from the wallet has a second
 * one, for the wallet's part (D138), drawn the same way.
 */
function InvoiceButtons({
    invoice,
    walletPart = false,
}: {
    invoice: { id: string; number: string };
    walletPart?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <div className="grid grid-cols-2 gap-2">
            <Button asChild variant="outline" className="w-full min-w-0">
                <Link
                    href={invoiceShow(invoice.id)}
                    data-test={
                        walletPart
                            ? 'wholesale-wallet-invoice-view'
                            : 'wholesale-invoice-view'
                    }
                >
                    <FileText className="size-4 shrink-0" aria-hidden="true" />
                    <span className="truncate">
                        {t(
                            walletPart
                                ? 'orders.invoice.view_wallet_short'
                                : 'orders.invoice.view_short',
                        )}
                    </span>
                </Link>
            </Button>
            <Button asChild variant="outline" className="w-full min-w-0">
                <a
                    href={invoicePdf(invoice.id).url}
                    data-test={
                        walletPart
                            ? 'wholesale-wallet-invoice-pdf'
                            : 'wholesale-invoice-pdf'
                    }
                >
                    <Download className="size-4 shrink-0" aria-hidden="true" />
                    <span className="truncate">
                        {t('orders.invoice.download')}
                    </span>
                </a>
            </Button>
        </div>
    );
}

function Timeline({ order }: Props) {
    const { t, locale } = useTranslation();

    return (
        <SectionCard title={t('orders.sections.timeline')}>
            {order.timeline.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('orders.timeline.empty')}
                </p>
            ) : (
                // Drawn as the Progress timeline is: each change that happened
                // as a ticked green step, the latest one ringed in Banij orange.
                <ol className="space-y-0">
                    {order.timeline.map((entry, position) => {
                        const latest = position === order.timeline.length - 1;

                        return (
                            <li
                                key={`${entry.status}-${position}`}
                                aria-current={latest ? 'step' : undefined}
                                className="relative flex gap-3 pb-4 last:pb-0"
                            >
                                {!latest && (
                                    <span
                                        aria-hidden="true"
                                        className="bg-border absolute top-6 bottom-0 left-2.5 w-px"
                                    />
                                )}
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'relative mt-0.5 grid size-5 shrink-0 place-items-center rounded-full border text-[10px]',
                                        latest
                                            ? 'border-primary bg-primary text-primary-foreground ring-primary/25 ring-4'
                                            : 'border-emerald-600 bg-emerald-600 text-white',
                                    )}
                                >
                                    {!latest && <Check className="size-3" />}
                                </span>
                                <div className="min-w-0">
                                    <p
                                        className={cn(
                                            'text-sm',
                                            latest && 'font-semibold',
                                        )}
                                    >
                                        {t(`orders.statuses.${entry.status}`)}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        <time dateTime={entry.at}>
                                            {new Date(entry.at).toLocaleString(
                                                locale,
                                            )}
                                        </time>
                                    </p>
                                    {entry.note && (
                                        <p className="text-muted-foreground mt-1 text-sm">
                                            {entry.note}
                                        </p>
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}
        </SectionCard>
    );
}

function AddressCard({
    title,
    icon: Icon,
    address,
}: {
    title: string;
    icon: LucideIcon;
    address: CheckoutAddress | null;
}) {
    return (
        <SectionCard
            title={title}
            actions={
                <Icon
                    className="text-muted-foreground size-4"
                    aria-hidden="true"
                />
            }
        >
            {address ? (
                <address className="space-y-1 text-sm not-italic">
                    <p className="font-medium">{address.contact_name}</p>
                    <p className="text-muted-foreground tabular-nums">
                        {address.contact_mobile}
                    </p>
                    <p className="flex gap-2 pt-1">
                        <MapPin
                            className="text-muted-foreground mt-0.5 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>
                            {[address.line_1, address.line_2]
                                .filter(Boolean)
                                .join(', ')}
                            <br />
                            {[
                                address.area,
                                address.city,
                                address.district,
                                address.postcode,
                            ]
                                .filter(Boolean)
                                .join(', ')}
                        </span>
                    </p>
                </address>
            ) : null}
        </SectionCard>
    );
}

function Row({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right">{children}</dd>
        </div>
    );
}

WholesaleOrder.layout = {
    breadcrumbs: [
        {
            title: 'nav.wholesale_orders',
            href: index(),
        },
    ],
};
