import { Form, Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeft } from '@/components/icons';
import OrderController from '@/actions/App/Http/Controllers/Admin/OrderController';
import AdminStorefrontProfitPanel, {
    type AdminStorefrontProfit,
} from '@/components/admin-storefront-profit-panel';
import BackLink from '@/components/back-link';
import InputError from '@/components/input-error';
import ExchangeOriginNotice from '@/components/cases/exchange-origin';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import CancelParcelFields, {
    noParcelAnswers,
    type CancelParcel,
} from '@/components/orders/cancel-parcel-fields';
import type { WaitingRefund } from '@/components/refunds/types';
import WaitingRefundsNotice from '@/components/refunds/waiting-refunds-notice';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import OrderCustomerCard from '@/components/order-customer-card';
import type { OrderCustomerDetails } from '@/components/order-customer-card';
import type { ExchangeOrigin } from '@/types/cases';
import type { PlatformFeeLine } from '@/types/orders';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { ProductThumb } from '@/components/product-search-select';
import DetailList, { DetailItem } from '@/components/detail-list';
import {
    OrderSummaryStrip,
    OrderTotals,
    paymentShort,
    paymentTone,
} from '@/components/order-detail-parts';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { isZero, type Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import AllocationPanel, {
    type AllocationLine,
} from '@/pages/admin/orders/allocation-panel';
import FulfilmentCommitmentPanel, {
    type FulfilmentCommitment,
} from '@/pages/admin/orders/fulfilment-commitment-panel';
import OrderActivity from '@/pages/admin/orders/order-activity';
import type { OrderLifecycle } from '@/pages/admin/orders/order-lifecycle';
import StoreOrderStepsPanel from '@/pages/admin/orders/store-order-steps';
import type { StoreOrderSteps } from '@/pages/admin/orders/store-order-steps';
import ShipmentsPanel, {
    type CourierProviderOption,
    type OrderShipment,
} from '@/pages/admin/orders/shipments-panel';
import { index } from '@/routes/admin/orders';
import { show as showCustomerHistory } from '@/routes/admin/orders/customer-history';
import ReasonTextarea from '@/components/forms/reason-textarea';
import type { OrderRevisionPanel } from '@/pages/admin/orders/editable-order-details';
import RevisionHistory from '@/pages/admin/orders/revision-history';
import UndeliveredPanel, {
    type UndeliveredOrder,
} from '@/pages/admin/orders/undelivered-panel';
import AmendOrderDialog from '@/pages/admin/orders/amend-order-dialog';
import DeliveryOutcomeDialog, {
    type DeliveryPanel,
} from '@/pages/admin/orders/delivery-outcome-dialog';
import OrderCasesPanel from '@/pages/admin/orders/order-cases-panel';
import type { AdminOrderCase } from '@/pages/admin/orders/order-cases-panel';

export type SupplierPayableSummary = {
    id: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    gross_amount: Money;
    reversed_amount: Money;
    /** Already off the net amount; null when there is none (D140). */
    platform_fee: Money | null;
    net_amount: Money;
    delivered_at: string | null;
    payment_settled_at: string | null;
    eligible_at: string | null;
    settled_at: string | null;
    cancelled_at: string | null;
};

export type AdminOrderDetail = {
    id: string;
    reference: string;
    source: string;
    status: string;
    status_tone: StatusTone;
    /** The one status everybody sees (D50); the detailed status sits beside it. */
    stage: string;
    stage_tone: StatusTone;
    account_type: 'conditional' | 'non_conditional';
    /** A Storefront order's Partner profit, and whether staff may confirm its COD; null for any other order. */
    storefront_profit?: AdminStorefrontProfit | null;
    lifecycle: OrderLifecycle;
    account: string;
    placed_by: string | null;
    /** The partner website an order came through, where one did (§18.5). */
    website: { id: string; name: string } | null;
    storefront_reference: string | null;
    website_customer: {
        id: string;
        mobile: string;
        is_guest: boolean;
    } | null;
    placed_at: string;
    paid_at: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    held_at: string | null;
    hold_reason: string | null;
    customer_note: string | null;
    /** Who the order is for and where it goes, as the server reads it. */
    customer_details: OrderCustomerDetails;
    intended_resale_channel: string | null;
    coupon_code: string | null;
    /** The server's own breakdown; optional lines are null when nothing is on them. */
    totals: {
        subtotal: Money;
        discount: Money | null;
        delivery: Money;
        /** A delivery-charge rule set it to zero on purpose. */
        delivery_free: boolean;
        /** The area the frozen charge was priced for, already translated. */
        delivery_area: string | null;
        tax: Money | null;
        cod_fee: Money | null;
        extra_charge?: { amount: Money; label: string } | null;
        platform_fee?: PlatformFeeLine | null;
        total: Money;
    };
    lines: {
        id: string;
        name: string;
        /** The catalogue product's page; null when the viewer may not open it or it was deleted. */
        product_url: string | null;
        /** The product's (or its variation's) photo; null without one. */
        image?: string | null;
        sku: string;
        variant: string | null;
        /** A website order's line: from the Partner's own stock or Banij's. */
        stock_source?: 'my_products' | 'banij' | null;
        quantity: number;
        unit_price: Money;
        total: Money;
        /** A Non-Conditional account's declared resale/COD amount (D-new). */
        resale_amount: Money | null;
        /** The product cost waits on this line's proceeds, whatever the account type. */
        defers_product_cost?: boolean;
        /**
         * This line's reseller-earning settlement (D-new): two independent
         * facts, `Delivered` and the COD cash actually collected, neither of
         * which alone credits anything. Null until `Delivered` is reached
         * once.
         */
        proceeds: {
            resale_amount: Money;
            recovered_amount: Money;
            delivered_at: string | null;
            cod_collected_at: string | null;
            cod_amount_collected: Money | null;
            eligible_at: string | null;
            reseller_earning: Money | null;
            flagged_for_review: boolean;
        } | null;
        can_record_cod_collection: boolean;
        reservation: {
            reference: string;
            status: string;
            expires_at: string;
        } | null;
        /**
         * One row per source currently holding part of this line — several
         * when it is split across sources (Advanced Order Management batch,
         * Commit 3), one in the ordinary unsplit case, none before any
         * allocation has been made.
         */
        allocations: {
            id: string;
            source_type: string;
            source_type_label: string;
            /** Withheld (null) for a Supplier-sourced line without supplier_pricing.view. */
            source_label: string | null;
            quantity: number;
            /** Withheld (null) without the permission for this source's figures (D25). */
            unit_cost: Money | null;
            expected_margin: Money | null;
            allocated_at: string;
            fulfilment_commitment: FulfilmentCommitment | null;
            /** Withheld (null) without supplier_pricing.view, same as unit_cost (§8, P13-26). */
            payable: SupplierPayableSummary | null;
        }[];
        allocated_quantity: number;
        remaining_quantity: number;
        can_allocate: boolean;
        /** A line checkout gave a vendor, with no staff allocation (D131). */
        vendor_commitment?: FulfilmentCommitment | null;
    }[];
    payment: {
        reference: string;
        status: string;
        method: string;
        gateway: string | null;
        gateway_mode: string | null;
        expires_at: string | null;
        completed_at: string | null;
        reconciliation_reason: string | null;
        /** Part paid from the wallet beside the online payment (D138). */
        wallet_part?: {
            reference: string;
            amount: Money;
            online_amount: Money;
            status: string;
        } | null;
    } | null;
    invoice: { number: string } | null;
    /**
     * A cash-on-delivery order's confirmation, or null for any other.
     *
     * Staff see how many guesses have been used, which is what answers "the
     * customer says their code does not work". The code itself is held hashed
     * and reaches no screen, no prop and no log (§6.2).
     */
    confirmation: {
        state: 'pending' | 'confirmed' | 'cancelled';
        expires_at: string | null;
        code_outstanding: boolean;
        resend_available_in: number;
        attempts_used: number;
        attempts_allowed: number;
        /** Whether the last code reached the SMS provider: sent, failed, or none tried. */
        code_delivery: 'sent' | 'failed' | null;
        sends_used: number;
        sends_allowed: number;
    } | null;
    history: {
        previous_status: string | null;
        new_status: string;
        at: string;
        source: string;
        actor: string | null;
        reason: string | null;
        internal_note: string | null;
    }[];
    /** Empty ([]) without manage_shipments (Advanced Order Management batch, Commit 5). */
    shipments: OrderShipment[];
    courier_providers: CourierProviderOption[];
};

type Props = {
    order: AdminOrderDetail;
    can: {
        cancel: boolean;
        /** Cancelling a paid wholesale order refunds this much to the business's wallet. */
        cancel_refund?: Money | null;
        /** Paid for, with nothing to give back: cancelling moves no money. */
        cancel_without_refund?: boolean;
        /** What a courier still has of it, asked about before it is cancelled. */
        cancel_parcel?: CancelParcel | null;
        /** The courier cancelled its parcel; the order itself is not cancelled. */
        parcel_ended?: boolean;
        manage_shipments: boolean;
        record_cod_collection: boolean;
    };
    exchange_origin?: ExchangeOrigin | null;
    /** The returns and exchanges on this order (D35). */
    cases?: AdminOrderCase[];
    /** Where staff open a new return or exchange on this order; null when they may not. */
    open_case_url?: string | null;
    /** A storefront order's steps (D34), shown on this page; null for every other order. */
    store_order?: StoreOrderSteps | null;
    /** Every other order's named steps (D48); null for a storefront order. */
    order_steps?: StoreOrderSteps | null;
    /** Correcting the order through revisions, and its revision history (D38). */
    revision?: OrderRevisionPanel | null;
    /**
     * What "Update delivery status" opens with (D55), and an undelivered
     * order's send-again or refund choices (D56); null before it ships.
     */
    delivery_settlement?:
        | (DeliveryPanel & { undelivered?: UndeliveredOrder | null })
        | null;
    /** Refunds of this order that wait to be decided or given back (D75). */
    waiting_refunds?: WaitingRefund[];
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * One order as the staff who review it see it (§18.4, §18.5).
 *
 * Everything the buyer's page leaves out on purpose — why an order is held, why a
 * payment is under reconciliation, who moved it and their note — is shown here,
 * in words. The one action is cancelling an order nobody has paid for, with a
 * reason; resolving a held order is said plainly to be done elsewhere.
 */
export default function AdminOrder({
    order,
    can,
    exchange_origin,
    cases = [],
    open_case_url = null,
    store_order = null,
    order_steps = null,
    revision = null,
    delivery_settlement = null,
    waiting_refunds,
}: Props) {
    const { t, locale } = useTranslation();
    const [cancelling, setCancelling] = useState(false);
    const [parcelAnswers, setParcelAnswers] = useState(noParcelAnswers);
    const [amending, setAmending] = useState(false);
    // The parcel still going, and its label: what the progress checklist prints.
    const liveShipment =
        order.shipments.find((shipment) => shipment.status !== 'cancelled') ??
        null;
    const parcelLabel = liveShipment?.label ?? null;
    const mayRevise =
        revision !== null &&
        (revision.can.edit_customer || revision.can.edit_address);
    // The full Order Details editor (D38, amended 2026-11-26): only while the
    // order may still be revised, for staff who may change any part of it.
    const mayAmend =
        revision !== null &&
        revision.blocker === null &&
        (mayRevise ||
            revision.can.revise_items === true ||
            revision.can.revise_financials === true);
    // A storefront order is cancelled as a store order: before it leaves the
    // warehouse, paid or not. Every other order keeps the unpaid-order cancel.
    const mayCancel = store_order ? store_order.can.cancel : can.cancel;
    const [allocating, setAllocating] = useState<AllocationLine | null>(null);
    // The line outlives `codOpen`, so its window keeps its words while it slides away.
    const [recordingCod, setRecordingCod] = useState<{
        id: string;
        name: string;
        resaleAmount: Money | null;
    } | null>(null);
    const [codOpen, setCodOpen] = useState(false);
    const at = (value: string | null) =>
        value ? new Date(value).toLocaleString(locale) : '—';
    // What the customer kept of a partial delivery is asked in its own notice (D74).
    const awaitsCount = delivery_settlement?.awaits_count === true;
    const mayRecordDelivery =
        delivery_settlement?.can_record === true && !awaitsCount;
    const hasActions =
        order.source === 'website' ||
        mayRecordDelivery ||
        (mayAmend && revision?.amend != null) ||
        mayCancel;

    return (
        <>
            <Head title={order.reference} />

            <PageContainer>
                <BackLink
                    href={index()}
                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-sm"
                >
                    <ArrowLeft className="size-4" aria-hidden="true" />
                    {t('orders.admin.back')}
                </BackLink>

                <PageHeader
                    title={order.reference}
                    description={`${order.account} · ${t('orders.view.placed', { date: at(order.placed_at) })}`}
                    actions={
                        // The buttons themselves, so a phone's header row shares them out.
                        hasActions ? (
                            <>
                                {/* The status is the summary row's Order status card: one place, not two. */}
                                {order.source === 'website' && (
                                    <CustomerHistoryButton
                                        url={showCustomerHistory.url(order.id)}
                                        shortOnPhone
                                        size="default"
                                    />
                                )}
                                {/* What happened to the parcel: delivered, partly, returned (D55). */}
                                {delivery_settlement && mayRecordDelivery && (
                                    <DeliveryOutcomeDialog
                                        orderId={order.id}
                                        panel={delivery_settlement}
                                    />
                                )}
                                {mayAmend && revision?.amend && (
                                    <AmendOrderDialog
                                        orderId={order.id}
                                        revision={revision}
                                        amend={revision.amend}
                                        open={amending}
                                        onOpenChange={setAmending}
                                    />
                                )}
                                {mayCancel && (
                                    <Button
                                        variant="outline"
                                        onClick={() => setCancelling(true)}
                                    >
                                        {t('orders.admin.cancel')}
                                    </Button>
                                )}
                            </>
                        ) : undefined
                    }
                />

                {/* The courier ended the parcel; only staff end the order. */}
                {can.parcel_ended && (
                    <Notice
                        tone="warning"
                        title={t('orders.admin.cancel_parcel.ended_title')}
                        action={
                            mayCancel ? (
                                <Button
                                    size="sm"
                                    variant="destructive"
                                    onClick={() => setCancelling(true)}
                                >
                                    {t('orders.admin.cancel')}
                                </Button>
                            ) : undefined
                        }
                    >
                        {t('orders.admin.cancel_parcel.ended')}
                    </Notice>
                )}

                {/* The four facts staff look for first. */}
                <OrderSummaryStrip
                    total={order.totals.total}
                    paymentMethod={
                        order.payment
                            ? t(
                                  `orders.admin.payment_methods.${order.payment.method}`,
                              )
                            : null
                    }
                    stage={t(`orders.stages.${order.stage}`)}
                    stageTone={order.stage_tone}
                    status={t(`orders.statuses.${order.status}`)}
                    payment={paymentShort(t, order.payment?.status)}
                    paymentTone={paymentTone(order.payment?.status)}
                    paymentHint={order.payment?.reference}
                    delivery={order.lifecycle.delivery.status_label}
                    deliveryTone={order.lifecycle.delivery.status_tone}
                    deliveryHint={
                        liveShipment
                            ? [
                                  liveShipment.provider,
                                  liveShipment.tracking_number,
                              ]
                                  .filter(Boolean)
                                  .join(' · ')
                            : order.lifecycle.courier.status_label
                    }
                />

                <ExchangeOriginNotice origin={exchange_origin} />

                {mayRevise && revision?.blocker_message && (
                    <Notice
                        tone="warning"
                        role="status"
                        title={t('orders.revision.blocked_title')}
                    >
                        <p>{revision.blocker_message}</p>
                    </Notice>
                )}

                {order.hold_reason && (
                    <Notice
                        tone="warning"
                        role="status"
                        title={t('orders.admin.sections.hold')}
                    >
                        <p>{order.hold_reason}</p>
                        <p className="text-xs">
                            {t('orders.admin.resolution_pending')}
                        </p>
                    </Notice>
                )}

                <WaitingRefundsNotice refunds={waiting_refunds} />
                {delivery_settlement && awaitsCount && (
                    <Notice
                        tone="warning"
                        role="status"
                        title={t('delivery_outcome.ui.count_notice_title')}
                        action={
                            delivery_settlement.can_record ? (
                                <DeliveryOutcomeDialog
                                    orderId={order.id}
                                    panel={delivery_settlement}
                                />
                            ) : undefined
                        }
                        data-test="awaits-count"
                    >
                        <p>
                            {delivery_settlement.paid_profit
                                ? t('delivery_outcome.ui.count_paid_profit', {
                                      amount: delivery_settlement.paid_profit
                                          .formatted,
                                  })
                                : t(
                                      delivery_settlement.earns_profit
                                          ? 'delivery_outcome.ui.count_notice'
                                          : 'delivery_outcome.ui.count_notice_other',
                                  )}
                        </p>
                    </Notice>
                )}

                {order.payment?.reconciliation_reason && (
                    <Notice
                        tone="warning"
                        role="status"
                        title={t('orders.admin.sections.reconciliation')}
                    >
                        <p>{order.payment.reconciliation_reason}</p>
                    </Notice>
                )}

                {/*
                    Below lg the two columns are one list of cards (their
                    wrappers step aside), so the customer and the order's
                    details come before the long activity log on a phone.
                */}
                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="min-w-0 max-lg:contents max-lg:*:min-w-0 lg:space-y-6">
                        {/* A storefront order moves by its named steps; every other order by its tracks. */}
                        {store_order ? (
                            <StoreOrderStepsPanel
                                steps={store_order}
                                label={parcelLabel}
                                orderId={order.id}
                            />
                        ) : (
                            order_steps && (
                                <StoreOrderStepsPanel
                                    steps={order_steps}
                                    label={parcelLabel}
                                    orderId={order.id}
                                />
                            )
                        )}

                        {can.manage_shipments && (
                            <ShipmentsPanel
                                orderId={order.id}
                                orderReference={order.reference}
                                shipments={order.shipments}
                                courierProviders={order.courier_providers}
                                // A wholesale parcel may still be sent another
                                // way, until a courier has been booked for it.
                                connected={
                                    store_order
                                        ? store_order.courier != null
                                        : order_steps?.courier?.shipment != null
                                }
                                prepaid={order.payment?.gateway != null}
                            />
                        )}

                        {delivery_settlement?.undelivered && (
                            <UndeliveredPanel
                                orderId={order.id}
                                undelivered={delivery_settlement.undelivered}
                                online={
                                    delivery_settlement.payment_method ===
                                    'online'
                                }
                                responsibilities={
                                    delivery_settlement.responsibilities
                                }
                            />
                        )}

                        <SectionCard
                            title={t('orders.admin.sections.lines')}
                            description={t('orders.view.items', {
                                count: order.lines.reduce(
                                    (sum, line) => sum + line.quantity,
                                    0,
                                ),
                            })}
                            contentClassName="p-0"
                            footer={
                                <OrderTotals
                                    totals={order.totals}
                                    note={
                                        <>
                                            {order.coupon_code && (
                                                <p>
                                                    {t('orders.view.coupon', {
                                                        code: order.coupon_code,
                                                    })}
                                                </p>
                                            )}
                                            {order.invoice && (
                                                <p>
                                                    {t('orders.view.invoice', {
                                                        number: order.invoice
                                                            .number,
                                                    })}
                                                </p>
                                            )}
                                        </>
                                    }
                                />
                            }
                        >
                            <ul className="divide-border divide-y">
                                {order.lines.map((line) => (
                                    // A phone keeps the price beside the name and puts
                                    // the line's button under it, across the card.
                                    <li
                                        key={line.id}
                                        className="grid grid-cols-[auto_minmax(0,1fr)_auto] items-start gap-3 px-4 py-4 sm:flex sm:gap-4 sm:px-5"
                                    >
                                        <ProductThumb
                                            src={line.image ?? null}
                                            label={line.name}
                                            className="size-14 shrink-0 rounded-lg"
                                        />
                                        <div className="min-w-0 flex-1 space-y-1">
                                            <p className="leading-6 font-medium">
                                                {line.product_url ? (
                                                    <Link
                                                        href={line.product_url}
                                                        className="underline-offset-4 hover:underline"
                                                    >
                                                        {line.name}
                                                    </Link>
                                                ) : (
                                                    line.name
                                                )}
                                            </p>
                                            <p className="text-muted-foreground font-mono text-xs">
                                                {line.sku}
                                                {line.variant
                                                    ? ` · ${line.variant}`
                                                    : ''}
                                            </p>
                                            {line.stock_source && (
                                                <p
                                                    className="text-muted-foreground text-xs"
                                                    data-test="line-stock-source"
                                                >
                                                    {t(
                                                        `orders.stock_source.${line.stock_source}`,
                                                    )}
                                                </p>
                                            )}
                                            <p className="text-muted-foreground text-xs tabular-nums">
                                                {t(
                                                    'orders.lines.quantity_each',
                                                    {
                                                        quantity: line.quantity,
                                                        amount: line.unit_price
                                                            .formatted,
                                                    },
                                                )}
                                            </p>
                                            {line.reservation && (
                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        'orders.admin.fields.reservation',
                                                    )}
                                                    {': '}
                                                    <span className="font-mono">
                                                        {
                                                            line.reservation
                                                                .reference
                                                        }
                                                    </span>
                                                    {' · '}
                                                    {t(
                                                        `inventory.reservation_statuses.${line.reservation.status}`,
                                                    )}
                                                </p>
                                            )}
                                            {line.vendor_commitment && (
                                                <FulfilmentCommitmentPanel
                                                    orderId={order.id}
                                                    itemId={line.id}
                                                    commitment={
                                                        line.vendor_commitment
                                                    }
                                                />
                                            )}
                                            {line.allocations.map(
                                                (allocation) => (
                                                    <div
                                                        key={allocation.id}
                                                        className="bg-muted/40 mt-2 rounded-lg px-3 py-2"
                                                    >
                                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                                            <p className="text-muted-foreground text-xs">
                                                                {t(
                                                                    'orders.admin.allocation.current',
                                                                )}
                                                                {': '}
                                                                {allocation.source_label ??
                                                                    allocation.source_type_label}
                                                                {' · '}
                                                                {t(
                                                                    'orders.lines.quantity_each',
                                                                    {
                                                                        quantity:
                                                                            allocation.quantity,
                                                                        amount: line
                                                                            .unit_price
                                                                            .formatted,
                                                                    },
                                                                )}
                                                            </p>
                                                            {line.can_allocate && (
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    onClick={() =>
                                                                        setAllocating(
                                                                            {
                                                                                id: line.id,
                                                                                name: line.name,
                                                                                sku: line.sku,
                                                                                replacingAllocationId:
                                                                                    allocation.id,
                                                                                quantity:
                                                                                    allocation.quantity,
                                                                            },
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'orders.admin.allocation.change_action',
                                                                    )}
                                                                </Button>
                                                            )}
                                                        </div>
                                                        {allocation.fulfilment_commitment && (
                                                            <FulfilmentCommitmentPanel
                                                                orderId={
                                                                    order.id
                                                                }
                                                                itemId={line.id}
                                                                commitment={
                                                                    allocation.fulfilment_commitment
                                                                }
                                                            />
                                                        )}
                                                        {allocation.payable && (
                                                            <div className="mt-2 flex flex-wrap items-center gap-2 border-t pt-2">
                                                                <StatusPill
                                                                    tone={
                                                                        allocation
                                                                            .payable
                                                                            .status_tone
                                                                    }
                                                                    label={
                                                                        allocation
                                                                            .payable
                                                                            .status_label
                                                                    }
                                                                />
                                                                <span className="text-muted-foreground text-xs">
                                                                    {t(
                                                                        'orders.admin.payable.net_amount',
                                                                    )}
                                                                    {': '}
                                                                </span>
                                                                <MoneyAmount
                                                                    amount={
                                                                        allocation
                                                                            .payable
                                                                            .net_amount
                                                                    }
                                                                    size="small"
                                                                />
                                                                {!isZero(
                                                                    allocation
                                                                        .payable
                                                                        .reversed_amount,
                                                                ) && (
                                                                    <span className="text-muted-foreground text-xs">
                                                                        (
                                                                        {t(
                                                                            'orders.admin.payable.reversed_amount',
                                                                        )}
                                                                        {': '}
                                                                        {
                                                                            allocation
                                                                                .payable
                                                                                .reversed_amount
                                                                                .formatted
                                                                        }
                                                                        )
                                                                    </span>
                                                                )}
                                                                {allocation
                                                                    .payable
                                                                    .platform_fee && (
                                                                    <span className="text-muted-foreground text-xs">
                                                                        (
                                                                        {t(
                                                                            'orders.admin.payable.platform_fee',
                                                                        )}
                                                                        {': '}
                                                                        {
                                                                            allocation
                                                                                .payable
                                                                                .platform_fee
                                                                                .formatted
                                                                        }
                                                                        )
                                                                    </span>
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                ),
                                            )}
                                            {(order.account_type ===
                                                'non_conditional' ||
                                                line.defers_product_cost) &&
                                                line.resale_amount && (
                                                    <ProceedsBlock
                                                        line={line}
                                                        onRecordCollection={() => {
                                                            setRecordingCod({
                                                                id: line.id,
                                                                name: line.name,
                                                                resaleAmount:
                                                                    line.resale_amount,
                                                            });
                                                            setCodOpen(true);
                                                        }}
                                                    />
                                                )}
                                        </div>
                                        <div className="contents sm:flex sm:shrink-0 sm:flex-col sm:items-end sm:gap-2">
                                            <MoneyAmount
                                                amount={line.total}
                                                className="leading-6 font-semibold"
                                            />
                                            {line.can_allocate &&
                                                line.remaining_quantity > 0 && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        className="max-sm:col-span-2 max-sm:col-start-2"
                                                        onClick={() =>
                                                            setAllocating({
                                                                id: line.id,
                                                                name: line.name,
                                                                sku: line.sku,
                                                                quantity:
                                                                    line.remaining_quantity,
                                                            })
                                                        }
                                                    >
                                                        {line.allocations
                                                            .length > 0
                                                            ? t(
                                                                  'orders.admin.allocation.split_action',
                                                              )
                                                            : t(
                                                                  'orders.admin.allocation.action',
                                                              )}
                                                    </Button>
                                                )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>

                        <OrderCasesPanel
                            cases={cases}
                            openUrl={open_case_url}
                        />

                        <div className="space-y-4 max-lg:order-last sm:space-y-6">
                            <OrderActivity
                                history={order.history}
                                lifecycle={order.lifecycle}
                            />

                            {revision && (
                                <RevisionHistory history={revision.history} />
                            )}
                        </div>
                    </div>

                    <div className="max-lg:contents max-lg:*:min-w-0 lg:space-y-6">
                        {/* Read here; changed only in the Order Details editor (D38). */}
                        {/* One way into the order editor: "Edit order" at the top of the page. */}
                        <OrderCustomerCard customer={order.customer_details} />

                        <SectionCard title={t('orders.view.details')}>
                            <DetailList>
                                <DetailItem
                                    label={t('orders.admin.fields.account')}
                                    span
                                >
                                    {order.account}
                                </DetailItem>
                                {order.placed_by && (
                                    <DetailItem
                                        label={t(
                                            'orders.admin.fields.placed_by',
                                        )}
                                        span
                                    >
                                        {order.placed_by}
                                    </DetailItem>
                                )}
                                <DetailItem
                                    label={t('orders.admin.fields.placed_at')}
                                    span
                                >
                                    {at(order.placed_at)}
                                </DetailItem>
                                <DetailItem
                                    label={t('orders.admin.fields.source')}
                                >
                                    {t(`orders.admin.sources.${order.source}`)}
                                </DetailItem>
                                {order.website && (
                                    <DetailItem
                                        label={t('orders.admin.fields.website')}
                                    >
                                        {order.website.name}
                                    </DetailItem>
                                )}
                                {order.storefront_reference && (
                                    <DetailItem
                                        label={t(
                                            'orders.admin.fields.storefront_reference',
                                        )}
                                    >
                                        <span className="font-mono">
                                            {order.storefront_reference}
                                        </span>
                                    </DetailItem>
                                )}
                                {order.website_customer && (
                                    <DetailItem
                                        label={t(
                                            'orders.admin.fields.website_customer',
                                        )}
                                    >
                                        <span className="font-mono">
                                            {order.website_customer.mobile}
                                        </span>
                                        {order.website_customer.is_guest && (
                                            <span className="text-muted-foreground ms-1.5 text-xs font-normal">
                                                {t('orders.admin.fields.guest')}
                                            </span>
                                        )}
                                    </DetailItem>
                                )}
                                {order.intended_resale_channel && (
                                    <DetailItem
                                        label={t('orders.admin.fields.resale')}
                                    >
                                        {t(
                                            `orders.resale.channels.${order.intended_resale_channel}`,
                                        )}
                                    </DetailItem>
                                )}
                                {order.coupon_code && (
                                    <DetailItem
                                        label={t('orders.admin.fields.coupon')}
                                    >
                                        {order.coupon_code}
                                    </DetailItem>
                                )}
                                {order.invoice && (
                                    <DetailItem
                                        label={t('orders.admin.fields.invoice')}
                                    >
                                        <span className="font-mono">
                                            {order.invoice.number}
                                        </span>
                                    </DetailItem>
                                )}
                                {order.customer_note && (
                                    <DetailItem
                                        label={t('orders.view.customer_note')}
                                        span
                                    >
                                        <span className="bg-muted/40 block rounded-lg px-3 py-2 font-normal whitespace-pre-line">
                                            {order.customer_note}
                                        </span>
                                    </DetailItem>
                                )}
                            </DetailList>
                        </SectionCard>

                        {order.payment && (
                            <SectionCard
                                title={t('orders.admin.sections.payment')}
                            >
                                <DetailList>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.fields.payment_status',
                                        )}
                                        span
                                    >
                                        <StatusPill
                                            tone={paymentTone(
                                                order.payment.status,
                                            )}
                                            label={t(
                                                `orders.admin.payment_statuses.${order.payment.status}`,
                                            )}
                                        />
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.fields.payment_method',
                                        )}
                                    >
                                        {t(
                                            `orders.admin.payment_methods.${order.payment.method}`,
                                        )}
                                    </DetailItem>
                                    {order.payment.gateway && (
                                        <DetailItem
                                            label={t(
                                                'orders.admin.fields.gateway',
                                            )}
                                        >
                                            {order.payment.gateway}
                                            {order.payment.gateway_mode
                                                ? ` (${order.payment.gateway_mode})`
                                                : ''}
                                        </DetailItem>
                                    )}
                                    <DetailItem
                                        label={t(
                                            'orders.admin.fields.reference',
                                        )}
                                        span
                                    >
                                        <span className="font-mono">
                                            {order.payment.reference}
                                        </span>
                                    </DetailItem>
                                    {order.payment.wallet_part && (
                                        <>
                                            <DetailItem
                                                label={t(
                                                    'orders.payment.online_part',
                                                )}
                                            >
                                                <MoneyAmount
                                                    amount={
                                                        order.payment
                                                            .wallet_part
                                                            .online_amount
                                                    }
                                                />
                                            </DetailItem>
                                            <DetailItem
                                                label={t(
                                                    'orders.admin.fields.wallet_part',
                                                )}
                                            >
                                                <MoneyAmount
                                                    amount={
                                                        order.payment
                                                            .wallet_part.amount
                                                    }
                                                />
                                                {` · ${order.payment.wallet_part.status} · `}
                                                <span className="font-mono">
                                                    {
                                                        order.payment
                                                            .wallet_part
                                                            .reference
                                                    }
                                                </span>
                                            </DetailItem>
                                        </>
                                    )}
                                    <DetailItem
                                        label={t(
                                            'orders.admin.fields.expires_at',
                                        )}
                                    >
                                        {at(order.payment.expires_at)}
                                    </DetailItem>
                                    {order.payment.completed_at && (
                                        <DetailItem
                                            label={t(
                                                'orders.admin.fields.completed_at',
                                            )}
                                        >
                                            {at(order.payment.completed_at)}
                                        </DetailItem>
                                    )}
                                </DetailList>
                            </SectionCard>
                        )}

                        {order.storefront_profit && (
                            <AdminStorefrontProfitPanel
                                orderId={order.id}
                                data={order.storefront_profit}
                            />
                        )}

                        {order.confirmation && (
                            <SectionCard
                                title={t('orders.admin.sections.confirmation')}
                                description={t(
                                    'orders.admin.confirmation.hint',
                                )}
                            >
                                <DetailList>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.confirmation.state',
                                        )}
                                        span
                                    >
                                        {t(
                                            `orders.admin.confirmation.states.${order.confirmation.state}`,
                                        )}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.confirmation.code',
                                        )}
                                    >
                                        {order.confirmation.code_outstanding
                                            ? t(
                                                  'orders.admin.confirmation.code_sent',
                                              )
                                            : t(
                                                  'orders.admin.confirmation.code_none',
                                              )}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.confirmation.expires',
                                        )}
                                    >
                                        {at(order.confirmation.expires_at)}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.confirmation.attempts',
                                        )}
                                    >
                                        {t(
                                            'orders.admin.confirmation.attempts_value',
                                            {
                                                used: String(
                                                    order.confirmation
                                                        .attempts_used,
                                                ),
                                                allowed: String(
                                                    order.confirmation
                                                        .attempts_allowed,
                                                ),
                                            },
                                        )}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.confirmation.sends',
                                        )}
                                    >
                                        {t(
                                            'orders.admin.confirmation.sends_value',
                                            {
                                                used: String(
                                                    order.confirmation
                                                        .sends_used,
                                                ),
                                                allowed: String(
                                                    order.confirmation
                                                        .sends_allowed,
                                                ),
                                            },
                                        )}
                                    </DetailItem>
                                    <DetailItem
                                        label={t(
                                            'orders.admin.confirmation.delivery',
                                        )}
                                    >
                                        {t(
                                            `orders.admin.confirmation.delivery_states.${order.confirmation.code_delivery ?? 'none'}`,
                                        )}
                                    </DetailItem>
                                    {order.confirmation.state === 'pending' && (
                                        <DetailItem
                                            label={t(
                                                'orders.admin.confirmation.resend',
                                            )}
                                        >
                                            {order.confirmation
                                                .resend_available_in > 0
                                                ? t(
                                                      'orders.admin.confirmation.resend_in',
                                                      {
                                                          seconds: String(
                                                              order.confirmation
                                                                  .resend_available_in,
                                                          ),
                                                      },
                                                  )
                                                : t(
                                                      'orders.admin.confirmation.resend_now',
                                                  )}
                                        </DetailItem>
                                    )}
                                </DetailList>
                            </SectionCard>
                        )}

                        {order.cancellation_reason && (
                            <SectionCard
                                title={t('orders.admin.sections.cancellation')}
                            >
                                <p className="text-sm">
                                    {order.cancellation_reason}
                                </p>
                                <p className="text-muted-foreground mt-1 text-xs">
                                    {at(order.cancelled_at)}
                                </p>
                            </SectionCard>
                        )}
                    </div>
                </div>
            </PageContainer>

            {mayCancel && (
                <Dialog open={cancelling} onOpenChange={setCancelling}>
                    <DialogContent className="sm:max-w-lg">
                        <DialogHeader>
                            <DialogTitle>
                                {t('orders.admin.cancel_title', {
                                    reference: order.reference,
                                })}
                            </DialogTitle>
                            <DialogDescription>
                                {can.cancel_refund
                                    ? t(
                                          'orders.admin.cancel_refund_description',
                                          {
                                              amount: can.cancel_refund
                                                  .formatted,
                                          },
                                      )
                                    : t(
                                          can.cancel_without_refund
                                              ? 'orders.admin.cancel_no_refund_description'
                                              : 'orders.admin.cancel_description',
                                      )}
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...(store_order
                                ? {
                                      action: store_order.urls.cancel,
                                      method: 'post' as const,
                                  }
                                : OrderController.cancel.form(order.id))}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setCancelling(false)}
                            className="space-y-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <CancelParcelFields
                                        parcel={can.cancel_parcel}
                                        answers={parcelAnswers}
                                        onChange={setParcelAnswers}
                                        error={errors.parcel_cancelled}
                                    />
                                    {Object.entries(parcelAnswers).map(
                                        ([name, value]) => (
                                            <input
                                                key={name}
                                                type="hidden"
                                                name={name}
                                                value={value ? '1' : '0'}
                                            />
                                        ),
                                    )}
                                    <div className="grid gap-2">
                                        <Label htmlFor="cancel-reason">
                                            {t('orders.admin.reason')}
                                        </Label>
                                        <ReasonTextarea
                                            context="order_cancel"
                                            id="cancel-reason"
                                            name="reason"
                                            rows={3}
                                            minLength={10}
                                            maxLength={1000}
                                            required
                                            className={controlClass}
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t('orders.admin.reason_help')}
                                        </p>
                                        <InputError message={errors.reason} />
                                    </div>

                                    <DialogFooter>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            onClick={() => setCancelling(false)}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            variant="destructive"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('orders.admin.cancel')}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}

            <AllocationPanel
                open={allocating !== null}
                onOpenChange={(next) => {
                    if (!next) setAllocating(null);
                }}
                orderId={order.id}
                line={allocating}
            />

            {can.record_cod_collection && recordingCod && (
                <Dialog open={codOpen} onOpenChange={setCodOpen}>
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>
                                {t('orders.admin.cod_collection.title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('orders.admin.cod_collection.description', {
                                    name: recordingCod.name,
                                })}
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...OrderController.recordCodCollection.form({
                                order: order.id,
                                item: recordingCod.id,
                            })}
                            options={{ preserveScroll: true }}
                            onSuccess={() => setCodOpen(false)}
                            className="space-y-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="cod-amount-collected">
                                            {t(
                                                'orders.admin.cod_collection.amount_collected',
                                            )}
                                        </Label>
                                        <input
                                            id="cod-amount-collected"
                                            name="amount_collected"
                                            type="text"
                                            inputMode="decimal"
                                            pattern="^\d+(\.\d{1,2})?$"
                                            required
                                            defaultValue={
                                                recordingCod.resaleAmount
                                                    ?.amount
                                            }
                                            className={controlClass}
                                            placeholder="0.00"
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'orders.admin.cod_collection.amount_help',
                                            )}
                                        </p>
                                        <InputError
                                            message={errors.amount_collected}
                                        />
                                    </div>

                                    <DialogFooter>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            onClick={() => setCodOpen(false)}
                                        >
                                            {t('common.actions.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t(
                                                'orders.admin.cod_collection.submit',
                                            )}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            )}
        </>
    );
}

function ProceedsBlock({
    line,
    onRecordCollection,
}: {
    line: AdminOrderDetail['lines'][number];
    onRecordCollection: () => void;
}) {
    const { t } = useTranslation();
    const proceeds = line.proceeds;

    return (
        <div className="bg-muted/40 mt-2 rounded-lg px-3 py-2">
            <p className="text-muted-foreground text-xs">
                {t('orders.admin.proceeds.resale_amount')}
                {': '}
                <span className="text-foreground font-medium">
                    {line.resale_amount?.formatted}
                </span>
            </p>

            {proceeds === null ? (
                <p className="text-muted-foreground mt-1 text-xs">
                    {t('orders.admin.proceeds.awaiting_delivery')}
                </p>
            ) : (
                <>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {t('orders.admin.proceeds.recovered_amount')}
                        {': '}
                        {proceeds.recovered_amount.formatted}
                    </p>

                    {proceeds.cod_collected_at !== null && (
                        <p className="text-muted-foreground mt-1 text-xs">
                            {t('orders.admin.proceeds.collected_amount')}
                            {': '}
                            {proceeds.cod_amount_collected?.formatted}
                        </p>
                    )}

                    {proceeds.eligible_at !== null &&
                        proceeds.reseller_earning && (
                            <div className="mt-2 flex flex-wrap items-center gap-2 border-t pt-2">
                                <StatusPill
                                    tone={
                                        proceeds.flagged_for_review
                                            ? 'warning'
                                            : 'success'
                                    }
                                    label={
                                        proceeds.flagged_for_review
                                            ? t('orders.admin.proceeds.flagged')
                                            : t('orders.admin.proceeds.settled')
                                    }
                                />
                                <span className="text-muted-foreground text-xs">
                                    {t('orders.admin.proceeds.earning')}
                                    {': '}
                                </span>
                                <MoneyAmount
                                    amount={proceeds.reseller_earning}
                                    size="small"
                                />
                            </div>
                        )}
                </>
            )}

            {/*
                Independent of whether `Delivered` has been reached yet — the
                two facts can arrive in either order (D-new) — so this is
                offered whenever it is not yet recorded, not only once a
                settlement row exists.
            */}
            {!proceeds?.cod_collected_at && line.can_record_cod_collection && (
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    className="mt-1"
                    onClick={onRecordCollection}
                >
                    {t('orders.admin.cod_collection.action')}
                </Button>
            )}
        </div>
    );
}

AdminOrder.layout = {
    breadcrumbs: [
        {
            title: 'nav.orders',
            href: index(),
        },
    ],
};
