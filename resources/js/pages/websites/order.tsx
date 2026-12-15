import { Form, Head } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import CustomerHistoryButton from '@/components/customer-history/customer-history-button';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import OrderCustomerCard from '@/components/order-customer-card';
import type { OrderCustomerDetails } from '@/components/order-customer-card';
import OrderTimeline from '@/components/order-timeline';
import PartnerEditOrderDialog, {
    type PartnerOrderEditorData,
} from '@/components/orders/partner-edit-order-dialog';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import StoreOrderTimeline from '@/components/store-order-timeline';
import type { StoreOrderTimelineData } from '@/components/store-order-timeline';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { show as showCustomerHistory } from '@/routes/orders/customer-history';
import WebsiteOrderController from '@/actions/App/Http/Controllers/Erp/WebsiteOrderController';
import { orderPaymentTone } from '@/lib/website-order';
import type { StatusTone } from '@/lib/status';
import { go as manageWebsiteGo } from '@/routes/websites';
import { index as ordersIndex } from '@/routes/websites/orders';
import WebsiteOrderReturns from '@/components/website-order-returns';
import type {
    WebsiteOrderAddress,
    WebsiteOrderDetail,
    WebsiteOrderReturn,
    WebsiteOrderReturnable,
} from '@/types/website-order';
import type { TimelineEntry } from '@/types/stores';

type Props = {
    website: {
        id: string;
        name: string;
        host?: string;
        status?: string;
        status_label?: string;
        unread_messages?: number;
    };
    order: WebsiteOrderDetail;
    returnable: WebsiteOrderReturnable;
    returns: WebsiteOrderReturn[];
    reasons: string[];
    can: { cancel: boolean; request_return: boolean };
    /** The order's stage (D50), shown first as on Banij staff's page. */
    stage: { label: string; tone: StatusTone };
    /** "Edit order": the customer's details and address, before processing. */
    editor: PartnerOrderEditorData;
    /** The Progress steps, as Banij staff see them (StoreOrderTimeline). */
    progress: StoreOrderTimelineData;
    /** Who the order is for, for the shared customer card. */
    customer_card: OrderCustomerDetails;
    /** Everything recorded about the order, oldest first (D29). */
    history?: TimelineEntry[];
};

/**
 * One order a partner's website took (§16.3, §18.4, P5-13, P6-8, P6-10).
 *
 * What was bought and for how much, who bought it and where it goes, where the
 * payment stands, how long the stock is held, and the timeline in the words the
 * customer was given. An order nobody has paid for can be cancelled here; one
 * that has been paid is refunded, not cancelled.
 */
export default function WebsiteOrder({
    website,
    order,
    returnable,
    returns,
    reasons,
    can,
    history,
    stage,
    editor,
    progress,
    customer_card,
}: Props) {
    const { t, locale } = useTranslation();
    const [confirming, setConfirming] = useState(false);

    const when = (value: string) => new Date(value).toLocaleString(locale);

    const address = (value: WebsiteOrderAddress) =>
        value === null
            ? '—'
            : [
                  value.line1,
                  value.line2,
                  value.city,
                  value.district,
                  value.postcode,
                  value.country,
              ]
                  .filter(Boolean)
                  .join(', ');

    return (
        <>
            <Head title={order.reference} />

            <WebsiteWorkspace website={website} current="orders">
                <PageHeader
                    title={order.reference}
                    description={order.storefront_reference ?? undefined}
                    back={{
                        href: ordersIndex(website.id),
                        label: t('website.orders.title'),
                    }}
                />

                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 space-y-1.5">
                        <div className="flex flex-wrap items-center gap-2">
                            {/* The stage, as Banij staff see it first. */}
                            <StatusPill tone={stage.tone} label={stage.label} />
                            {order.payment_state && (
                                <StatusPill
                                    tone={orderPaymentTone(order.payment_state)}
                                    label={t(
                                        `website.orders.payment_states.${order.payment_state}`,
                                    )}
                                />
                            )}
                            <StatusPill
                                tone="neutral"
                                label={t(
                                    `website.orders.payment_methods.${order.payment_method}`,
                                )}
                            />
                        </div>
                        {/* The exact status behind the stage. */}
                        <p
                            className="text-muted-foreground text-xs"
                            data-test="order-detail-status"
                        >
                            {t(`orders.statuses.${order.status}`)} ·{' '}
                            {t('website.orders.placed')}:{' '}
                            {when(order.placed_at)}
                        </p>
                        {!editor.can_edit && editor.closed_message && (
                            <p className="text-muted-foreground text-xs">
                                {t('orders.partner_view.edit_closed')}
                            </p>
                        )}
                    </div>
                    {editor.can_edit && (
                        <PartnerEditOrderDialog
                            editor={editor}
                            reference={order.reference}
                        />
                    )}
                </div>

                {/* Two columns, as on Banij staff's order page: the order on the left, who and what next on the right. */}
                {/* Below `lg` the two run as one column of cards, the
                    order's full history moved to the end: the customer and
                    the order's facts come before a long log. */}
                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start">
                    <div className="min-w-0 max-lg:contents lg:space-y-6">
                        {/* The same Progress steps Banij staff see: each stage, when, and who moved it. */}
                        <SectionCard
                            title={t('store_orders.timeline')}
                            actions={
                                <StatusPill
                                    tone={stage.tone}
                                    label={stage.label}
                                />
                            }
                        >
                            <StoreOrderTimeline timeline={progress} />
                        </SectionCard>

                        <SectionCard
                            title={t('website.orders.items')}
                            contentClassName="p-0"
                        >
                            {/* Laid out as Banij staff's order lines are. */}
                            <ul className="divide-border divide-y">
                                {order.lines.map((line) => (
                                    <li
                                        key={line.id}
                                        className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 max-sm:flex-nowrap sm:px-5"
                                    >
                                        <div className="min-w-0 space-y-0.5">
                                            <p className="font-medium">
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
                                                    {t('website.orders.stock')}:{' '}
                                                    {
                                                        line.reservation
                                                            .status_label
                                                    }
                                                    {line.reservation.status ===
                                                        'active' &&
                                                        ` · ${t('website.orders.held_until', { time: when(line.reservation.expires_at) })}`}
                                                </p>
                                            )}
                                        </div>
                                        <MoneyAmount
                                            amount={line.total}
                                            className="shrink-0"
                                        />
                                    </li>
                                ))}
                            </ul>

                            <dl className="border-border space-y-1 border-t px-4 py-3 text-sm sm:px-5">
                                {(
                                    [
                                        ['subtotal', order.totals.subtotal],
                                        ['discount', order.totals.discount],
                                        ['delivery', order.totals.delivery],
                                        ['tax', order.totals.tax],
                                    ] as const
                                ).map(([key, amount]) => (
                                    <div
                                        key={key}
                                        className="flex justify-between"
                                    >
                                        <dt className="text-muted-foreground">
                                            {t(`website.orders.totals.${key}`)}
                                            {key === 'delivery' &&
                                                order.totals.delivery_area &&
                                                ` (${order.totals.delivery_area})`}
                                        </dt>
                                        <dd>
                                            {key === 'delivery' &&
                                            order.totals.delivery_free ? (
                                                t('delivery_charges.free')
                                            ) : (
                                                <MoneyAmount amount={amount} />
                                            )}
                                        </dd>
                                    </div>
                                ))}
                                <div className="flex justify-between font-semibold">
                                    <dt>{t('website.orders.totals.total')}</dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={order.totals.total}
                                        />
                                    </dd>
                                </div>
                            </dl>
                        </SectionCard>

                        <SectionCard title={t('orders.delivery.title')}>
                            {order.tracks && (
                                <div className="mb-4 flex flex-wrap gap-2">
                                    {(
                                        [
                                            'fulfillment',
                                            'delivery',
                                            'courier',
                                        ] as const
                                    ).map((track) => (
                                        <span
                                            key={track}
                                            className="flex items-center gap-1 text-sm"
                                        >
                                            <span className="text-muted-foreground">
                                                {t(
                                                    `orders.delivery.tracks.${track}`,
                                                )}
                                                :
                                            </span>
                                            <StatusPill
                                                tone={order.tracks![track].tone}
                                                label={
                                                    order.tracks![track].label
                                                }
                                            />
                                        </span>
                                    ))}
                                </div>
                            )}
                            {(order.shipments ?? []).length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('orders.delivery.none')}
                                </p>
                            ) : (
                                <div className="space-y-4">
                                    {(order.shipments ?? []).map((shipment) => (
                                        <div
                                            key={shipment.reference}
                                            className="space-y-2 rounded-lg border p-3 text-sm"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <span className="font-medium">
                                                    {t(
                                                        'orders.delivery.consignment',
                                                        {
                                                            reference:
                                                                shipment.reference,
                                                        },
                                                    )}
                                                </span>
                                                <StatusPill
                                                    tone={shipment.status_tone}
                                                    label={
                                                        shipment.status_label
                                                    }
                                                />
                                            </div>
                                            <dl className="grid gap-2 sm:grid-cols-2">
                                                <div>
                                                    <dt className="text-muted-foreground text-xs">
                                                        {t(
                                                            'orders.delivery.courier',
                                                        )}
                                                    </dt>
                                                    <dd>{shipment.courier}</dd>
                                                </div>
                                                <div>
                                                    <dt className="text-muted-foreground text-xs">
                                                        {t(
                                                            'orders.delivery.tracking_number',
                                                        )}
                                                    </dt>
                                                    <dd className="font-mono">
                                                        {shipment.tracking_number ??
                                                            '—'}
                                                    </dd>
                                                </div>
                                            </dl>
                                            <div>
                                                <p className="text-muted-foreground text-xs">
                                                    {t(
                                                        'orders.delivery.events',
                                                    )}
                                                </p>
                                                {shipment.events.length ===
                                                0 ? (
                                                    <p className="text-muted-foreground text-xs">
                                                        {t(
                                                            'orders.delivery.no_events',
                                                        )}
                                                    </p>
                                                ) : (
                                                    <ol className="mt-1 space-y-1">
                                                        {shipment.events.map(
                                                            (event, index) => (
                                                                <li
                                                                    key={`${event.code}-${index}`}
                                                                    className="text-xs"
                                                                >
                                                                    <span className="font-medium">
                                                                        {
                                                                            event.code
                                                                        }
                                                                    </span>
                                                                    {event.description &&
                                                                        ` · ${event.description}`}
                                                                    <span className="text-muted-foreground">
                                                                        {' '}
                                                                        ·{' '}
                                                                        {when(
                                                                            event.at,
                                                                        )}
                                                                    </span>
                                                                </li>
                                                            ),
                                                        )}
                                                    </ol>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </SectionCard>

                        {history && (
                            <SectionCard
                                title={t('orders.timeline.title')}
                                description={t('orders.timeline.description')}
                                className="max-lg:order-last"
                            >
                                <OrderTimeline entries={history} />
                            </SectionCard>
                        )}

                        <WebsiteOrderReturns
                            websiteId={website.id}
                            orderId={order.id}
                            returnable={returnable}
                            returns={returns}
                            reasons={reasons}
                            canRequest={can.request_return}
                        />
                    </div>

                    <aside className="min-w-0 max-lg:contents lg:space-y-6">
                        <OrderCustomerCard
                            customer={customer_card}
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

                        <SectionCard
                            title={t('orders.admin.sections.overview')}
                        >
                            <dl className="space-y-3 text-sm">
                                <OverviewRow
                                    label={t('orders.admin.fields.placed_at')}
                                >
                                    {when(order.placed_at)}
                                </OverviewRow>
                                <OverviewRow
                                    label={t('orders.admin.fields.website')}
                                >
                                    {website.name}
                                </OverviewRow>
                                {order.storefront_reference && (
                                    <OverviewRow
                                        label={t(
                                            'orders.admin.quick_view.shop_reference',
                                        )}
                                    >
                                        <span className="font-mono text-xs">
                                            {order.storefront_reference}
                                        </span>
                                    </OverviewRow>
                                )}
                                <OverviewRow
                                    label={t('website.orders.payment')}
                                >
                                    {t(
                                        `website.orders.payment_methods.${order.payment_method}`,
                                    )}
                                    {order.payment_state &&
                                        ` · ${t(`website.orders.payment_states.${order.payment_state}`)}`}
                                </OverviewRow>
                                <OverviewRow
                                    label={t('website.orders.totals.total')}
                                >
                                    <MoneyAmount amount={order.totals.total} />
                                </OverviewRow>
                            </dl>
                        </SectionCard>

                        {order.confirmation && (
                            <SectionCard
                                title={t('website.orders.confirmation.title')}
                                description={t(
                                    'website.orders.confirmation.hint',
                                )}
                            >
                                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                    <div>
                                        <dt className="text-muted-foreground text-xs">
                                            {t(
                                                'website.orders.confirmation.state',
                                            )}
                                        </dt>
                                        <dd>
                                            <StatusPill
                                                tone={
                                                    order.confirmation.state ===
                                                    'confirmed'
                                                        ? 'success'
                                                        : order.confirmation
                                                                .state ===
                                                            'cancelled'
                                                          ? 'danger'
                                                          : 'warning'
                                                }
                                                label={t(
                                                    `website.orders.confirmation.states.${order.confirmation.state}`,
                                                )}
                                            />
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-muted-foreground text-xs">
                                            {t(
                                                'website.orders.confirmation.expires',
                                            )}
                                        </dt>
                                        <dd>
                                            {order.confirmation.expires_at
                                                ? when(
                                                      order.confirmation
                                                          .expires_at,
                                                  )
                                                : '—'}
                                        </dd>
                                    </div>
                                    <div className="sm:col-span-2">
                                        <dt className="text-muted-foreground text-xs">
                                            {t(
                                                'website.orders.confirmation.code',
                                            )}
                                        </dt>
                                        <dd>
                                            {order.confirmation.state !==
                                            'pending'
                                                ? '—'
                                                : order.confirmation
                                                        .code_outstanding
                                                  ? t(
                                                        'website.orders.confirmation.code_sent',
                                                    )
                                                  : t(
                                                        'website.orders.confirmation.code_none',
                                                    )}
                                        </dd>
                                    </div>
                                </dl>
                            </SectionCard>
                        )}

                        {can.cancel && (
                            <SectionCard
                                title={t('website.orders.cancel_title')}
                                description={t('website.orders.cancel_hint')}
                            >
                                {confirming ? (
                                    <Form
                                        {...WebsiteOrderController.cancel.form([
                                            website.id,
                                            order.id,
                                        ])}
                                        options={{ preserveScroll: true }}
                                        className="flex flex-wrap items-center gap-2"
                                    >
                                        {({ processing, errors }) => (
                                            <>
                                                <Button
                                                    type="submit"
                                                    size="sm"
                                                    variant="destructive"
                                                    disabled={processing}
                                                >
                                                    {processing && <Spinner />}
                                                    {t(
                                                        'website.orders.cancel_confirm',
                                                    )}
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setConfirming(false)
                                                    }
                                                >
                                                    {t('website.orders.keep')}
                                                </Button>
                                                <InputError
                                                    message={errors.order}
                                                />
                                            </>
                                        )}
                                    </Form>
                                ) : (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => setConfirming(true)}
                                    >
                                        {t('website.orders.cancel')}
                                    </Button>
                                )}
                            </SectionCard>
                        )}
                    </aside>
                </div>
            </WebsiteWorkspace>
        </>
    );
}

WebsiteOrder.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};

function OverviewRow({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex items-start justify-between gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right">{children}</dd>
        </div>
    );
}
