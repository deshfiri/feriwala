import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import ReasonTextarea from '@/components/forms/reason-textarea';
import CourierLogo from '@/components/courier/courier-logo';

export type StaffCourierData = {
    /** The default courier a new booking goes to (Settings → Couriers). */
    courier?: { code: string; name: string; logo?: string | null };
    enabled: boolean;
    /** Why the parcel cannot be booked yet: its stock does not resolve to exactly one Banij warehouse. */
    warehouse_problem?: string | null;
    /** On in Settings; enabled is false despite it only when this server has not loaded Steadfast. */
    switched_on?: boolean;
    booking: {
        id: string;
        status: 'pending' | 'booked' | 'failed' | 'uncertain';
        status_label: string;
        message: string | null;
        at: string;
    } | null;
    shipment: {
        id: string;
        /** The courier this parcel was booked with. */
        courier_code?: string;
        courier_name?: string;
        courier_logo?: string | null;
        consignment_id: string | null;
        tracking_number: string | null;
        raw_status: string | null;
        raw_status_label: string | null;
        status: string;
        status_label: string;
        status_tone: StatusTone;
        charge: Money | null;
        last_checked_at: string | null;
        sync_error: string | null;
        needs_review: boolean;
        can_sync: boolean;
        sync_url: string;
    } | null;
    can: { book: boolean; reconcile: boolean; mark_not_booked: boolean };
    urls: {
        book: string;
        reconcile: string | null;
        not_booked: string | null;
    };
};

export type PartnerCourierData = {
    name: string;
    logo?: string | null;
    tracking_number: string | null;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    updated_at: string | null;
    events: { label: string; at: string }[];
};

const bookingTone: Record<
    NonNullable<StaffCourierData['booking']>['status'],
    StatusTone
> = {
    pending: 'info',
    booked: 'success',
    failed: 'danger',
    uncertain: 'warning',
};

function when(value: string | null): string | null {
    return value === null ? null : new Date(value).toLocaleString();
}

function Row({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex flex-wrap justify-between gap-2 text-sm">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right font-medium">{children}</dd>
        </div>
    );
}

/**
 * Courier booking, for staff, on a Store Order: book with the default courier,
 * the state of the booking, the courier's own status beside Banij's, and what
 * to do about a booking whose outcome is not known.
 *
 * Credentials, webhook details and raw responses are never here: the page is
 * told only fixed, translated messages.
 */
export function StaffCourierPanel({ courier }: { courier: StaffCourierData }) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const book = useForm({});
    const reconcile = useForm({});
    const notBooked = useForm({ reason: '' });
    const sync = useForm({});
    const { booking, shipment } = courier;
    // The parcel's own courier once booked; until then, the default one.
    const name =
        shipment?.courier_name ?? courier.courier?.name ?? 'Steadfast Courier';
    const isSteadfast =
        (shipment?.courier_code ?? courier.courier?.code ?? 'steadfast') ===
        'steadfast';
    const c = { courier: name };

    const submitBook = (event: FormEvent) => {
        event.preventDefault();

        void confirm({
            description: t('steadfast.panel.book_confirm', c),
            confirmLabel: t('steadfast.panel.book', c),
        }).then((yes) => {
            if (yes) {
                book.post(courier.urls.book, { preserveScroll: true });
            }
        });
    };

    const submitNotBooked = (event: FormEvent) => {
        event.preventDefault();

        if (courier.urls.not_booked) {
            notBooked.post(courier.urls.not_booked, { preserveScroll: true });
        }
    };

    return (
        <SectionCard title={t('steadfast.panel.title', c)}>
            <div className="space-y-4">
                {!courier.enabled && !shipment && (
                    <p className="text-muted-foreground text-sm">
                        {t(
                            !courier.switched_on
                                ? 'steadfast.panel.disabled'
                                : isSteadfast
                                  ? 'steadfast.panel.not_loaded'
                                  : 'steadfast.panel.not_ready',
                            c,
                        )}
                    </p>
                )}

                {booking && (
                    <div className="space-y-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-muted-foreground text-sm">
                                {t('steadfast.panel.booking', c)}
                            </span>
                            {/* Labelled, never colour alone (§33.9). */}
                            <StatusPill
                                tone={bookingTone[booking.status]}
                                label={booking.status_label}
                            />
                        </div>
                        {booking.message && (
                            <p className="text-sm">{booking.message}</p>
                        )}
                        {booking.status === 'uncertain' && (
                            <p className="text-muted-foreground text-sm">
                                {t('steadfast.panel.uncertain_help', c)}
                            </p>
                        )}
                    </div>
                )}

                {!booking && !shipment && courier.enabled && (
                    <p className="text-muted-foreground text-sm">
                        {t('steadfast.panel.not_booked', c)}
                    </p>
                )}

                {shipment && (
                    <dl className="space-y-1.5">
                        <Row label={t('steadfast.panel.courier', c)}>
                            <CourierLogo
                                name={name}
                                logo={
                                    shipment.courier_logo ??
                                    courier.courier?.logo
                                }
                            />
                        </Row>
                        <Row label={t('steadfast.panel.consignment', c)}>
                            {shipment.consignment_id ?? '—'}
                        </Row>
                        <Row label={t('steadfast.panel.tracking', c)}>
                            {shipment.tracking_number ?? '—'}
                        </Row>
                        <Row label={t('steadfast.panel.steadfast_status', c)}>
                            {shipment.raw_status === null
                                ? '—'
                                : (shipment.raw_status_label ??
                                  `${t('steadfast.panel.unrecognised', c)}: ${shipment.raw_status}`)}
                        </Row>
                        <Row label={t('steadfast.panel.banij_status', c)}>
                            <StatusPill
                                tone={shipment.status_tone}
                                label={shipment.status_label}
                            />
                        </Row>
                        <Row label={t('steadfast.panel.charge', c)}>
                            {shipment.charge ? (
                                <MoneyAmount amount={shipment.charge} />
                            ) : (
                                t('steadfast.panel.charge_unknown', c)
                            )}
                        </Row>
                        <Row label={t('steadfast.panel.last_checked', c)}>
                            {when(shipment.last_checked_at) ??
                                t('steadfast.panel.never_checked', c)}
                        </Row>
                    </dl>
                )}

                {shipment?.needs_review && (
                    <p role="alert" className="text-danger text-sm font-medium">
                        {t('steadfast.panel.review', c)}
                        {shipment.consignment_id === null &&
                            ` ${t('steadfast.panel.review_unrecognised_tracking', c)}`}
                    </p>
                )}

                {shipment?.sync_error && (
                    <p className="text-muted-foreground text-sm">
                        {shipment.sync_error}
                    </p>
                )}

                {courier.warehouse_problem && (
                    <p className="text-warning text-sm" role="status">
                        {courier.warehouse_problem}
                    </p>
                )}

                <div className="flex flex-wrap gap-2">
                    {courier.can.book && (
                        <form onSubmit={submitBook}>
                            <Button type="submit" disabled={book.processing}>
                                {t('steadfast.panel.book', c)}
                            </Button>
                        </form>
                    )}

                    {courier.can.reconcile && courier.urls.reconcile && (
                        <ConfirmButton
                            type="button"
                            variant="outline"
                            disabled={reconcile.processing}
                            onClick={() =>
                                reconcile.post(
                                    courier.urls.reconcile as string,
                                    {
                                        preserveScroll: true,
                                    },
                                )
                            }
                        >
                            {t('steadfast.panel.reconcile', c)}
                        </ConfirmButton>
                    )}

                    {shipment?.can_sync && (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={sync.processing}
                            onClick={() =>
                                sync.post(shipment.sync_url, {
                                    preserveScroll: true,
                                })
                            }
                        >
                            {t('steadfast.panel.check_now', c)}
                        </Button>
                    )}
                </div>

                <InputError
                    message={
                        (book.errors as Record<string, string>).courier ??
                        (book.errors as Record<string, string>).steadfast
                    }
                />

                {courier.can.mark_not_booked && (
                    <form
                        onSubmit={submitNotBooked}
                        className="space-y-2 border-t pt-3"
                    >
                        <label
                            htmlFor="steadfast-not-booked-reason"
                            className="text-sm font-medium"
                        >
                            {t('steadfast.panel.not_booked_action', c)}
                        </label>
                        <ReasonTextarea
                            context="courier_not_booked"
                            id="steadfast-not-booked-reason"
                            value={notBooked.data.reason}
                            onChange={(event) =>
                                notBooked.setData('reason', event.target.value)
                            }
                            aria-label={t(
                                'steadfast.panel.not_booked_reason',
                                c,
                            )}
                            maxLength={500}
                            required
                        />
                        <InputError message={notBooked.errors.reason} />
                        <ConfirmButton
                            type="submit"
                            size="sm"
                            variant="outline"
                            disabled={notBooked.processing}
                        >
                            {t('steadfast.panel.not_booked_submit', c)}
                        </ConfirmButton>
                    </form>
                )}

                <p className="text-muted-foreground text-xs">
                    {t(
                        isSteadfast
                            ? 'steadfast.panel.cancel_note'
                            : 'steadfast.panel.cancel_note_manual',
                        c,
                    )}
                </p>
            </div>
        </SectionCard>
    );
}

/**
 * The Partner's view of their parcel: the courier, its tracking code, Banij's own
 * status and when it changed. No raw courier value, error, review note,
 * credential or provider payload ever reaches this component.
 */
export function PartnerCourierCard({
    courier,
}: {
    courier: PartnerCourierData;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard title={t('steadfast.partner.title')}>
            <div className="space-y-3">
                <dl className="space-y-1.5">
                    <Row label={t('steadfast.partner.name')}>
                        <CourierLogo name={courier.name} logo={courier.logo} />
                    </Row>
                    <Row label={t('steadfast.partner.tracking')}>
                        {courier.tracking_number ?? '—'}
                    </Row>
                    {courier.updated_at && (
                        <Row label={t('steadfast.partner.updated')}>
                            {when(courier.updated_at)}
                        </Row>
                    )}
                </dl>

                {courier.events.length > 0 && (
                    <ol className="border-t pt-2 text-sm">
                        {courier.events.map((event, index) => (
                            <li
                                key={`${event.at}-${index}`}
                                className="flex justify-between gap-3 py-1"
                            >
                                <span>{event.label}</span>
                                <span className="text-muted-foreground">
                                    {when(event.at)}
                                </span>
                            </li>
                        ))}
                    </ol>
                )}
            </div>
        </SectionCard>
    );
}
