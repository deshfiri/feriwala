import { router } from '@inertiajs/react';
import {
    ArrowRight,
    Bike,
    CircleCheck,
    CircleCheckBig,
    FileText,
    ListChecks,
    PackageCheck,
    PackageOpen,
    Tag,
    Truck,
    X,
    type LucideIcon,
} from 'lucide-react';
import { useState } from 'react';
import { useConfirm } from '@/hooks/use-confirm';
import Textarea from '@/components/forms/textarea';
import {
    ShippingLabelSizePicker,
    useShippingLabelSize,
} from '@/components/shipping-label';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { usePrintLabels } from '@/pages/admin/orders/print-labels';
import BulkDeliveryOutcomeDialog from '@/pages/admin/orders/bulk-delivery-outcome-dialog';
import type { BulkDeliveryOptions } from '@/pages/admin/orders/bulk-delivery-outcome-dialog';
import {
    book as bulkBook,
    steps as bulkSteps,
} from '@/routes/admin/orders/bulk';
import { print as printInvoices } from '@/routes/admin/orders/invoices';

/** What one bulk action did, order by order. */
export type BulkResult = {
    kind: 'steps' | 'labels' | 'booking' | 'delivery';
    changed: number;
    unchanged: number;
    refused: { id: string; reference: string; reason: string }[];
};

/** A selected order and the one step it can take next (null: none now). */
export type NextStep = {
    id: string;
    reference: string;
    step: { key: string; label: string } | null;
};

/** The stage each step moves an order to (D50), named and drawn as the stage. */
const STEP_STAGE: Record<string, { stage: string; icon: LucideIcon }> = {
    confirm: { stage: 'confirmed', icon: CircleCheck },
    start_processing: { stage: 'processing', icon: PackageOpen },
    start_packing: { stage: 'processing', icon: PackageOpen },
    mark_packed: { stage: 'packed', icon: PackageCheck },
    dispatch: { stage: 'shipped', icon: Truck },
    out_for_delivery: { stage: 'out_for_delivery', icon: Bike },
    mark_delivered: { stage: 'delivered', icon: CircleCheckBig },
};

/**
 * The next steps of an order already in Processing or Packed: one of these
 * with no parcel booked was never booked (it got there before moving into
 * Processing booked the courier), and "Book courier" catches it up.
 */
const PAST_PROCESSING = ['start_packing', 'mark_packed', 'dispatch'];

/** One request carries at most this many orders (the server's own limit). */
export const BULK_LIMIT = 100;

/**
 * What can be done to the selected orders at once: move each one step on,
 * print their invoices (US Letter), print their shipping labels.
 *
 * An order only ever moves to its own next step: never two or three steps at
 * once. A shipping label carries the courier's own code, so printing labels is
 * offered only when some selected parcel is booked with the courier.
 *
 * The server checks every order on its own and answers with what moved, what
 * was already there, and what was refused and why — shown by the list.
 */
export default function OrderBulkActions({
    ids,
    canStep,
    canLabels,
    canBook = false,
    delivery,
    bookedIds,
    nextSteps,
    onDone,
    onClear,
}: {
    ids: string[];
    canStep: boolean;
    canLabels: boolean;
    /** May book the courier (orders left in Processing or Packed unbooked). */
    canBook?: boolean;
    /** Recording one delivery outcome for every selected order (D60); absent when not allowed. */
    delivery?: BulkDeliveryOptions;
    /** The selected orders whose parcel is booked with a courier. */
    bookedIds: string[];
    /** Each selected order's next step, as the list shows it. */
    nextSteps: NextStep[];
    onDone: (result: BulkResult) => void;
    onClear: () => void;
}) {
    const { t } = useTranslation();
    const [moving, setMoving] = useState(false);
    const [deliveryOpen, setDeliveryOpen] = useState(false);
    const [labelSize, setLabelSize] = useShippingLabelSize();
    const { print, preparing } = usePrintLabels();
    const tooMany = ids.length > BULK_LIMIT;
    const movable = nextSteps.filter((order) => order.step !== null);
    // Every selected order going to the same stage: the button names it.
    const stepKeys = [...new Set(movable.map((order) => order.step?.key))];
    const shared =
        stepKeys.length === 1 && stepKeys[0] ? STEP_STAGE[stepKeys[0]] : null;
    const MoveIcon = shared?.icon ?? ArrowRight;
    const confirm = useConfirm();
    const [bookingCourier, setBookingCourier] = useState(false);
    // In Processing or Packed with no parcel booked: never booked.
    const unbooked = nextSteps.filter(
        (order) =>
            order.step !== null &&
            PAST_PROCESSING.includes(order.step.key) &&
            !bookedIds.includes(order.id),
    );

    const bookCourier = async () => {
        if (bookingCourier || unbooked.length === 0) {
            return;
        }

        const count = String(unbooked.length);
        const yes = await confirm({
            title: t('orders.admin.bulk.book_title', { count }),
            description: t('orders.admin.bulk.book_description'),
            confirmLabel: t('orders.admin.bulk.book_confirm', { count }),
        });

        if (!yes) {
            return;
        }

        let received: BulkResult | null = null;

        router.post(
            bulkBook.url(),
            { orders: unbooked.map((order) => order.id) },
            {
                preserveScroll: true,
                onStart: () => setBookingCourier(true),
                onFinish: () => setBookingCourier(false),
                onFlash: (flash) => {
                    const result = flash.bulk_result as
                        | Omit<BulkResult, 'kind'>
                        | undefined;

                    received = result ? { kind: 'booking', ...result } : null;
                },
                onSuccess: () => {
                    if (received) {
                        onDone(received);
                    }
                },
            },
        );
    };

    const invoiceUrl = printInvoices.url({
        query: { orders: ids, size: 'letter', autoprint: 1 },
    });

    // One way to print labels, shared with the quick view: missing labels are issued, refusals named.
    const printLabels = async () => {
        if (bookedIds.length === 0) {
            return;
        }

        const outcome = await print(bookedIds, labelSize);
        const one = (reason: string) => [{ id: '', reference: '', reason }];

        onDone({
            kind: 'labels',
            changed: outcome.ready,
            unchanged: 0,
            refused: outcome.blocked
                ? one(t('orders.admin.bulk.popup_blocked'))
                : outcome.failed
                  ? one(t('orders.admin.quick_view.failed'))
                  : !outcome.printed && outcome.refused.length === 0
                    ? one(t('orders.admin.bulk.labels_none'))
                    : outcome.refused,
        });
    };

    if (tooMany) {
        return (
            <div className="flex items-center gap-2">
                <span className="text-destructive text-sm" role="alert">
                    {t('orders.admin.bulk.too_many', {
                        count: String(BULK_LIMIT),
                    })}
                </span>
                <Button size="sm" variant="ghost" onClick={onClear}>
                    <X aria-hidden="true" />
                    {t('orders.admin.bulk.clear')}
                </Button>
            </div>
        );
    }

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-test="order-bulk-actions"
        >
            {/* No step to take (shipped orders move on with the courier): no button, no note. */}
            {canStep && movable.length > 0 && (
                <Button
                    size="sm"
                    onClick={() => setMoving(true)}
                    data-test="bulk-step"
                >
                    <MoveIcon aria-hidden="true" />
                    {shared
                        ? t(
                              // Into Processing books the courier as well (D50).
                              stepKeys[0] === 'start_processing'
                                  ? 'store_orders.book_and_move_to'
                                  : 'store_orders.move_to',
                              { step: t(`orders.stages.${shared.stage}`) },
                          )
                        : t('orders.admin.bulk.move_next')}
                </Button>
            )}

            {canBook && unbooked.length > 0 && (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => void bookCourier()}
                    disabled={bookingCourier}
                    data-test="bulk-book"
                >
                    {bookingCourier ? (
                        <Spinner />
                    ) : (
                        <Truck aria-hidden="true" />
                    )}
                    {t('orders.admin.bulk.book_count', {
                        count: String(unbooked.length),
                    })}
                </Button>
            )}

            {delivery && delivery.outcomes.length > 0 && (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => setDeliveryOpen(true)}
                    data-test="bulk-delivery"
                >
                    <PackageCheck aria-hidden="true" />
                    {t('delivery_outcome.bulk.open')}
                </Button>
            )}

            <Button asChild size="sm" variant="outline">
                <a
                    href={invoiceUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    data-test="bulk-print-invoices"
                >
                    <FileText aria-hidden="true" />
                    {t('orders.admin.bulk.print_invoices')}
                </a>
            </Button>

            {canLabels && bookedIds.length > 0 && (
                <div className="flex items-center gap-1">
                    <ShippingLabelSizePicker
                        size={labelSize}
                        onChange={setLabelSize}
                    />
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => void printLabels()}
                        disabled={preparing}
                        data-test="bulk-print-labels"
                    >
                        {preparing ? <Spinner /> : <Tag aria-hidden="true" />}
                        {preparing
                            ? t('orders.admin.bulk.preparing_labels')
                            : t('orders.admin.bulk.print_labels')}
                    </Button>
                    <span
                        className="text-muted-foreground text-xs tabular-nums"
                        data-test="bulk-labels-booked"
                    >
                        {t('orders.admin.bulk.labels_booked', {
                            booked: String(bookedIds.length),
                            selected: String(ids.length),
                        })}
                    </span>
                </div>
            )}

            <Button size="sm" variant="ghost" onClick={onClear}>
                <X aria-hidden="true" />
                {t('orders.admin.bulk.clear')}
            </Button>

            {deliveryOpen && delivery && (
                <BulkDeliveryOutcomeDialog
                    ids={ids}
                    options={delivery}
                    onClose={() => setDeliveryOpen(false)}
                    onDone={(result) => {
                        setDeliveryOpen(false);
                        onDone(result);
                    }}
                />
            )}

            {moving && (
                <ConfirmNextStep
                    orders={nextSteps}
                    onClose={() => setMoving(false)}
                    onDone={(result) => {
                        setMoving(false);
                        onDone(result);
                    }}
                />
            )}
        </div>
    );
}

/**
 * What "Move to next step" will do, before it does it: how many orders go to
 * which step, and which have no next step and stay as they are.
 */
function ConfirmNextStep({
    orders,
    onClose,
    onDone,
}: {
    orders: NextStep[];
    onClose: () => void;
    onDone: (result: BulkResult) => void;
}) {
    const { t } = useTranslation();
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);

    const movable = orders.filter((order) => order.step !== null);
    const stuck = orders.length - movable.length;
    const groups = new Map<string, { label: string; count: number }>();

    for (const order of movable) {
        const step = order.step as { key: string; label: string };
        const group = groups.get(step.key) ?? { label: step.label, count: 0 };

        group.count++;
        groups.set(step.key, group);
    }

    const submit = () => {
        // One request at a time: a second click while it runs sends nothing.
        if (processing || movable.length === 0) {
            return;
        }

        let received: BulkResult | null = null;

        router.post(
            bulkSteps.url(),
            {
                // Each order with the step the list showed: the server moves
                // it only if that is still its next step.
                steps: Object.fromEntries(
                    movable.map((order) => [order.id, order.step?.key]),
                ),
                note: note.trim() || null,
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onFlash: (flash) => {
                    const result = flash.bulk_result as
                        | Omit<BulkResult, 'kind'>
                        | undefined;

                    received = result ? { kind: 'steps', ...result } : null;
                },
                onSuccess: () => {
                    if (received) {
                        onDone(received);
                    } else {
                        onClose();
                    }
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !processing && onClose()}>
            <DialogContent className="sm:max-w-md" data-test="bulk-step-dialog">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <ListChecks className="size-5" aria-hidden="true" />
                        {t('orders.admin.bulk.move_next_title', {
                            count: String(movable.length),
                        })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('orders.admin.bulk.move_next_description')}
                        {groups.has('start_processing') &&
                            ` ${t('orders.admin.bulk.books_on_processing')}`}
                    </DialogDescription>
                </DialogHeader>

                <ul className="divide-y rounded-lg border text-sm">
                    {[...groups.entries()].map(([key, group]) => (
                        <li
                            key={key}
                            className="flex items-center justify-between gap-3 px-3 py-2"
                            data-test={`bulk-next-${key}`}
                        >
                            <StageName stepKey={key} fallback={group.label} />
                            <span className="text-muted-foreground tabular-nums">
                                {t('orders.admin.bulk.move_next_count', {
                                    count: String(group.count),
                                })}
                            </span>
                        </li>
                    ))}
                    {stuck > 0 && (
                        <li className="text-muted-foreground px-3 py-2">
                            {t('orders.admin.bulk.move_next_none', {
                                count: String(stuck),
                            })}
                        </li>
                    )}
                </ul>

                <Textarea
                    value={note}
                    onChange={(event) => setNote(event.target.value)}
                    placeholder={t('orders.admin.bulk.note_placeholder')}
                    aria-label={t('orders.admin.bulk.note_placeholder')}
                    maxLength={500}
                    rows={2}
                />
                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={onClose}
                        disabled={processing}
                    >
                        {t('common.actions.cancel')}
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={processing || movable.length === 0}
                        data-test="bulk-step-apply"
                    >
                        {processing && <Spinner />}
                        {processing
                            ? t('orders.admin.bulk.applying')
                            : t('orders.admin.bulk.apply', {
                                  count: String(movable.length),
                              })}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** The stage a step moves an order to, with its icon; the step's own name if unknown. */
function StageName({
    stepKey,
    fallback,
}: {
    stepKey: string;
    fallback: string;
}) {
    const { t } = useTranslation();
    const stage = STEP_STAGE[stepKey];
    const Icon = stage?.icon ?? ArrowRight;

    return (
        <span className="flex items-center gap-2 font-medium">
            <Icon className="text-brand size-4" aria-hidden="true" />
            {stage ? t(`orders.stages.${stage.stage}`) : fallback}
        </span>
    );
}
