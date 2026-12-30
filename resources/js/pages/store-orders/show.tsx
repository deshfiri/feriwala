import { ArrowLeft, FileText, Repeat } from '@/components/icons';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Head, Link, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import BackLink from '@/components/back-link';
import { openedFrom, PARTNER_ORDER_LISTS } from '@/lib/back-navigation';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import OrderCustomerCard from '@/components/order-customer-card';
import PartnerCancelOrder from '@/components/orders/partner-cancel-order';
import PartnerEditOrderDialog, {
    type PartnerOrderEditorData,
} from '@/components/orders/partner-edit-order-dialog';
import type { OrderCustomerDetails } from '@/components/order-customer-card';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import {
    deliveryTone,
    OrderSummaryStrip,
    OrderTotals,
    paymentShort,
    paymentTone,
} from '@/components/order-detail-parts';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import {
    PartnerCourierCard,
    StaffCourierPanel,
    type PartnerCourierData,
    type StaffCourierData,
} from '@/components/store-order-courier';
import {
    PartnerShippingLabels,
    type PartnerShippingLabel,
} from '@/components/shipping-label';
import OrderPaymentCard from '@/components/store-order-form/order-payment-card';
import type { OrderPaymentPanel } from '@/components/store-order-form/order-payment-card';
import StoreOrderTimeline from '@/components/store-order-timeline';
import {
    StorefrontProfitCard,
    type StorefrontProfitSummary,
} from '@/components/storefront-profit-card';
import type { StoreOrderTimelineData } from '@/components/store-order-timeline';
import { ProductThumb } from '@/components/product-search-select';
import {
    NewOrderLink,
    NewOrderPopup,
} from '@/components/store-order-form/new-order-popup';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Money } from '@/lib/money';
import { show as showCase } from '@/routes/cases';
import { show as showCustomerHistory } from '@/routes/orders/customer-history';
import type { StoreOrderRow } from '@/components/store-order-list';
import type { ExchangeOrigin, PartnerCaseRow } from '@/types/cases';
import ExchangeOriginNotice from '@/components/cases/exchange-origin';

export type StoreOrderDetail = StoreOrderRow & {
    customer_phone: string | null;
    shipping_address: Record<string, string | null> | null;
    /** Who the order is for and where it goes, as the server reads it. */
    customer_details: OrderCustomerDetails;
    cancellation_reason: string | null;
    items: {
        id: string;
        sku: string;
        name: string;
        variant: string | null;
        /** Where the line's stock comes from: My Products or Banij's stock. */
        stock_source?: 'my_products' | 'banij' | null;
        quantity: number;
        unit_price: Money;
        line_total: Money;
        /** The product's (or its variation's) photo; null without one. */
        image: string | null;
    }[];
    /** What the customer pays, as the server worked it out. */
    totals: {
        subtotal: Money;
        discount: Money | null;
        delivery: Money;
        tax: Money | null;
        total: Money;
    };
};

type Props = {
    order: StoreOrderDetail;
    timeline: StoreOrderTimelineData;
    can: {
        advance: boolean;
        cancel: boolean;
        request_case?: boolean;
        report_damage?: boolean;
        /** A cash-on-delivery order waiting for the customer's code, on a storefront this person runs. */
        confirm_with_code?: boolean;
        /** Start a new order from this one's customer and products (D68). */
        repeat?: boolean;
    };
    /** Where the page's links and forms go; `advance` is absent for a Partner, who has no such button. */
    urls: {
        back: string;
        cancel: string;
        advance: string | null;
        request_case?: string;
        report_damage?: string;
        confirm?: string;
        resend_code?: string;
        /** A fresh payment link, or the link sent again (D68). */
        payment_link?: string;
        /** The settlement statement, once the order is delivered. */
        settlement?: string | null;
        /** The New order page, filled in from this order. */
        repeat?: string;
    };
    /** How the order is paid; for an online order, its link (D68). */
    payment?: OrderPaymentPanel;
    /** The returns and exchanges asked for on this order: a Partner's own, never the platform's view. */
    cases?: PartnerCaseRow[];
    /** For an Exchange Order: the exchange that sent it and the Order it replaces goods of. */
    exchange_origin?: ExchangeOrigin | null;
    /** Staff get the Steadfast booking panel; a Partner the customer-safe courier card; null when neither applies. */
    courier?: StaffCourierData | PartnerCourierData | null;
    /** The Partner's own parcels and which of their labels can be printed. */
    shipping_labels?: PartnerShippingLabel[];
    /** The Partner's profit on this order, as the server worked it out; null before it has one. */
    profit?: StorefrontProfitSummary | null;
    /** "Edit order" for the Partner: the customer's details and address, before processing. */
    editor?: PartnerOrderEditorData | null;
};

/**
 * One Store Order: its progress, its payment (apart from its progress), what was
 * ordered, and — for staff — the single next action and the way to cancel.
 *
 * The Partner sees all of it, edits it from one Edit order dialog before it is
 * processed, and can cancel it while it is confirmed, never once it is processing.
 * Neither side ever picks a status from a list.
 */
export default function StoreOrderShow({
    order,
    timeline,
    can,
    urls,
    cases,
    exchange_origin,
    courier,
    shipping_labels,
    profit,
    editor,
    payment,
}: Props) {
    const { t, locale } = useTranslation();
    // Back to the list this order was opened from — All Orders, a website's
    // orders, a customer — as it was left; else Storefront Orders.
    const [cameFrom] = useState(() => openedFrom(PARTNER_ORDER_LISTS));
    const actionForm = useForm({ note: '' });
    const codeForm = useForm({ code: '' });
    const cancelUrl = urls.cancel;
    const crowded =
        Boolean(urls.settlement) ||
        Boolean(editor?.can_edit) ||
        (can.cancel && cancelUrl !== '');

    const confirmWithCode = (event: FormEvent) => {
        event.preventDefault();

        if (urls.confirm) {
            codeForm.post(urls.confirm, {
                preserveScroll: true,
                onSuccess: () => codeForm.reset(),
            });
        }
    };

    const resendCode = () => {
        if (urls.resend_code) {
            codeForm.post(urls.resend_code, { preserveScroll: true });
        }
    };

    const advance = (event: FormEvent) => {
        event.preventDefault();

        if (timeline.next_action && urls.advance) {
            actionForm.post(
                urls.advance.replace('__action__', timeline.next_action.key),
                {
                    preserveScroll: true,
                },
            );
        }
    };

    return (
        <NewOrderPopup>
            <Head title={order.reference} />

            <PageContainer>
                <BackLink
                    href={cameFrom ?? urls.back}
                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-sm"
                >
                    <ArrowLeft className="size-4" aria-hidden="true" />
                    {cameFrom === null
                        ? t('store_orders.back')
                        : t('common.actions.back')}
                </BackLink>

                <PageHeader
                    title={order.reference}
                    description={[
                        order.storefront.name,
                        order.partner?.name,
                        t('orders.view.placed', {
                            date: new Date(order.placed_at).toLocaleString(
                                locale,
                            ),
                        }),
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                    actions={
                        <>
                            {urls.settlement && (
                                <Button asChild variant="outline" size="sm">
                                    <Link
                                        href={urls.settlement}
                                        data-test="settlement-statement"
                                    >
                                        <FileText aria-hidden="true" />
                                        {t('storefront_profit.statement.view')}
                                    </Link>
                                </Button>
                            )}
                            {/* Beside other actions, "Repeat order" is its icon
                                on a phone, so they keep their words in one row. */}
                            {crowded && can.repeat && urls.repeat && (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="icon"
                                    className="size-8 sm:hidden"
                                >
                                    <NewOrderLink
                                        href={urls.repeat}
                                        aria-label={t(
                                            'store_orders.paying.repeat',
                                        )}
                                    >
                                        <Repeat aria-hidden="true" />
                                    </NewOrderLink>
                                </Button>
                            )}
                            {can.repeat && urls.repeat && (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className={cn(crowded && 'max-sm:hidden')}
                                >
                                    <NewOrderLink
                                        href={urls.repeat}
                                        data-test="repeat-order"
                                    >
                                        <Repeat aria-hidden="true" />
                                        {t('store_orders.paying.repeat')}
                                    </NewOrderLink>
                                </Button>
                            )}
                            {editor?.can_edit && (
                                <PartnerEditOrderDialog
                                    editor={editor}
                                    reference={order.reference}
                                    size="sm"
                                />
                            )}
                            {can.cancel && cancelUrl !== '' && (
                                <PartnerCancelOrder url={cancelUrl} />
                            )}
                        </>
                    }
                />
                <RestrictionNotices features={['order_modification']} />

                <OrderSummaryStrip
                    total={order.totals.total}
                    paymentMethod={
                        order.payment_method
                            ? t(
                                  `orders.admin.payment_methods.${order.payment_method}`,
                              )
                            : null
                    }
                    stage={order.progress.label}
                    stageTone={order.progress.tone}
                    status={order.step_label}
                    payment={
                        paymentShort(t, order.payment) ??
                        t('store_orders.no_payment')
                    }
                    paymentTone={paymentTone(order.payment)}
                    delivery={t(`store_orders.axes.${order.delivery}`)}
                    deliveryTone={deliveryTone(order.delivery)}
                    deliveryHint={`${t('store_orders.courier_label')}: ${t(`store_orders.axes.${order.courier}`)}`}
                />

                {editor && !editor.can_edit && editor.closed_message && (
                    <Notice
                        tone="info"
                        title={t('orders.partner_view.edit_closed_title')}
                    >
                        <p data-test="edit-closed">{editor.closed_message}</p>
                    </Notice>
                )}

                <ExchangeOriginNotice origin={exchange_origin} />

                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="min-w-0 space-y-4 sm:space-y-6">
                        <SectionCard title={t('store_orders.timeline')}>
                            <StoreOrderTimeline timeline={timeline} />
                        </SectionCard>

                        <SectionCard
                            title={t('store_orders.products')}
                            description={t('orders.view.items', {
                                count: order.items.reduce(
                                    (sum, item) => sum + item.quantity,
                                    0,
                                ),
                            })}
                            contentClassName="p-0"
                            footer={<OrderTotals totals={order.totals} />}
                        >
                            <ul className="divide-border divide-y">
                                {order.items.map((item) => (
                                    <li
                                        key={item.id}
                                        className="flex items-start gap-3 px-4 py-4 sm:gap-4 sm:px-5"
                                        data-test="order-item"
                                    >
                                        <ProductThumb
                                            src={item.image}
                                            label={item.name}
                                            className="size-14 shrink-0 rounded-lg"
                                        />
                                        <div className="min-w-0 flex-1 space-y-1">
                                            <p className="leading-6 font-medium break-words">
                                                {item.name}
                                            </p>
                                            <p className="text-muted-foreground font-mono text-xs break-all">
                                                {item.sku}
                                                {item.variant
                                                    ? ` · ${item.variant}`
                                                    : ''}
                                            </p>
                                            {item.stock_source && (
                                                <p
                                                    className="text-muted-foreground text-xs"
                                                    data-test="line-stock-source"
                                                >
                                                    {t(
                                                        `orders.stock_source.${item.stock_source}`,
                                                    )}
                                                </p>
                                            )}
                                            <p className="text-muted-foreground text-xs tabular-nums">
                                                {t('store_orders.unit_each', {
                                                    quantity: item.quantity,
                                                    amount: item.unit_price
                                                        .formatted,
                                                })}
                                            </p>
                                        </div>
                                        <MoneyAmount
                                            amount={item.line_total}
                                            className="shrink-0 leading-6 font-semibold"
                                        />
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>

                        <StorefrontProfitCard profit={profit} />

                        {courier &&
                            ('enabled' in courier ? (
                                <StaffCourierPanel courier={courier} />
                            ) : (
                                <PartnerCourierCard courier={courier} />
                            ))}

                        {shipping_labels && (
                            <PartnerShippingLabels labels={shipping_labels} />
                        )}

                        {cases !== undefined &&
                            (cases.length > 0 ||
                                can.request_case ||
                                can.report_damage) && (
                                <SectionCard
                                    title={t('cases.partner.on_order')}
                                    actions={
                                        <div className="flex flex-wrap gap-2">
                                            {can.request_case &&
                                                urls.request_case && (
                                                    <Button asChild size="sm">
                                                        <Link
                                                            href={
                                                                urls.request_case
                                                            }
                                                        >
                                                            {t(
                                                                'cases.partner.request',
                                                            )}
                                                        </Link>
                                                    </Button>
                                                )}
                                            {can.report_damage &&
                                                urls.report_damage && (
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant="outline"
                                                    >
                                                        <Link
                                                            href={
                                                                urls.report_damage
                                                            }
                                                        >
                                                            {t(
                                                                'damages.report.action',
                                                            )}
                                                        </Link>
                                                    </Button>
                                                )}
                                        </div>
                                    }
                                >
                                    {cases.length === 0 ? (
                                        <p className="text-muted-foreground text-sm">
                                            {t('cases.partner.none_on_order')}
                                        </p>
                                    ) : (
                                        <ul className="divide-y">
                                            {cases.map((item) => (
                                                <li
                                                    key={item.id}
                                                    className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm"
                                                >
                                                    <div className="min-w-0">
                                                        <Link
                                                            href={showCase(
                                                                item.id,
                                                            )}
                                                            className="font-mono font-medium underline-offset-4 hover:underline"
                                                        >
                                                            {item.reference}
                                                        </Link>
                                                        <div className="text-muted-foreground text-xs">
                                                            {item.kind_label}
                                                            {item.exchange_order
                                                                ? ` → ${item.exchange_order.reference}`
                                                                : ''}
                                                        </div>
                                                    </div>
                                                    <StatusPill
                                                        tone={item.status_tone}
                                                        label={
                                                            item.status_label
                                                        }
                                                    />
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </SectionCard>
                            )}
                    </div>

                    <div className="min-w-0 space-y-4 sm:space-y-6">
                        <OrderCustomerCard
                            customer={order.customer_details}
                            actions={
                                <CustomerHistoryButton
                                    url={showCustomerHistory.url([
                                        'website',
                                        order.id,
                                    ])}
                                    compact
                                />
                            }
                        />

                        {payment && (
                            <OrderPaymentCard
                                payment={payment}
                                linkUrl={urls.payment_link}
                            />
                        )}

                        {can.confirm_with_code && urls.confirm && (
                            <SectionCard
                                title={t('store_orders.create.confirm_title')}
                                description={t(
                                    'store_orders.create.confirm_help',
                                )}
                            >
                                <form
                                    onSubmit={confirmWithCode}
                                    className="space-y-2"
                                >
                                    <Input
                                        value={codeForm.data.code}
                                        onChange={(event) =>
                                            codeForm.setData(
                                                'code',
                                                event.target.value,
                                            )
                                        }
                                        inputMode="numeric"
                                        autoComplete="one-time-code"
                                        maxLength={16}
                                        aria-label={t(
                                            'store_orders.create.code',
                                        )}
                                        placeholder={t(
                                            'store_orders.create.code',
                                        )}
                                        data-test="confirmation-code"
                                    />
                                    <InputError
                                        message={codeForm.errors.code}
                                    />
                                    <div className="flex flex-wrap gap-2 max-sm:*:flex-1">
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={
                                                codeForm.processing ||
                                                codeForm.data.code === ''
                                            }
                                        >
                                            {t('store_orders.create.confirm')}
                                        </Button>
                                        {urls.resend_code && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={resendCode}
                                                disabled={codeForm.processing}
                                            >
                                                {t(
                                                    'store_orders.create.resend',
                                                )}
                                            </Button>
                                        )}
                                    </div>
                                </form>
                            </SectionCard>
                        )}

                        {can.advance && timeline.next_action && (
                            <SectionCard title={t('store_orders.next_step')}>
                                <form onSubmit={advance} className="space-y-3">
                                    <Button
                                        type="submit"
                                        className="w-full"
                                        disabled={actionForm.processing}
                                        data-test="next-action"
                                    >
                                        {timeline.next_action.label}
                                    </Button>
                                    <InputError
                                        message={
                                            (
                                                actionForm.errors as Record<
                                                    string,
                                                    string
                                                >
                                            ).action
                                        }
                                    />
                                </form>
                            </SectionCard>
                        )}

                        {order.cancellation_reason && (
                            <SectionCard title={t('store_orders.cancellation')}>
                                <p className="text-sm">
                                    {order.cancellation_reason}
                                </p>
                            </SectionCard>
                        )}
                    </div>
                </div>
            </PageContainer>
        </NewOrderPopup>
    );
}
