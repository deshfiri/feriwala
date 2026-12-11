import { Link, router } from '@inertiajs/react';
import { ExternalLink, FileText, ImageOff, Pencil, Tag } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import Textarea from '@/components/forms/textarea';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import OrderCustomerCard from '@/components/order-customer-card';
import type { OrderCustomerDetails } from '@/components/order-customer-card';
import {
    ShippingLabelSizePicker,
    StaffShippingLabelPanel,
    useShippingLabelSize,
} from '@/components/shipping-label';
import type { StaffShippingLabel } from '@/components/shipping-label';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import { xsrfToken } from '@/lib/xsrf';
import AllocationPanel from '@/pages/admin/orders/allocation-panel';
import type { AllocationLine } from '@/pages/admin/orders/allocation-panel';
import AmendOrderDialog from '@/pages/admin/orders/amend-order-dialog';
import CustomerContactLog from '@/pages/admin/orders/customer-contact-log';
import type { CustomerContactLogData } from '@/pages/admin/orders/customer-contact-log';
import type { OrderRevisionPanel } from '@/pages/admin/orders/editable-order-details';
import OrderFraudCheck from '@/pages/admin/orders/order-fraud-check';
import OrderActions from '@/pages/admin/orders/order-actions';
import type { OrderActionUrls } from '@/pages/admin/orders/order-actions';
import { usePrintLabels } from '@/pages/admin/orders/print-labels';
import StoreOrderStepsPanel from '@/pages/admin/orders/store-order-steps';
import type { StoreOrderSteps } from '@/pages/admin/orders/store-order-steps';
import { quickView } from '@/routes/admin/orders';
import { print as printInvoices } from '@/routes/admin/orders/invoices';
import CourierLogo from '@/components/courier/courier-logo';

type Note = { id: string; body: string; author: string; at: string };

export type OrderQuickViewData = {
    order: {
        id: string;
        reference: string;
        source: string;
        status: string;
        status_tone: StatusTone;
        /** The one status everybody sees (D50). */
        stage: string;
        stage_tone: StatusTone;
        account: string;
        website: string | null;
        storefront_reference: string | null;
        placed_at: string;
        hold_reason: string | null;
        cancellation_reason: string | null;
        customer_note: string | null;
        customer_details: OrderCustomerDetails;
        totals: {
            subtotal: Money;
            discount: Money | null;
            delivery: Money;
            delivery_area: string | null;
            tax: Money | null;
            cod_fee: Money | null;
            total: Money;
        };
        lines: {
            id: string;
            name: string;
            sku: string;
            variant: string | null;
            quantity: number;
            unit_price: Money;
            total: Money;
            image_url: string | null;
            /** The sources holding this line, redacted as on the order's own page (D25). */
            allocations: {
                id: string;
                source_type_label: string;
                source_label: string | null;
                quantity: number;
            }[];
            remaining_quantity: number;
            can_allocate: boolean;
        }[];
        payment: {
            reference: string;
            status: string | null;
            method: string | null;
            gateway: string | null;
            completed_at: string | null;
        } | null;
        invoice: { number: string } | null;
        shipments: {
            id: string;
            reference: string;
            provider: string;
            provider_logo: string | null;
            status: string;
            status_label: string;
            status_tone: StatusTone;
            tracking_number: string | null;
            consignment_id: string | null;
            label: StaffShippingLabel | null;
        }[];
        history: {
            previous_status: string | null;
            new_status: string;
            at: string;
            source: string;
            actor: string | null;
            reason: string | null;
            internal_note: string | null;
        }[];
        notes: Note[];
    };
    can: {
        manage_shipments: boolean;
        print_labels?: boolean;
        add_note: boolean;
    };
    urls: { show: string; notes: string; customer_history: string | null };
    /** Hold, release, cancel, undo a cancellation: where each posts, or null (D50). */
    order_actions?: OrderActionUrls;
    store_order: StoreOrderSteps | null;
    order_steps: StoreOrderSteps | null;
    revision: OrderRevisionPanel | null;
    /** Calls and messages with the customer (D59). */
    customer_contacts?: CustomerContactLogData;
};

type Props = {
    /** The order to show, by public id; null when the drawer is closed. */
    orderId: string | null;
    onClose: () => void;
};

/**
 * One order, opened beside the list rather than instead of it.
 *
 * Everything is read from the order's quick-view endpoint each time it opens.
 * What can be done here is done through the same panels the order's own page
 * uses — the next named step (D34, D48) and the Order Details editor (D38) —
 * so a correction made here is the same revision, with the same reason and the
 * same checks. Those panels return to the list, whose URL keeps this drawer
 * open, so the list and the drawer both show the order as it now is.
 */
export default function OrderQuickView({ orderId, onClose }: Props) {
    const { t } = useTranslation();
    const [data, setData] = useState<OrderQuickViewData | null>(null);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    // A quiet re-read after a step taken here: the drawer keeps what it shows meanwhile.
    const [refresh, setRefresh] = useState(0);

    useEffect(() => {
        if (orderId === null) {
            return;
        }

        const controller = new AbortController();

        const quiet = refresh > 0;

        const load = async () => {
            if (!quiet) {
                setData(null);
            }

            setFailed(false);

            try {
                const response = await fetch(quickView.url(orderId), {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });

                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                setData((await response.json()) as OrderQuickViewData);
            } catch {
                if (!controller.signal.aborted && !quiet) {
                    setFailed(true);
                }
            }
        };

        void load();

        return () => controller.abort();
    }, [orderId, attempt, refresh]);

    // Whatever is done from inside the drawer (a step, a booking, an edit)
    // goes through Inertia; once it lands, read the order again so its
    // status, steps and courier are what they now are.
    useEffect(() => {
        if (orderId === null) {
            return;
        }

        return router.on('success', () => setRefresh((n) => n + 1));
    }, [orderId]);

    // A different order starts afresh, with the loading state.
    useEffect(() => {
        setRefresh(0);
    }, [orderId]);

    return (
        <Sheet
            open={orderId !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <SheetContent
                side="right"
                className="w-full gap-0 sm:max-w-2xl"
                data-test="order-quick-view"
            >
                <SheetHeader className="border-b">
                    <SheetTitle className="flex flex-wrap items-center gap-2">
                        <span className="font-mono">
                            {data
                                ? t('orders.admin.quick_view.title', {
                                      reference: data.order.reference,
                                  })
                                : '—'}
                        </span>
                        {data && (
                            <StatusPill
                                tone={data.order.stage_tone}
                                label={t(`orders.stages.${data.order.stage}`)}
                            />
                        )}
                    </SheetTitle>
                    <SheetDescription>
                        {data
                            ? [
                                  data.order.account,
                                  t(
                                      `orders.admin.sources.${data.order.source}`,
                                  ),
                                  data.order.website,
                              ]
                                  .filter(Boolean)
                                  .join(' · ')
                            : failed
                              ? '—'
                              : t('orders.admin.quick_view.loading')}
                    </SheetDescription>
                </SheetHeader>

                <div
                    className="min-h-0 flex-1 overflow-y-auto"
                    aria-live="polite"
                    aria-busy={!data && !failed}
                >
                    {!data && !failed && (
                        <div className="flex justify-center p-10">
                            <Spinner />
                        </div>
                    )}
                    {failed && (
                        <div className="space-y-3 p-4">
                            <Notice
                                tone="danger"
                                title={t('orders.admin.quick_view.failed')}
                            />
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setAttempt((n) => n + 1)}
                            >
                                {t('orders.admin.quick_view.retry')}
                            </Button>
                        </div>
                    )}
                    {data && <Body data={data} />}
                </div>
            </SheetContent>
        </Sheet>
    );
}

function Section({
    title,
    actions,
    children,
}: {
    title: string;
    actions?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="bg-card space-y-3 rounded-xl border p-4 shadow-xs">
            <div className="flex min-h-8 items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">{title}</h3>
                {actions}
            </div>
            {children}
        </section>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd className="mt-0.5 text-sm font-medium break-words">
                {children}
            </dd>
        </div>
    );
}

/**
 * Print the parcel's label, beside the invoice, at the size this browser last
 * used. Always offered: a booked parcel's missing label is issued on the
 * click, and an order with no booked parcel says so instead.
 */
function PrintLabel({ orderId }: { orderId: string }) {
    const { t } = useTranslation();
    const [size, setSize] = useShippingLabelSize();
    const { print, preparing } = usePrintLabels();
    const [problem, setProblem] = useState<string | null>(null);

    const click = async () => {
        setProblem(null);
        const outcome = await print([orderId], size);

        if (outcome.blocked) {
            setProblem(t('orders.admin.bulk.popup_blocked'));
        } else if (outcome.failed) {
            setProblem(t('orders.admin.quick_view.failed'));
        } else if (!outcome.printed) {
            setProblem(
                outcome.refused[0]?.reason ??
                    t('orders.admin.bulk.labels_none'),
            );
        }
    };

    return (
        <div className="flex flex-col gap-1">
            <div className="flex items-center gap-1">
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => void click()}
                    disabled={preparing}
                    data-test="quick-view-print-label"
                >
                    {preparing ? (
                        <Spinner />
                    ) : (
                        <Tag className="size-4" aria-hidden="true" />
                    )}
                    {t('orders.admin.quick_view.print_label')}
                </Button>
                <ShippingLabelSizePicker size={size} onChange={setSize} />
            </div>
            {problem && (
                <p
                    className="text-destructive text-xs"
                    role="alert"
                    data-test="quick-view-label-problem"
                >
                    {problem}
                </p>
            )}
        </div>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-3 text-sm">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="min-w-0 text-end">{children}</dd>
        </div>
    );
}

function Body({ data }: { data: OrderQuickViewData }) {
    const { t, locale } = useTranslation();
    const [amending, setAmending] = useState(false);
    const [allocating, setAllocating] = useState<AllocationLine | null>(null);
    const { order, revision } = data;
    const steps = data.store_order ?? data.order_steps;
    const at = (value: string) => new Date(value).toLocaleString(locale);

    // The same rules as the order's own page (D38).
    const mayRevise =
        revision !== null &&
        (revision.can.edit_customer || revision.can.edit_address);
    const mayAmend =
        revision !== null &&
        revision.blocker === null &&
        (mayRevise ||
            revision.can.revise_items === true ||
            revision.can.revise_financials === true);

    const latest = order.shipments[0] ?? null;

    return (
        <div className="bg-muted/30 space-y-3 p-3 sm:p-4">
            <dl
                className="bg-card grid grid-cols-2 gap-x-4 gap-y-3 rounded-xl border p-4 shadow-xs sm:grid-cols-4"
                data-test="quick-view-summary"
            >
                <Fact label={t('orders.admin.quick_view.placed')}>
                    {at(order.placed_at)}
                </Fact>
                <Fact label={t('orders.admin.quick_view.total')}>
                    <span className="font-semibold">
                        <MoneyAmount amount={order.totals.total} />
                    </span>
                </Fact>
                <Fact label={t('orders.admin.quick_view.payment')}>
                    {order.payment?.status
                        ? t(
                              `orders.admin.payment_statuses.${order.payment.status}`,
                          )
                        : '—'}
                    {order.payment?.method && (
                        <span className="text-muted-foreground block text-xs">
                            {t(
                                `orders.admin.payment_methods.${order.payment.method}`,
                            )}
                        </span>
                    )}
                </Fact>
                <Fact label={t('orders.admin.quick_view.courier')}>
                    {latest ? (
                        <CourierLogo
                            name={latest.provider}
                            logo={latest.provider_logo}
                        />
                    ) : (
                        '—'
                    )}
                    {latest?.tracking_number && (
                        <span className="text-muted-foreground block font-mono text-xs">
                            {latest.tracking_number}
                        </span>
                    )}
                </Fact>
                {order.storefront_reference && (
                    <Fact label={t('orders.admin.quick_view.shop_reference')}>
                        <span className="font-mono">
                            {order.storefront_reference}
                        </span>
                    </Fact>
                )}
            </dl>

            <div
                className="flex flex-wrap items-center gap-2"
                data-test="quick-view-actions"
            >
                <Button asChild size="sm" variant="outline">
                    <a
                        href={printInvoices.url({
                            query: {
                                orders: [order.id],
                                size: 'letter',
                                autoprint: 1,
                            },
                        })}
                        target="_blank"
                        rel="noopener noreferrer"
                        data-test="quick-view-print-invoice"
                    >
                        <FileText className="size-4" aria-hidden="true" />
                        {t('orders.admin.quick_view.print_invoice')}
                    </a>
                </Button>
                {data.can.print_labels !== false && (
                    <PrintLabel orderId={order.id} />
                )}
                <Button asChild size="sm" variant="ghost" className="ms-auto">
                    <Link href={data.urls.show}>
                        <ExternalLink className="size-4" aria-hidden="true" />
                        {t('orders.admin.quick_view.open_page')}
                    </Link>
                </Button>
            </div>

            {data.order_actions && <OrderActions urls={data.order_actions} />}

            {order.hold_reason && (
                <div>
                    <Notice
                        tone="warning"
                        title={t('orders.admin.sections.hold')}
                    >
                        {order.hold_reason}
                    </Notice>
                </div>
            )}
            {order.cancellation_reason && (
                <div>
                    <Notice
                        tone="danger"
                        title={t('orders.admin.sections.cancellation')}
                    >
                        {order.cancellation_reason}
                    </Notice>
                </div>
            )}

            {steps && (
                <Section title={t('orders.admin.quick_view.status')}>
                    {/* No orderId: the invoice prints from the actions at the top. */}
                    <StoreOrderStepsPanel
                        steps={steps}
                        label={
                            order.shipments.find(
                                (shipment) =>
                                    shipment.status !== 'cancelled' &&
                                    shipment.label !== null,
                            )?.label ?? null
                        }
                    />
                </Section>
            )}

            <div className="space-y-3">
                {mayRevise && revision?.blocker_message && (
                    <Notice tone="info">{revision.blocker_message}</Notice>
                )}
                <OrderCustomerCard
                    customer={order.customer_details}
                    actions={
                        mayAmend && mayRevise && revision?.amend ? (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() => setAmending(true)}
                            >
                                <Pencil className="size-4" aria-hidden="true" />
                                {t('orders.admin.quick_view.edit_details')}
                            </Button>
                        ) : undefined
                    }
                />
                {order.customer_note && (
                    <Notice
                        tone="info"
                        title={t('orders.admin.quick_view.customer_note')}
                    >
                        {order.customer_note}
                    </Notice>
                )}
            </div>

            {data.urls.customer_history && (
                <div className="bg-card overflow-hidden rounded-xl border shadow-xs">
                    <OrderFraudCheck url={data.urls.customer_history} />
                </div>
            )}

            {/* One way into the order editor: the button on the customer card above. */}
            <Section title={t('orders.admin.quick_view.items')}>
                <ul className="space-y-3">
                    {order.lines.map((line) => (
                        <li key={line.id} className="flex gap-3">
                            <div className="bg-muted flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-md border">
                                {line.image_url ? (
                                    <img
                                        src={line.image_url}
                                        alt=""
                                        loading="lazy"
                                        className="size-full object-cover"
                                    />
                                ) : (
                                    <ImageOff
                                        className="text-muted-foreground size-4"
                                        aria-hidden="true"
                                    />
                                )}
                            </div>
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-sm font-medium">
                                    {line.name}
                                </div>
                                <div className="text-muted-foreground truncate font-mono text-xs">
                                    {line.sku}
                                    {line.variant ? ` · ${line.variant}` : ''}
                                </div>
                                <div className="text-muted-foreground flex items-center gap-1 text-xs">
                                    {t('orders.admin.quick_view.quantity', {
                                        quantity: String(line.quantity),
                                    })}
                                    <span aria-hidden="true">×</span>
                                    <MoneyAmount
                                        amount={line.unit_price}
                                        size="small"
                                    />
                                </div>
                                {line.allocations.map((allocation) => (
                                    <div
                                        key={allocation.id}
                                        className="mt-1 flex items-center justify-between gap-2 rounded-md border border-dashed px-2 py-1"
                                        data-test="line-source"
                                    >
                                        <span className="text-muted-foreground min-w-0 truncate text-xs">
                                            {t(
                                                'orders.admin.allocation.current',
                                            )}
                                            {': '}
                                            {allocation.source_label ??
                                                allocation.source_type_label}
                                            {' · '}
                                            {t(
                                                'orders.admin.quick_view.quantity',
                                                {
                                                    quantity: String(
                                                        allocation.quantity,
                                                    ),
                                                },
                                            )}
                                        </span>
                                        {line.can_allocate && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                className="h-7"
                                                onClick={() =>
                                                    setAllocating({
                                                        id: line.id,
                                                        name: line.name,
                                                        sku: line.sku,
                                                        replacingAllocationId:
                                                            allocation.id,
                                                        quantity:
                                                            allocation.quantity,
                                                    })
                                                }
                                            >
                                                {t(
                                                    'orders.admin.allocation.change_action',
                                                )}
                                            </Button>
                                        )}
                                    </div>
                                ))}
                            </div>
                            <div className="flex flex-col items-end gap-1.5">
                                <MoneyAmount amount={line.total} />
                                {line.can_allocate &&
                                    line.remaining_quantity > 0 && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            className="h-7"
                                            onClick={() =>
                                                setAllocating({
                                                    id: line.id,
                                                    name: line.name,
                                                    sku: line.sku,
                                                    quantity:
                                                        line.remaining_quantity,
                                                })
                                            }
                                            data-test="assign-source"
                                        >
                                            {line.allocations.length > 0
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

                <dl className="space-y-1.5 border-t pt-3">
                    <Row label={t('orders.admin.quick_view.subtotal')}>
                        <MoneyAmount amount={order.totals.subtotal} />
                    </Row>
                    {order.totals.discount && (
                        <Row label={t('orders.admin.quick_view.discount')}>
                            <MoneyAmount
                                amount={order.totals.discount}
                                direction="debit"
                            />
                        </Row>
                    )}
                    <Row
                        label={
                            order.totals.delivery_area
                                ? `${t('orders.admin.quick_view.delivery')} · ${order.totals.delivery_area}`
                                : t('orders.admin.quick_view.delivery')
                        }
                    >
                        <MoneyAmount amount={order.totals.delivery} />
                    </Row>
                    {order.totals.tax && (
                        <Row label={t('orders.admin.quick_view.tax')}>
                            <MoneyAmount amount={order.totals.tax} />
                        </Row>
                    )}
                    {order.totals.cod_fee && (
                        <Row label={t('orders.admin.quick_view.cod_fee')}>
                            <MoneyAmount amount={order.totals.cod_fee} />
                        </Row>
                    )}
                    <Row label={t('orders.admin.quick_view.total')}>
                        <span className="font-semibold">
                            <MoneyAmount amount={order.totals.total} />
                        </span>
                    </Row>
                </dl>
            </Section>

            <Section title={t('orders.admin.quick_view.payment')}>
                {order.payment ? (
                    <dl className="space-y-1.5">
                        {order.payment.status && (
                            <Row
                                label={t('orders.admin.fields.payment_status')}
                            >
                                {t(
                                    `orders.admin.payment_statuses.${order.payment.status}`,
                                )}
                            </Row>
                        )}
                        {order.payment.method && (
                            <Row
                                label={t('orders.admin.fields.payment_method')}
                            >
                                {t(
                                    `orders.admin.payment_methods.${order.payment.method}`,
                                )}
                            </Row>
                        )}
                        <Row label={t('orders.admin.fields.reference')}>
                            <span className="font-mono">
                                {order.payment.reference}
                            </span>
                        </Row>
                        {order.payment.gateway && (
                            <Row label={t('orders.admin.fields.gateway')}>
                                {order.payment.gateway}
                            </Row>
                        )}
                        {order.payment.completed_at && (
                            <Row label={t('orders.admin.fields.completed_at')}>
                                {at(order.payment.completed_at)}
                            </Row>
                        )}
                        {order.invoice && (
                            <Row label={t('orders.admin.fields.invoice')}>
                                <span className="font-mono">
                                    {order.invoice.number}
                                </span>
                            </Row>
                        )}
                    </dl>
                ) : (
                    <p className="text-muted-foreground text-sm">
                        {t('orders.admin.quick_view.no_payment')}
                    </p>
                )}
            </Section>

            {data.can.manage_shipments && (
                <Section title={t('orders.admin.quick_view.courier')}>
                    {order.shipments.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('orders.admin.quick_view.no_shipment')}
                        </p>
                    ) : (
                        <ul className="space-y-3">
                            {order.shipments.map((shipment) => (
                                <li
                                    key={shipment.id}
                                    className="space-y-2 rounded-md border p-3"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <CourierLogo
                                            name={shipment.provider}
                                            logo={shipment.provider_logo}
                                            className="text-sm font-medium"
                                        />
                                        <StatusPill
                                            tone={shipment.status_tone}
                                            label={shipment.status_label}
                                        />
                                    </div>
                                    <dl className="space-y-1">
                                        <Row
                                            label={t(
                                                'orders.admin.quick_view.tracking',
                                            )}
                                        >
                                            <span className="font-mono">
                                                {shipment.tracking_number ??
                                                    '—'}
                                            </span>
                                        </Row>
                                        {shipment.consignment_id && (
                                            <Row
                                                label={t(
                                                    'orders.admin.quick_view.consignment',
                                                )}
                                            >
                                                <span className="font-mono">
                                                    {shipment.consignment_id}
                                                </span>
                                            </Row>
                                        )}
                                    </dl>
                                    {shipment.label && (
                                        <StaffShippingLabelPanel
                                            label={shipment.label}
                                            compact
                                        />
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>
            )}

            {data.customer_contacts && (
                <Section title={t('orders.contacts.title')}>
                    <CustomerContactLog log={data.customer_contacts} />
                </Section>
            )}

            <OrderNotes
                notes={order.notes}
                url={data.urls.notes}
                canAdd={data.can.add_note}
            />

            <Section title={t('orders.admin.quick_view.activity')}>
                {order.history.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('orders.admin.quick_view.no_activity')}
                    </p>
                ) : (
                    <ol className="space-y-2">
                        {[...order.history].reverse().map((entry, position) => (
                            <li
                                key={`${entry.at}-${position}`}
                                className="border-s-2 ps-3 text-sm"
                            >
                                <div className="font-medium">
                                    {entry.previous_status
                                        ? `${t(`orders.statuses.${entry.previous_status}`)} → `
                                        : ''}
                                    {t(`orders.statuses.${entry.new_status}`)}
                                </div>
                                <div className="text-muted-foreground text-xs">
                                    {at(entry.at)} ·{' '}
                                    {entry.actor ??
                                        t('orders.admin.history.system')}
                                </div>
                                {entry.reason && (
                                    <div className="text-muted-foreground text-xs">
                                        {t('orders.admin.history.reason', {
                                            reason: entry.reason,
                                        })}
                                    </div>
                                )}
                                {entry.internal_note && (
                                    <div className="text-muted-foreground text-xs">
                                        {t('orders.admin.history.internal', {
                                            note: entry.internal_note,
                                        })}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ol>
                )}
            </Section>

            {/* Confirming a source returns to the list, which reopens this drawer. */}
            <AllocationPanel
                open={allocating !== null}
                onOpenChange={(next) => {
                    if (!next) setAllocating(null);
                }}
                orderId={order.id}
                line={allocating}
            />

            {mayAmend && revision?.amend && (
                <AmendOrderDialog
                    orderId={order.id}
                    revision={revision}
                    amend={revision.amend}
                    open={amending}
                    onOpenChange={setAmending}
                />
            )}
        </div>
    );
}

function OrderNotes({
    notes: initial,
    url,
    canAdd,
}: {
    notes: Note[];
    url: string;
    canAdd: boolean;
}) {
    const { t, locale } = useTranslation();
    const [notes, setNotes] = useState(initial);
    const [body, setBody] = useState('');
    const [saving, setSaving] = useState(false);
    const [failed, setFailed] = useState(false);

    const submit = async (event: FormEvent) => {
        event.preventDefault();

        // One note at a time: a second click while saving adds nothing.
        if (saving || body.trim() === '') {
            return;
        }

        setSaving(true);
        setFailed(false);

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ body: body.trim() }),
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const answer = (await response.json()) as { note: Note };

            setNotes((current) => [answer.note, ...current]);
            setBody('');
        } catch {
            setFailed(true);
        } finally {
            setSaving(false);
        }
    };

    return (
        <Section title={t('orders.admin.notes.title')}>
            <p className="text-muted-foreground text-xs">
                {t('orders.admin.notes.help')}
            </p>
            {canAdd && (
                <form onSubmit={submit} className="space-y-2">
                    <Textarea
                        value={body}
                        onChange={(event) => setBody(event.target.value)}
                        placeholder={t('orders.admin.notes.placeholder')}
                        aria-label={t('orders.admin.notes.placeholder')}
                        maxLength={2000}
                        rows={3}
                    />
                    {failed && (
                        <Notice tone="danger">
                            {t('orders.admin.notes.failed')}
                        </Notice>
                    )}
                    <Button
                        type="submit"
                        size="sm"
                        disabled={saving || body.trim() === ''}
                    >
                        {saving
                            ? t('orders.admin.notes.adding')
                            : t('orders.admin.notes.add')}
                    </Button>
                </form>
            )}
            {notes.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('orders.admin.notes.empty')}
                </p>
            ) : (
                <ul className="space-y-2">
                    {notes.map((note) => (
                        <li key={note.id} className="rounded-md border p-3">
                            <p className="text-sm whitespace-pre-wrap">
                                {note.body}
                            </p>
                            <p className="text-muted-foreground mt-1 text-xs">
                                {note.author} ·{' '}
                                {new Date(note.at).toLocaleString(locale)}
                            </p>
                        </li>
                    ))}
                </ul>
            )}
        </Section>
    );
}
