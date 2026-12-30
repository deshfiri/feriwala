import { useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import OrderController from '@/actions/App/Http/Controllers/Admin/OrderController';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import SubmitButton from '@/components/forms/submit-button';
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
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import ReasonTextarea from '@/components/forms/reason-textarea';

export type FulfilmentCommitmentAction =
    | 'confirm'
    | 'start_preparing'
    | 'mark_ready'
    | 'collect'
    | 'fail'
    | 'cancel';

export type FulfilmentCommitment = {
    id: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    is_terminal: boolean;
    is_staff_managed: boolean;
    supply_mode: 'ready_stock' | 'on_demand' | 'pre_order';
    supply_mode_label: string;
    lead_time_days: number | null;
    fulfilment_capacity: number | null;
    quantity: number;
    due_at: string | null;
    confirmed_at: string | null;
    failed_reason: string | null;
    failed_at: string | null;
    cancelled_reason: string | null;
    cancelled_at: string | null;
    reference: string;
    pickup_instructions: string | null;
    handed_over_at: string | null;
    collected_at: string | null;
    can_check: boolean;
    can_set_pickup: boolean;
    receipt: {
        received: number;
        approved: number;
        rejected: number;
        condition: string;
        note: string | null;
    } | null;
    /** For a line checkout gave a vendor: whose it is. */
    vendor?: string;
    can_manage: boolean;
    available_actions: FulfilmentCommitmentAction[];
    history: {
        previous_status: string | null;
        new_status: string;
        changed_by: string | null;
        changed_at: string;
        reason: string | null;
    }[];
};

const REASON_REQUIRED: FulfilmentCommitmentAction[] = ['fail', 'cancel'];

/**
 * A vendor's purchase request for one order line (D131): the vendor accepts,
 * prepares and hands it over from its own panel; staff can move it too, tell
 * the vendor how it will be collected, record the collection and check the
 * goods (received, approved, condition). Only approved units earn the vendor
 * anything.
 */
/** Where the panel posts its steps: an order line's, or a stock order's own (D131). */
export type FulfilmentCommitmentUrls = {
    advance: string;
    check: string;
    pickup: string;
};

export default function FulfilmentCommitmentPanel({
    orderId,
    itemId,
    urls,
    commitment,
}: {
    orderId?: string;
    itemId?: string;
    urls?: FulfilmentCommitmentUrls;
    commitment: FulfilmentCommitment;
}) {
    const { t, locale } = useTranslation();
    const [pendingAction, setPendingAction] =
        useState<FulfilmentCommitmentAction | null>(null);
    const [checking, setChecking] = useState(false);
    const [editingPickup, setEditingPickup] = useState(false);
    const route = {
        order: orderId ?? '',
        item: itemId ?? '',
        commitment: commitment.id,
    };
    const target = urls ?? {
        advance: OrderController.advanceFulfilmentCommitment.url(route),
        check: OrderController.checkVendorGoods.url(route),
        pickup: OrderController.setVendorPickup.url(route),
    };

    const form = useForm({
        action: '' as FulfilmentCommitmentAction | '',
        reason: '',
    });

    const submit = (action: FulfilmentCommitmentAction) => {
        if (REASON_REQUIRED.includes(action)) {
            setPendingAction(action);

            return;
        }

        form.transform(() => ({ action }));
        form.post(target.advance, {
            preserveScroll: true,
        });
    };

    const submitWithReason = (event: FormEvent) => {
        event.preventDefault();

        if (pendingAction === null) {
            return;
        }

        form.transform((data) => ({
            action: pendingAction,
            reason: data.reason,
        }));
        form.post(target.advance, {
            preserveScroll: true,
            onSuccess: () => {
                setPendingAction(null);
                form.reset();
            },
        });
    };

    return (
        <div className="border-border mt-2 space-y-2 rounded-lg border border-dashed p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm font-medium">
                    {t('orders.admin.fulfilment_commitment.title')}
                    {commitment.vendor && ` · ${commitment.vendor}`}
                </p>
                <StatusPill
                    tone={commitment.status_tone}
                    label={commitment.status_label}
                />
            </div>

            <p className="text-muted-foreground text-xs">
                {commitment.supply_mode_label}
                {commitment.lead_time_days !== null &&
                    ` · ${t('orders.admin.allocation.lead_time', { days: commitment.lead_time_days })}`}
                {commitment.fulfilment_capacity !== null &&
                    ` · ${t('orders.admin.allocation.capacity', { capacity: commitment.fulfilment_capacity })}`}
                {commitment.due_at &&
                    ` · ${t('orders.admin.fulfilment_commitment.due', { date: new Date(commitment.due_at).toLocaleDateString(locale) })}`}
            </p>

            {(commitment.pickup_instructions || commitment.can_set_pickup) && (
                <div className="flex flex-wrap items-start justify-between gap-2 text-xs">
                    <p className="min-w-0">
                        <span className="text-muted-foreground">
                            {t('orders.admin.fulfilment_commitment.pickup')}
                            :{' '}
                        </span>
                        <span className="whitespace-pre-line">
                            {commitment.pickup_instructions ??
                                t(
                                    'orders.admin.fulfilment_commitment.pickup_none',
                                )}
                        </span>
                    </p>
                    {commitment.can_set_pickup && (
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            onClick={() => setEditingPickup(true)}
                        >
                            {t('common.actions.edit')}
                        </Button>
                    )}
                </div>
            )}

            {commitment.receipt && (
                <p className="text-xs">
                    {t('orders.admin.fulfilment_commitment.receipt_line', {
                        received: String(commitment.receipt.received),
                        approved: String(commitment.receipt.approved),
                        rejected: String(commitment.receipt.rejected),
                    })}
                    {commitment.receipt.note && ` · ${commitment.receipt.note}`}
                </p>
            )}

            {commitment.failed_reason && (
                <p className="text-destructive text-xs">
                    {t('orders.admin.fulfilment_commitment.failed_reason', {
                        reason: commitment.failed_reason,
                    })}
                </p>
            )}
            {commitment.cancelled_reason && (
                <p className="text-muted-foreground text-xs">
                    {t('orders.admin.fulfilment_commitment.cancelled_reason', {
                        reason: commitment.cancelled_reason,
                    })}
                </p>
            )}

            {commitment.can_manage &&
                (commitment.available_actions.length > 0 ||
                    commitment.can_check) && (
                    <div className="flex flex-wrap gap-2 pt-1">
                        {commitment.can_check && (
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => setChecking(true)}
                            >
                                {t('orders.admin.fulfilment_commitment.check')}
                            </Button>
                        )}
                        {commitment.available_actions.map((action) => (
                            <Button
                                key={action}
                                type="button"
                                size="sm"
                                variant={
                                    action === 'fail' || action === 'cancel'
                                        ? 'outline'
                                        : 'default'
                                }
                                onClick={() => submit(action)}
                            >
                                {t(
                                    `orders.admin.fulfilment_commitment.actions.${action}`,
                                )}
                            </Button>
                        ))}
                    </div>
                )}

            {commitment.history.length > 0 && (
                <ol className="border-border space-y-1.5 border-l pt-1 pl-3 text-xs">
                    {commitment.history.map((entry, position) => (
                        <li key={position}>
                            <span className="font-medium">
                                {entry.new_status}
                            </span>
                            <span className="text-muted-foreground">
                                {' · '}
                                {new Date(entry.changed_at).toLocaleString(
                                    locale,
                                )}
                                {entry.changed_by && ` · ${entry.changed_by}`}
                            </span>
                            {entry.reason && (
                                <p className="text-muted-foreground">
                                    {entry.reason}
                                </p>
                            )}
                        </li>
                    ))}
                </ol>
            )}

            <Dialog
                open={pendingAction !== null}
                onOpenChange={(open) => !open && setPendingAction(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {pendingAction &&
                                t(
                                    `orders.admin.fulfilment_commitment.actions.${pendingAction}`,
                                )}
                        </DialogTitle>
                        <DialogDescription className="sr-only">
                            {t(
                                'orders.admin.fulfilment_commitment.reason_description',
                            )}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitWithReason} className="space-y-4">
                        <FormField
                            label={t(
                                'orders.admin.fulfilment_commitment.reason',
                            )}
                            error={form.errors.reason}
                            required
                        >
                            {(field) => (
                                <ReasonTextarea
                                    {...field}
                                    context="fulfilment_change"
                                    rows={3}
                                    value={form.data.reason}
                                    onChange={(e) =>
                                        form.setData('reason', e.target.value)
                                    }
                                    required
                                />
                            )}
                        </FormField>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => setPendingAction(null)}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                            <SubmitButton processing={form.processing}>
                                {pendingAction &&
                                    t(
                                        `orders.admin.fulfilment_commitment.actions.${pendingAction}`,
                                    )}
                            </SubmitButton>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
            <CheckGoodsDialog
                open={checking}
                onOpenChange={setChecking}
                quantity={commitment.quantity}
                url={target.check}
            />

            <PickupDialog
                open={editingPickup}
                onOpenChange={setEditingPickup}
                current={commitment.pickup_instructions}
                url={target.pickup}
            />
        </div>
    );
}

/** Banij's check of collected goods: how many arrived, how many are approved, their condition. */
function CheckGoodsDialog({
    open,
    onOpenChange,
    quantity,
    url,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    quantity: number;
    url: string;
}) {
    const { t } = useTranslation();
    const form = useForm({
        received: String(quantity),
        approved: String(quantity),
        condition: 'good',
        note: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('orders.admin.fulfilment_commitment.check')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('orders.admin.fulfilment_commitment.check_help', {
                            quantity: String(quantity),
                        })}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid grid-cols-2 gap-4">
                        <FormField
                            label={t(
                                'orders.admin.fulfilment_commitment.received',
                            )}
                            error={form.errors.received}
                            required
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    type="number"
                                    min={0}
                                    max={quantity}
                                    value={form.data.received}
                                    onChange={(e) =>
                                        form.setData('received', e.target.value)
                                    }
                                    required
                                    placeholder="0"
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t(
                                'orders.admin.fulfilment_commitment.approved',
                            )}
                            error={form.errors.approved}
                            required
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    type="number"
                                    min={0}
                                    max={Number(form.data.received) || 0}
                                    value={form.data.approved}
                                    onChange={(e) =>
                                        form.setData('approved', e.target.value)
                                    }
                                    required
                                    placeholder="0"
                                />
                            )}
                        </FormField>
                    </div>
                    <FormField
                        label={t(
                            'orders.admin.fulfilment_commitment.condition',
                        )}
                        error={form.errors.condition}
                        required
                    >
                        {(field) => (
                            <NativeSelect
                                {...field}
                                value={form.data.condition}
                                onChange={(e) =>
                                    form.setData('condition', e.target.value)
                                }
                            >
                                {[
                                    'good',
                                    'damaged',
                                    'mixed',
                                    'not_received',
                                ].map((condition) => (
                                    <option key={condition} value={condition}>
                                        {t(
                                            `orders.admin.fulfilment_commitment.conditions.${condition}`,
                                        )}
                                    </option>
                                ))}
                            </NativeSelect>
                        )}
                    </FormField>
                    <FormField
                        label={t(
                            'orders.admin.fulfilment_commitment.check_note',
                        )}
                        error={form.errors.note}
                    >
                        {(field) => (
                            <Input
                                {...field}
                                value={form.data.note}
                                onChange={(e) =>
                                    form.setData('note', e.target.value)
                                }
                                placeholder={t('placeholder.note')}
                            />
                        )}
                    </FormField>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton processing={form.processing}>
                            {t('orders.admin.fulfilment_commitment.check_save')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** What the vendor is told about the collection, edited in a pop-up. */
function PickupDialog({
    open,
    onOpenChange,
    current,
    url,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    current: string | null;
    url: string;
}) {
    const { t } = useTranslation();
    const form = useForm({ pickup_instructions: current ?? '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('orders.admin.fulfilment_commitment.pickup')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('orders.admin.fulfilment_commitment.pickup_help')}
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-4">
                    <FormField
                        label={t('orders.admin.fulfilment_commitment.pickup')}
                        error={form.errors.pickup_instructions}
                    >
                        {(field) => (
                            <Textarea
                                {...field}
                                rows={3}
                                value={form.data.pickup_instructions}
                                onChange={(e) =>
                                    form.setData(
                                        'pickup_instructions',
                                        e.target.value,
                                    )
                                }
                                placeholder={t('placeholder.pickup')}
                            />
                        )}
                    </FormField>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton processing={form.processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
