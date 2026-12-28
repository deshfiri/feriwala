import { Head, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import DateField from '@/components/forms/date-field';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import type { PayableBreakdown } from '@/components/supplier/payable-breakdown';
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
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import { useConfirm } from '@/hooks/use-confirm';
import type { Money } from '@/lib/money';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { advance, index } from '@/routes/supplier/fulfilment';
import ReasonTextarea from '@/components/forms/reason-textarea';

type Action =
    | 'confirm'
    | 'decline'
    | 'start_preparing'
    | 'mark_ready'
    | 'confirm_handover';

type Commitment = {
    id: string;
    reference: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    is_terminal: boolean;
    product_name: string;
    sku: string;
    variant: string | null;
    quantity: number;
    order_reference: string | null;
    is_stock_order: boolean;
    rate: Money | null;
    total: Money | null;
    /** On what the vendor is paid for it; null when there is none (D140). */
    platform_fee: {
        percent: string;
        base: Money;
        amount: Money;
        state: PayableBreakdown['state'];
        taken_off: PayableBreakdown['taken_off'];
        net: Money;
    } | null;
    allocated_at: string | null;
    pickup_instructions: string | null;
    handed_over_at: string | null;
    receipt: {
        received: number;
        approved: number;
        rejected: number;
        condition: string;
        note: string | null;
    } | null;
    supply_mode: string;
    supply_mode_label: string;
    lead_time_days: number | null;
    due_at: string | null;
    confirmation_due_at: string | null;
    needs_expected_ready_at: boolean;
    expected_ready_at: string | null;
    failed_reason: string | null;
    cancelled_reason: string | null;
    /** The vendor turned it down itself; otherwise Banij cancelled it. */
    was_declined: boolean;
    available_actions: Action[];
    history:
        | {
              previous_status: string | null;
              new_status: string;
              changed_by: string | null;
              changed_at: string;
              reason: string | null;
          }[]
        | null;
};

const REASON_REQUIRED: Action[] = ['decline'];

/**
 * A purchase request from Banij for one order line (D131): the vendor
 * accepts or rejects it, prepares it, makes it ready for pickup and confirms
 * the handover; Banij then checks the goods and the result shows here. The
 * self-service actions
 * {@see \App\Http\Controllers\Supplier\FulfilmentController::advance()}
 * derives straight from the state machine — no route this Supplier may
 * legally take is ever missing a button.
 */
export default function SupplierFulfilmentShow({
    commitment,
}: {
    commitment: Commitment;
}) {
    const { t, locale } = useTranslation();
    const [pendingAction, setPendingAction] = useState<Action | null>(null);
    const confirm = useConfirm();

    const form = useForm({ action: '', reason: '', expected_ready_at: '' });

    const at = (value: string | null) =>
        value ? new Date(value).toLocaleString(locale) : '—';

    const submit = (action: Action) => {
        if (
            REASON_REQUIRED.includes(action) ||
            (action === 'confirm' && commitment.needs_expected_ready_at)
        ) {
            setPendingAction(action);

            return;
        }

        const send = () => {
            form.transform(() => ({ action }));
            form.post(advance(commitment.id).url, { preserveScroll: true });
        };

        // The handover moves the vendor's units to Banij, so it is confirmed first.
        if (action === 'confirm_handover') {
            void confirm({
                description: t('supplier.fulfilment.handover_confirm'),
                confirmLabel: t('supplier.fulfilment.actions.confirm_handover'),
                destructive: false,
            }).then((yes) => yes && send());

            return;
        }

        send();
    };

    const submitWithDetails = (event: FormEvent) => {
        event.preventDefault();

        if (pendingAction === null) {
            return;
        }

        form.transform((data) => ({
            action: pendingAction,
            reason: data.reason,
            expected_ready_at: data.expected_ready_at || undefined,
        }));
        form.post(advance(commitment.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                setPendingAction(null);
                form.reset();
            },
            // The step is no longer there to take: back to the order as it stands now.
            onError: (errors) => {
                if (errors.action) {
                    setPendingAction(null);
                }
            },
        });
    };

    return (
        <>
            <Head title={commitment.product_name} />

            <PageContainer width="narrow">
                <PageHeader
                    title={commitment.product_name}
                    description={commitment.reference}
                    back={{
                        href: index(),
                        label: t('supplier.nav.fulfilment'),
                    }}
                    meta={
                        <StatusPill
                            tone={commitment.status_tone}
                            label={commitment.status_label}
                        />
                    }
                />

                {commitment.pickup_instructions &&
                    !commitment.handed_over_at && (
                        <Notice
                            tone="info"
                            title={t('supplier.fulfilment.pickup_title')}
                        >
                            <span className="whitespace-pre-line">
                                {commitment.pickup_instructions}
                            </span>
                        </Notice>
                    )}

                {commitment.receipt && (
                    <SectionCard title={t('supplier.fulfilment.receipt_title')}>
                        <dl className="grid grid-cols-3 gap-4 text-sm">
                            {(
                                [
                                    ['received', commitment.receipt.received],
                                    ['approved', commitment.receipt.approved],
                                    ['rejected', commitment.receipt.rejected],
                                ] as const
                            ).map(([key, figure]) => (
                                <div key={key}>
                                    <dt className="text-muted-foreground text-xs">
                                        {t(
                                            `supplier.fulfilment.receipt.${key}`,
                                        )}
                                    </dt>
                                    <dd className="text-base font-semibold tabular-nums">
                                        {figure.toLocaleString(locale)}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        {commitment.receipt.note && (
                            <p className="mt-3 text-sm whitespace-pre-line">
                                {commitment.receipt.note}
                            </p>
                        )}
                    </SectionCard>
                )}

                <SectionCard title={t('supplier.fulfilment.details')}>
                    <dl className="grid grid-cols-1 gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.fulfilment.order')}
                            </dt>
                            <dd>
                                {commitment.order_reference ??
                                    t('supplier.fulfilment.stock_order')}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.fulfilment.quantity')}
                            </dt>
                            <dd>
                                {commitment.quantity.toLocaleString(locale)}
                                {commitment.variant &&
                                    ` · ${commitment.variant}`}
                            </dd>
                        </div>
                        {commitment.rate && (
                            <div>
                                <dt className="text-muted-foreground text-xs">
                                    {t('supplier.fulfilment.rate')}
                                </dt>
                                <dd>
                                    <MoneyAmount amount={commitment.rate} />
                                </dd>
                            </div>
                        )}
                        {commitment.total && (
                            <div>
                                <dt className="text-muted-foreground text-xs">
                                    {t('supplier.fulfilment.total')}
                                </dt>
                                <dd className="font-semibold">
                                    <MoneyAmount amount={commitment.total} />
                                </dd>
                            </div>
                        )}
                        {commitment.platform_fee && (
                            <>
                                {commitment.platform_fee.taken_off.map(
                                    (line) => (
                                        <div key={line.label}>
                                            <dt className="text-muted-foreground text-xs">
                                                {t(
                                                    'supplier.payables.breakdown.taken_off',
                                                    {
                                                        reason: line.label,
                                                        quantity:
                                                            line.quantity.toLocaleString(
                                                                locale,
                                                            ),
                                                    },
                                                )}
                                            </dt>
                                            <dd>
                                                −
                                                <MoneyAmount
                                                    amount={line.amount}
                                                />
                                            </dd>
                                        </div>
                                    ),
                                )}
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        {t(
                                            'supplier.payables.breakdown.platform_fee',
                                            {
                                                percent:
                                                    commitment.platform_fee
                                                        .percent,
                                                amount: commitment.platform_fee
                                                    .base.formatted,
                                            },
                                        )}
                                    </dt>
                                    <dd>
                                        −
                                        <MoneyAmount
                                            amount={
                                                commitment.platform_fee.amount
                                            }
                                        />
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        {t(
                                            `supplier.payables.breakdown.vendor.${commitment.platform_fee.state}`,
                                        )}
                                    </dt>
                                    <dd className="font-semibold">
                                        <MoneyAmount
                                            amount={commitment.platform_fee.net}
                                        />
                                    </dd>
                                </div>
                            </>
                        )}
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.fulfilment.allocated_at')}
                            </dt>
                            <dd>{at(commitment.allocated_at)}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.fulfilment.supply_mode')}
                            </dt>
                            <dd>{commitment.supply_mode_label}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.fulfilment.confirm_by_header')}
                            </dt>
                            <dd>{at(commitment.confirmation_due_at)}</dd>
                        </div>
                    </dl>

                    {commitment.failed_reason && (
                        <p className="text-destructive mt-3 text-sm">
                            {t('supplier.fulfilment.failed_reason', {
                                reason: commitment.failed_reason,
                            })}
                        </p>
                    )}
                    {commitment.cancelled_reason && (
                        <p className="text-muted-foreground mt-3 text-sm">
                            {t(
                                commitment.was_declined
                                    ? 'supplier.fulfilment.cancelled_reason'
                                    : 'supplier.fulfilment.withdrawn_reason',
                                { reason: commitment.cancelled_reason },
                            )}
                        </p>
                    )}

                    {/* A step Banij refused, as the order moved on meanwhile. */}
                    <InputError message={form.errors.action} />

                    {commitment.available_actions.length > 0 && (
                        // On a phone the buttons share the row at a thumb's
                        // height.
                        <div className="mt-4 flex flex-wrap gap-2">
                            {commitment.available_actions.map((action) => (
                                <Button
                                    key={action}
                                    type="button"
                                    size="sm"
                                    className="max-sm:h-10 max-sm:flex-1"
                                    variant={
                                        action === 'decline'
                                            ? 'outline'
                                            : 'default'
                                    }
                                    disabled={form.processing}
                                    onClick={() => submit(action)}
                                >
                                    {t(`supplier.fulfilment.actions.${action}`)}
                                </Button>
                            ))}
                        </div>
                    )}
                </SectionCard>

                {commitment.history && commitment.history.length > 0 && (
                    <SectionCard title={t('supplier.fulfilment.history')}>
                        <ol className="border-border space-y-3 border-l pl-4">
                            {commitment.history.map((entry, position) => (
                                <li key={position}>
                                    <p className="text-sm font-medium">
                                        {entry.new_status}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        <time dateTime={entry.changed_at}>
                                            {at(entry.changed_at)}
                                        </time>
                                        {entry.changed_by &&
                                            ` · ${entry.changed_by}`}
                                    </p>
                                    {entry.reason && (
                                        <p className="mt-1 text-sm">
                                            {entry.reason}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ol>
                    </SectionCard>
                )}
            </PageContainer>

            <Dialog
                open={pendingAction !== null}
                onOpenChange={(open) => !open && setPendingAction(null)}
            >
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {pendingAction &&
                                t(
                                    `supplier.fulfilment.actions.${pendingAction}`,
                                )}
                        </DialogTitle>
                        <DialogDescription>
                            {t('supplier.fulfilment.reason_description')}
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={submitWithDetails} className="space-y-4">
                        {pendingAction === 'confirm' &&
                            commitment.needs_expected_ready_at && (
                                <div className="grid gap-2">
                                    <Label htmlFor="expected-ready-at">
                                        {t(
                                            'supplier.fulfilment.expected_ready_at',
                                        )}
                                    </Label>
                                    <DateField
                                        id="expected-ready-at"
                                        value={form.data.expected_ready_at}
                                        onChange={(value) =>
                                            form.setData(
                                                'expected_ready_at',
                                                value,
                                            )
                                        }
                                        required
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        {t(
                                            'supplier.fulfilment.expected_ready_at_help',
                                        )}
                                    </p>
                                </div>
                            )}

                        {pendingAction === 'decline' && (
                            <FormField
                                label={t('supplier.fulfilment.reason')}
                                error={form.errors.reason}
                                required
                            >
                                {(field) => (
                                    <ReasonTextarea
                                        {...field}
                                        context="supplier_ready_date"
                                        rows={3}
                                        value={form.data.reason}
                                        onChange={(e) =>
                                            form.setData(
                                                'reason',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                )}
                            </FormField>
                        )}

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
                                        `supplier.fulfilment.actions.${pendingAction}`,
                                    )}
                            </SubmitButton>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
