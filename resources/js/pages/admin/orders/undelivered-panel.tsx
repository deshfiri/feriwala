import { useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { PackageSend, Undo2 } from '@/components/icons';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import Notice from '@/components/notice';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import OrderUndeliveredController from '@/actions/App/Http/Controllers/Admin/OrderUndeliveredController';

type Option = { value: string; label: string };

export type UndeliveredOrder = {
    attempt: number;
    limit: number;
    can_resend: boolean;
    resend_refusal: string | null;
    /** The extra trip's suggested cost, as a decimal string from the server. */
    suggested_charge: string;
    can_refund: boolean;
    refund_amount: Money | null;
    /** A wholesale order's money goes into the business's wallet (D159). */
    refund_to_wallet: boolean;
    refund: {
        status: string;
        status_label: string;
        tone: StatusTone;
        amount: Money;
        reason: string;
        requested_at: string;
    } | null;
    resends: {
        id: string;
        attempt: number;
        charge: Money;
        responsibility_label: string | null;
        reason: string;
        by: string | null;
        at: string;
    }[];
};

const PARTIES = ['partner', 'banij', 'customer', 'courier'] as const;

/**
 * An order that did not reach its customer (D56): which attempt it is on, and
 * the two things staff can do about it — send it again, or refund a customer
 * who asked for their money back. Neither happens by itself.
 */
export default function UndeliveredPanel({
    orderId,
    undelivered,
    online,
    responsibilities,
}: {
    orderId: string;
    undelivered: UndeliveredOrder;
    online: boolean;
    responsibilities: Option[];
}) {
    const { t } = useTranslation();

    const actions =
        undelivered.can_resend ||
        (undelivered.can_refund && undelivered.refund_amount) ? (
            <div className="flex flex-wrap gap-2">
                {undelivered.can_resend && (
                    <ResendDialog
                        orderId={orderId}
                        undelivered={undelivered}
                        online={online}
                        responsibilities={responsibilities}
                    />
                )}
                {undelivered.can_refund && undelivered.refund_amount && (
                    <RefundDialog
                        orderId={orderId}
                        amount={undelivered.refund_amount}
                        toWallet={undelivered.refund_to_wallet}
                    />
                )}
            </div>
        ) : undefined;

    return (
        <SectionCard
            title={t('undelivered.ui.title')}
            description={
                t('undelivered.ui.attempt', {
                    attempt: String(undelivered.attempt),
                    limit: String(undelivered.limit),
                }) + (online ? ` · ${t('undelivered.ui.paid_online')}` : '')
            }
            actions={actions}
        >
            <div className="space-y-3">
                {undelivered.resend_refusal && !undelivered.can_resend && (
                    <Notice tone="warning" inset>
                        {undelivered.resend_refusal}
                    </Notice>
                )}

                {undelivered.refund && (
                    <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span>
                            {t('undelivered.ui.refund_status')}:{' '}
                            <MoneyAmount
                                amount={undelivered.refund.amount}
                                direction="neutral"
                            />{' '}
                            — {undelivered.refund.reason}
                        </span>
                        <StatusPill
                            tone={undelivered.refund.tone}
                            label={undelivered.refund.status_label}
                        />
                    </div>
                )}

                {undelivered.resends.length > 0 && (
                    <div className="space-y-1">
                        <h4 className="text-muted-foreground text-xs font-medium uppercase">
                            {t('undelivered.ui.resends')}
                        </h4>
                        <ul className="divide-y text-sm">
                            {undelivered.resends.map((resend) => (
                                <li
                                    key={resend.id}
                                    className="flex flex-wrap items-center justify-between gap-2 py-1.5"
                                >
                                    <span>
                                        {t('undelivered.ui.resend_row', {
                                            attempt: String(resend.attempt),
                                        })}
                                        : {resend.reason}
                                        {resend.by && ` · ${resend.by}`}
                                    </span>
                                    <span>
                                        {resend.responsibility_label ? (
                                            <>
                                                <MoneyAmount
                                                    amount={resend.charge}
                                                    direction="debit"
                                                />{' '}
                                                · {resend.responsibility_label}
                                            </>
                                        ) : (
                                            t('undelivered.ui.free')
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {!undelivered.refund &&
                    undelivered.resends.length === 0 &&
                    !undelivered.resend_refusal && (
                        <p className="text-muted-foreground text-sm">
                            {t('undelivered.ui.next_step')}
                        </p>
                    )}
            </div>
        </SectionCard>
    );
}

function ResendDialog({
    orderId,
    undelivered,
    online,
    responsibilities,
}: {
    orderId: string;
    undelivered: UndeliveredOrder;
    online: boolean;
    responsibilities: Option[];
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const form = useForm<{
        charge: string;
        responsibility: string;
        split: Record<string, string>;
        reason: string;
    }>({
        charge: undelivered.suggested_charge,
        responsibility: '',
        split: {},
        reason: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const close = () => {
        setOpen(false);
        form.reset();
        form.clearErrors();
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            split: data.responsibility === 'shared' ? data.split : {},
        }));
        form.submit(OrderUndeliveredController.resend(orderId), {
            preserveScroll: true,
            onSuccess: () => close(),
        });
    };

    return (
        <>
            <Button type="button" onClick={() => setOpen(true)}>
                <PackageSend aria-hidden />
                {t('undelivered.ui.resend')}
            </Button>
            <Dialog
                open={open}
                onOpenChange={(next) => (next ? setOpen(true) : close())}
            >
                <DialogContent className="sm:max-w-lg">
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>
                                {t('undelivered.ui.resend_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('undelivered.ui.resend_help')}{' '}
                                {t('undelivered.ui.attempt', {
                                    attempt: String(undelivered.attempt + 1),
                                    limit: String(undelivered.limit),
                                })}
                            </DialogDescription>
                        </DialogHeader>

                        {errors.resend && (
                            <Notice tone="danger" inset role="alert">
                                {errors.resend}
                            </Notice>
                        )}

                        <MoneyInput
                            id="resend_charge"
                            name="charge"
                            label={t('undelivered.ui.charge')}
                            value={form.data.charge}
                            onChange={(value) => form.setData('charge', value)}
                            error={errors.charge}
                            helpText={t(
                                online
                                    ? 'undelivered.ui.charge_help_online'
                                    : 'undelivered.ui.charge_help_cod',
                            )}
                            required
                        />

                        <FormField
                            label={t('undelivered.ui.responsibility')}
                            error={errors.responsibility}
                        >
                            {(field) => (
                                <NativeSelect
                                    {...field}
                                    value={form.data.responsibility}
                                    onChange={(event) =>
                                        form.setData(
                                            'responsibility',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">
                                        {t('undelivered.ui.choose')}
                                    </option>
                                    {responsibilities.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>

                        {form.data.responsibility === 'shared' && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                {PARTIES.map((party) => (
                                    <MoneyInput
                                        key={party}
                                        id={`resend_split_${party}`}
                                        name={`split[${party}]`}
                                        label={t(
                                            `status.charge_party.${party}`,
                                        )}
                                        value={form.data.split[party] ?? ''}
                                        onChange={(value) =>
                                            form.setData('split', {
                                                ...form.data.split,
                                                [party]: value,
                                            })
                                        }
                                    />
                                ))}
                            </div>
                        )}

                        <FormField
                            label={t('undelivered.ui.reason')}
                            error={errors.reason}
                            required
                        >
                            {(field) => (
                                <Textarea
                                    {...field}
                                    rows={2}
                                    placeholder={t(
                                        'undelivered.ui.reason_placeholder',
                                    )}
                                    value={form.data.reason}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={close}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    form.data.reason.trim() === ''
                                }
                            >
                                {form.processing && <Spinner />}
                                {t('undelivered.ui.confirm_resend')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}

function RefundDialog({
    orderId,
    amount,
    toWallet,
}: {
    orderId: string;
    amount: Money;
    toWallet: boolean;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const form = useForm<{ reason: string }>({ reason: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const close = () => {
        setOpen(false);
        form.reset();
        form.clearErrors();
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.submit(OrderUndeliveredController.refund(orderId), {
            preserveScroll: true,
            onSuccess: () => close(),
        });
    };

    return (
        <>
            <Button
                type="button"
                variant="outline"
                onClick={() => setOpen(true)}
            >
                <Undo2 aria-hidden />
                {t('undelivered.ui.refund')}
            </Button>
            <Dialog
                open={open}
                onOpenChange={(next) => (next ? setOpen(true) : close())}
            >
                <DialogContent className="sm:max-w-lg">
                    <form onSubmit={submit} className="space-y-4">
                        <DialogHeader>
                            <DialogTitle>
                                {t('undelivered.ui.refund_title')}
                            </DialogTitle>
                            <DialogDescription>
                                {t(
                                    toWallet
                                        ? 'undelivered.ui.refund_help_wallet'
                                        : 'undelivered.ui.refund_help',
                                )}
                            </DialogDescription>
                        </DialogHeader>

                        {errors.refund && (
                            <Notice tone="danger" inset role="alert">
                                {errors.refund}
                            </Notice>
                        )}

                        <div className="flex items-center justify-between rounded-lg border px-3 py-2 text-sm">
                            <span>{t('undelivered.ui.refund_amount')}</span>
                            <MoneyAmount amount={amount} direction="credit" />
                        </div>

                        <FormField
                            label={t('undelivered.ui.refund_reason')}
                            error={errors.reason}
                            required
                        >
                            {(field) => (
                                <Textarea
                                    {...field}
                                    rows={2}
                                    placeholder={t(
                                        'undelivered.ui.refund_reason_placeholder',
                                    )}
                                    value={form.data.reason}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                />
                            )}
                        </FormField>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={close}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    form.data.reason.trim() === ''
                                }
                            >
                                {form.processing && <Spinner />}
                                {t('undelivered.ui.confirm_refund')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
