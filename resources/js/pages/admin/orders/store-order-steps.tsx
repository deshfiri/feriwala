import { Link, router, useForm } from '@inertiajs/react';
import { FileText, Lock, PackageOpen, Printer, Truck } from 'lucide-react';
import { useState } from 'react';
import CourierLogo from '@/components/courier/courier-logo';
import InputError from '@/components/input-error';
import SectionCard from '@/components/section-card';
import {
    ShippingLabelSizePicker,
    shippingLabelUrl,
    useShippingLabelSize,
    type StaffShippingLabel,
} from '@/components/shipping-label';
import {
    StaffCourierPanel,
    type StaffCourierData,
} from '@/components/store-order-courier';
import StoreOrderTimeline from '@/components/store-order-timeline';
import type { StoreOrderTimelineData } from '@/components/store-order-timeline';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { index as courierSettings } from '@/routes/admin/courier';
import { print as printInvoices } from '@/routes/admin/orders/invoices';

/** A storefront order's steps, as the admin order page receives them (D34). */
export type StoreOrderSteps = {
    timeline: StoreOrderTimelineData & {
        /** The server's own word on the parcel: may it be booked now, has it a label (D50). */
        booking?: { may_book: boolean; has_label: boolean };
    };
    /** The courier booking panel; null when courier booking does not apply. */
    courier: StaffCourierData | null;
    urls: {
        /** `__action__` is replaced by the next action's key. */
        advance: string;
        cancel: string;
    };
    can: { advance: boolean; cancel: boolean };
};

/**
 * A storefront order's progress and its one next step, on the order's own page
 * and in its quick view. The button is named after the step the order moves to.
 *
 *  - Confirmed → "Move to Processing": asks to book the courier, books it (the
 *    label is made with the booking), then moves the order to Processing.
 *  - Processing, Packed and on: the label and the invoice to print; in
 *    Processing, pack, then "Move to Packed" (locked until the label exists).
 *  - Every later step: "Move to <step>".
 *
 * The server checks every move again and refuses one that may not happen.
 */
export default function StoreOrderStepsPanel({
    steps,
    label = null,
    orderId,
    printLabel = true,
}: {
    steps: StoreOrderSteps;
    /** The parcel's current label, when the page has it. */
    label?: StaffShippingLabel | null;
    /** The order's public id, for printing its invoice. */
    orderId?: string;
    /** Offer the label to print here; false where the page prints it elsewhere (the quick view). */
    printLabel?: boolean;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const form = useForm({ note: '' });
    const [booking, setBooking] = useState(false);
    const [bookingError, setBookingError] = useState<string | null>(null);
    const next = steps.timeline.next_action;
    const courier = steps.courier;

    // The step the order moves to: the one right after where it is now. A step
    // before it that was never recorded (an order that arrived confirmed) is
    // not where it goes.
    const current = steps.timeline.steps.findIndex(
        (step) => step.state === 'current',
    );
    const target = steps.timeline.steps
        .slice(current + 1)
        .find((step) => step.state === 'upcoming');

    const labelReady =
        label !== null &&
        (label.status === 'ready' || label.status === 'corrected');
    const hasLabel = steps.timeline.booking?.has_label ?? labelReady;
    const booked = courier?.shipment != null;

    const intoProcessing = next?.key === 'start_processing';
    const inProcessing = next?.key === 'mark_packed';
    // Moving into Processing books the courier first, when the order has one to book.
    const mustBook = intoProcessing && courier !== null && !booked;
    const cannotBook =
        mustBook &&
        (!courier.enabled ||
            courier.warehouse_problem != null ||
            !courier.can.book);
    // Packing and dispatch wait on the label.
    const waitsForLabel =
        (inProcessing || next?.key === 'dispatch') &&
        courier !== null &&
        !hasLabel;
    // Says both things it does when moving on books the courier too.
    const buttonLabel = target
        ? t(
              mustBook
                  ? 'store_orders.book_and_move_to'
                  : 'store_orders.move_to',
              { step: target.label },
          )
        : (next?.label ?? '');
    // An order that reached Processing or Packed before moving into
    // Processing booked the courier: it is booked here, staying where it is.
    const needsBooking = waitsForLabel && courier !== null && !booked;
    const cannotBookNow =
        needsBooking &&
        (!courier.enabled ||
            courier.warehouse_problem != null ||
            !courier.can.book);
    const busy = form.processing || booking;
    const disabled = busy || cannotBook || waitsForLabel;

    const advance = () => {
        if (next) {
            form.post(steps.urls.advance.replace('__action__', next.key), {
                preserveScroll: true,
            });
        }
    };

    const move = async () => {
        if (!next || disabled) {
            return;
        }

        if (!mustBook || !courier) {
            advance();

            return;
        }

        const name = courier.courier?.name ?? '';
        const yes = await confirm({
            title: t('store_orders.book_and_move.title', { courier: name }),
            description: t('store_orders.book_and_move.description', {
                courier: name,
                step: target?.label ?? '',
            }),
            confirmLabel: t('store_orders.book_and_move.confirm', {
                courier: name,
            }),
        });

        if (!yes) {
            return;
        }

        setBookingError(null);
        router.post(
            courier.urls.book,
            {},
            {
                preserveScroll: true,
                onStart: () => setBooking(true),
                onFinish: () => setBooking(false),
                onError: (errors) =>
                    setBookingError(
                        (errors as Record<string, string>).courier ??
                            (errors as Record<string, string>).steadfast ??
                            null,
                    ),
                // Booked: now the step itself. The server refuses it if the
                // booking did not stick, and says why.
                onSuccess: () => advance(),
            },
        );
    };

    const bookNow = async () => {
        if (!courier || busy || cannotBookNow) {
            return;
        }

        const name = courier.courier?.name ?? '';
        const yes = await confirm({
            title: t('store_orders.book_now_confirm.title', { courier: name }),
            description: t('store_orders.book_now_confirm.description', {
                courier: name,
            }),
            confirmLabel: t('store_orders.book_now_confirm.confirm', {
                courier: name,
            }),
        });

        if (!yes) {
            return;
        }

        setBookingError(null);
        router.post(
            courier.urls.book,
            {},
            {
                preserveScroll: true,
                onStart: () => setBooking(true),
                onFinish: () => setBooking(false),
                onError: (errors) =>
                    setBookingError(
                        (errors as Record<string, string>).courier ??
                            (errors as Record<string, string>).steadfast ??
                            null,
                    ),
            },
        );
    };

    return (
        <>
            <SectionCard title={t('store_orders.timeline')}>
                <StoreOrderTimeline timeline={steps.timeline} />

                {/* From Processing on (booked): the label and the invoice, ready to print. */}
                {(inProcessing || booked) &&
                    (printLabel || orderId || inProcessing) && (
                        <div className="border-border mt-4 border-t pt-4">
                            <ProcessingTools
                                label={label}
                                ready={labelReady}
                                orderId={orderId}
                                packHint={inProcessing}
                                printLabel={printLabel}
                            />
                        </div>
                    )}

                {steps.can.advance && next && (
                    <div className="border-border mt-4 space-y-3 border-t pt-4">
                        {(mustBook || needsBooking) && courier && (
                            <BookingNote
                                courier={courier}
                                lead={
                                    needsBooking
                                        ? t('store_orders.books_now_with')
                                        : undefined
                                }
                            />
                        )}

                        {needsBooking && courier ? (
                            <div className="space-y-1.5">
                                <Button
                                    type="button"
                                    onClick={() => void bookNow()}
                                    disabled={busy || cannotBookNow}
                                    data-test="book-now"
                                >
                                    {busy ? (
                                        <Spinner />
                                    ) : cannotBookNow ? (
                                        <Lock
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    ) : (
                                        <Truck
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    {t('store_orders.book_now', {
                                        courier: courier.courier?.name ?? '',
                                    })}
                                </Button>
                                <p className="text-muted-foreground text-xs">
                                    {t('store_orders.book_now_hint', {
                                        step: target?.label ?? next.label,
                                    })}
                                </p>
                                <InputError
                                    message={bookingError ?? undefined}
                                />
                            </div>
                        ) : (
                            <div className="space-y-1.5">
                                <Button
                                    type="button"
                                    onClick={() => void move()}
                                    disabled={disabled}
                                    data-test="next-action"
                                >
                                    {busy && <Spinner />}
                                    {!busy && (cannotBook || waitsForLabel) && (
                                        <Lock
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    {!busy && mustBook && !cannotBook && (
                                        <PackageOpen
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    {buttonLabel}
                                </Button>
                                {waitsForLabel && (
                                    <p className="text-muted-foreground text-xs">
                                        {t('store_orders.waits_for_label', {
                                            step: target?.label ?? next.label,
                                        })}
                                    </p>
                                )}
                                <InputError
                                    message={bookingError ?? undefined}
                                />
                                <InputError
                                    message={
                                        (form.errors as Record<string, string>)
                                            .action
                                    }
                                />
                            </div>
                        )}
                    </div>
                )}
            </SectionCard>

            {courier && (courier.shipment || courier.booking) && (
                <StaffCourierPanel courier={courier} />
            )}
        </>
    );
}

/**
 * Who the parcel will be booked with on the way into Processing, or what is
 * in the way of booking it.
 */
function BookingNote({
    courier,
    lead,
}: {
    courier: StaffCourierData;
    lead?: string;
}) {
    const { t } = useTranslation();

    if (courier.warehouse_problem) {
        return (
            <p className="text-warning text-sm" role="status">
                {courier.warehouse_problem}
            </p>
        );
    }

    if (!courier.enabled) {
        return (
            <p className="text-muted-foreground text-sm">
                {t('store_orders.no_courier')}{' '}
                <Link
                    href={courierSettings()}
                    className="text-primary font-medium underline-offset-4 hover:underline"
                >
                    {t('store_orders.courier_settings')}
                </Link>
            </p>
        );
    }

    return (
        <div className="text-muted-foreground flex flex-wrap items-center gap-2 text-sm">
            <span>{lead ?? t('store_orders.books_with')}</span>
            {courier.courier && (
                <CourierLogo
                    name={courier.courier.name}
                    logo={courier.courier.logo}
                />
            )}
            {courier.booking && courier.booking.status !== 'booked' && (
                <span className="text-foreground">
                    · {courier.booking.status_label}
                    {courier.booking.message
                        ? ` — ${courier.booking.message}`
                        : ''}
                </span>
            )}
        </div>
    );
}

/** From Processing on: print the label and the invoice. */
function ProcessingTools({
    label,
    ready,
    orderId,
    packHint,
    printLabel,
}: {
    label: StaffShippingLabel | null;
    ready: boolean;
    orderId?: string;
    /** In Processing: say to pack before moving on. */
    packHint: boolean;
    printLabel: boolean;
}) {
    const { t } = useTranslation();
    const [size, setSize] = useShippingLabelSize();

    return (
        <div className="space-y-2" data-test="processing-tools">
            <div className="flex flex-wrap items-center gap-2 empty:hidden">
                {!printLabel ? null : label && ready && label.can.print ? (
                    <>
                        <Button asChild size="sm" variant="outline">
                            <a
                                href={shippingLabelUrl(label.print_url, size)}
                                target="_blank"
                                rel="noopener noreferrer"
                                data-test="processing-print-label"
                            >
                                <Printer
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {t('store_orders.print_label')}
                            </a>
                        </Button>
                        <ShippingLabelSizePicker
                            size={size}
                            onChange={setSize}
                        />
                    </>
                ) : (
                    <span className="text-muted-foreground text-sm">
                        {label?.message ?? t('store_orders.label_making')}
                    </span>
                )}
                {orderId && (
                    <Button asChild size="sm" variant="outline">
                        <a
                            href={printInvoices.url({
                                query: {
                                    orders: [orderId],
                                    size: 'letter',
                                    autoprint: 1,
                                },
                            })}
                            target="_blank"
                            rel="noopener noreferrer"
                            data-test="processing-print-invoice"
                        >
                            <FileText className="size-4" aria-hidden="true" />
                            {t('store_orders.print_invoice')}
                        </a>
                    </Button>
                )}
            </div>
            {packHint && (
                <p className="text-muted-foreground text-xs">
                    {t('store_orders.pack_then_move')}
                </p>
            )}
        </div>
    );
}
