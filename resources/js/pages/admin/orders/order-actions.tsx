import { router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Ban,
    PauseCircle,
    PlayCircle,
    Undo2,
    Warehouse,
} from '@/components/icons';
import Textarea from '@/components/forms/textarea';
import CancelParcelFields, {
    noParcelAnswers,
    type CancelParcel,
} from '@/components/orders/cancel-parcel-fields';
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

/** Where each action posts; null when it is not open to this person for this order now. */
export type OrderActionUrls = {
    hold: string | null;
    release: string | null;
    /** An old purchase whose units are the business's own stock already. */
    keep?: string | null;
    cancel: string | null;
    reinstate: string | null;
};

type Kind = keyof OrderActionUrls;

const ICONS = {
    hold: PauseCircle,
    release: PlayCircle,
    keep: Warehouse,
    cancel: Ban,
    reinstate: Undo2,
} as const;

/**
 * The order's own exceptions, from the sidebar: put it on hold and release
 * it, cancel it, and take a cancellation back — each returning the order to
 * the step it was at (D50). The server decides what is open; each action is
 * confirmed with an optional reason ("No reason given." stands in on the
 * server), and a refusal shows under it.
 */
export default function OrderActions({
    urls,
    parcel,
}: {
    urls: OrderActionUrls;
    /** What a courier still has of it, asked about before it is cancelled. */
    parcel?: CancelParcel | null;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState<Kind | null>(null);
    const available = (Object.keys(ICONS) as Kind[]).filter((kind) =>
        Boolean(urls[kind]),
    );

    if (available.length === 0) {
        return null;
    }

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-test="order-actions"
        >
            {available.map((kind) => {
                const Icon = ICONS[kind];

                return (
                    <Button
                        key={kind}
                        size="sm"
                        variant={kind === 'cancel' ? 'destructive' : 'outline'}
                        onClick={() => setOpen(kind)}
                        data-test={`order-action-${kind}`}
                    >
                        <Icon className="size-4" aria-hidden="true" />
                        {t(`orders.admin.order_actions.${kind}`)}
                    </Button>
                );
            })}

            {open !== null && urls[open] && (
                <ConfirmAction
                    kind={open}
                    url={urls[open] as string}
                    parcel={open === 'cancel' ? parcel : null}
                    onClose={() => setOpen(null)}
                />
            )}
        </div>
    );
}

function ConfirmAction({
    kind,
    url,
    parcel,
    onClose,
}: {
    kind: Kind;
    url: string;
    parcel?: CancelParcel | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [parcelError, setParcelError] = useState<string>();
    const [answers, setAnswers] = useState(noParcelAnswers);
    const [processing, setProcessing] = useState(false);

    const submit = () => {
        if (processing) {
            return;
        }

        router.post(
            url,
            { reason: reason.trim() || null, ...(parcel ? answers : {}) },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: ({ parcel_cancelled, ...errors }) => {
                    setParcelError(parcel_cancelled);
                    setError(errors.reason ?? Object.values(errors)[0] ?? null);
                },
                onSuccess: () => onClose(),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(next) => !next && !processing && onClose()}>
            <DialogContent
                className="sm:max-w-md"
                data-test={`order-action-dialog-${kind}`}
            >
                <DialogHeader>
                    <DialogTitle>
                        {t(`orders.admin.order_actions.${kind}_title`)}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            `orders.admin.order_actions.${kind}_description${parcel ? '_booked' : ''}`,
                        )}
                    </DialogDescription>
                </DialogHeader>
                <CancelParcelFields
                    parcel={parcel}
                    answers={answers}
                    onChange={setAnswers}
                    error={parcelError}
                />
                <Textarea
                    value={reason}
                    onChange={(event) => setReason(event.target.value)}
                    placeholder={t('orders.admin.order_actions.note')}
                    aria-label={t('orders.admin.order_actions.note')}
                    maxLength={500}
                    rows={3}
                    data-test="order-action-reason"
                />
                {error && (
                    <p
                        className="text-destructive text-sm"
                        role="alert"
                        data-test="order-action-error"
                    >
                        {error}
                    </p>
                )}
                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={onClose}
                        disabled={processing}
                    >
                        {t('orders.admin.order_actions.back')}
                    </Button>
                    <Button
                        variant={kind === 'cancel' ? 'destructive' : 'default'}
                        onClick={submit}
                        disabled={processing}
                        data-test="order-action-confirm"
                    >
                        {processing && <Spinner />}
                        {t('orders.admin.order_actions.confirm')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
