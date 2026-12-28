import { useForm, useHttp } from '@inertiajs/react';
import {
    useEffect,
    useRef,
    useState,
    type FormEvent,
    type ReactNode,
} from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DetailList, { DetailItem } from '@/components/detail-list';
import FormField from '@/components/forms/form-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import Notice from '@/components/notice';
import type {
    PartnerPayableDetail,
    PayableAdjustmentPreview,
} from '@/components/partner-payables/types';
import Bar from '@/components/skeleton/bar';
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
import { isPositive, type Money } from '@/lib/money';
import { adjust, cancel, preview } from '@/routes/admin/partner-payables';
import { uuid } from '@/lib/uuid';

type PreviewAnswer =
    | { valid: true; preview: PayableAdjustmentPreview }
    | { valid: false; message: string };

/**
 * Adjusting any payable, or cancelling it for good (D126).
 *
 * Every figure is the server's: the form sends what was typed and shows the
 * breakdown the server works out (what it adds to collect, lets go of and gives
 * back to the wallet, and where it leaves the payable), then asks "Are you
 * sure?" with what will go back before anything is done. Each opening carries
 * its own key, so sending it twice adjusts once and gives back once.
 */
export default function AdjustPayable({
    payable,
}: {
    payable: PartnerPayableDetail;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState<'adjust' | 'cancel' | null>(null);

    return (
        <div className="flex flex-wrap gap-2">
            <Button
                variant="outline"
                onClick={() => setOpen('adjust')}
                data-test="adjust-payable"
            >
                {t('payables.adjust.button')}
            </Button>
            <Button
                variant="outline"
                onClick={() => setOpen('cancel')}
                data-test="cancel-payable"
            >
                {t('payables.adjust.cancel_button')}
            </Button>

            {open !== null && (
                <AdjustDialog
                    key={open}
                    payable={payable}
                    cancelling={open === 'cancel'}
                    onClose={() => setOpen(null)}
                />
            )}
        </div>
    );
}

function AdjustDialog({
    payable,
    cancelling,
    onClose,
}: {
    payable: PartnerPayableDetail;
    cancelling: boolean;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const form = useForm({
        amount: payable.amount.amount,
        reason: '',
        idempotency_key: uuid(),
    });
    const http = useHttp<{ amount?: string; cancel?: boolean }, PreviewAnswer>(
        {},
    );
    const [answer, setAnswer] = useState<PreviewAnswer | null>(null);
    const [working, setWorking] = useState(false);
    const sequence = useRef(0);

    // Ask the server what it would do, a moment after the last change.
    useEffect(() => {
        if (!cancelling && form.data.amount === '') {
            setAnswer(null);

            return;
        }

        const ticket = ++sequence.current;
        const timer = window.setTimeout(
            () => {
                setWorking(true);
                http.transform(() =>
                    cancelling
                        ? { cancel: true }
                        : { amount: form.data.amount },
                );
                http.submit(preview(payable.id))
                    .then((next) => {
                        if (ticket === sequence.current) {
                            setAnswer(next);
                        }
                    })
                    .catch(() => {
                        if (ticket === sequence.current) {
                            setAnswer(null);
                        }
                    })
                    .finally(() => {
                        if (ticket === sequence.current) {
                            setWorking(false);
                        }
                    });
            },
            cancelling ? 0 : 400,
        );

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cancelling, form.data.amount, payable.id]);

    const plan = answer?.valid ? answer.preview : null;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post((cancelling ? cancel : adjust).url(payable.id), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    const confirmText = plan
        ? [
              cancelling
                  ? t('payables.adjust.confirm_cancel', {
                        reference: payable.reference,
                    })
                  : t('payables.adjust.confirm', {
                        amount: plan.amount_after.formatted,
                    }),
              isPositive(plan.refund)
                  ? t('payables.adjust.confirm_refund', {
                        refund: plan.refund.formatted,
                    })
                  : null,
          ]
              .filter(Boolean)
              .join(' ')
        : undefined;

    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="flex flex-col sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            cancelling
                                ? 'payables.adjust.cancel_title'
                                : 'payables.adjust.title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            cancelling
                                ? 'payables.adjust.cancel_description'
                                : 'payables.adjust.description',
                        )}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="flex min-h-0 flex-col gap-4">
                    <div className="-mx-6 -my-1 min-h-0 flex-1 space-y-4 overflow-y-auto px-6 py-1">
                        <div className="bg-muted/50 border-border rounded-lg border p-3">
                            <DetailList columns={3}>
                                <DetailItem label={t('payables.adjust.amount')}>
                                    <MoneyAmount amount={payable.amount} />
                                </DetailItem>
                                <DetailItem label={t('payables.adjust.paid')}>
                                    <MoneyAmount amount={payable.recovered} />
                                </DetailItem>
                                <DetailItem
                                    label={t('payables.adjust.outstanding')}
                                >
                                    <MoneyAmount
                                        amount={payable.remaining}
                                        className="font-semibold"
                                    />
                                </DetailItem>
                            </DetailList>
                        </div>

                        {!cancelling && (
                            <MoneyInput
                                id="payable-new-amount"
                                name="amount"
                                label={t('payables.adjust.new_amount')}
                                value={form.data.amount}
                                onChange={(value) =>
                                    form.setData('amount', value)
                                }
                                error={form.errors.amount}
                                required
                            />
                        )}

                        <Breakdown
                            plan={plan}
                            working={working}
                            message={
                                answer && !answer.valid ? answer.message : null
                            }
                        />

                        <FormField
                            label={t('payables.adjust.reason')}
                            error={form.errors.reason}
                            hint={t('payables.adjust.reason_help')}
                            required
                        >
                            {(field) => (
                                <ReasonTextarea
                                    context={
                                        cancelling
                                            ? 'partner_payable_cancel'
                                            : 'partner_payable_adjust'
                                    }
                                    id={field.id}
                                    name="reason"
                                    rows={3}
                                    minLength={10}
                                    maxLength={1000}
                                    required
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
                    </div>

                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.actions.cancel')}
                        </Button>
                        <ConfirmButton
                            type="submit"
                            variant={cancelling ? 'destructive' : 'default'}
                            disabled={
                                form.processing ||
                                plan === null ||
                                form.data.reason.trim().length < 10
                            }
                            confirm={{
                                description: confirmText,
                                destructive:
                                    cancelling ||
                                    (plan !== null && isPositive(plan.refund)),
                            }}
                            data-test="adjust-payable-submit"
                        >
                            {form.processing && <Spinner />}
                            {t(
                                cancelling
                                    ? 'payables.adjust.cancel_submit'
                                    : 'payables.adjust.submit',
                            )}
                        </ConfirmButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** The server's breakdown of what the adjustment does; a line that is nothing says nothing. */
function Breakdown({
    plan,
    working,
    message,
}: {
    plan: PayableAdjustmentPreview | null;
    working: boolean;
    message: string | null;
}) {
    const { t } = useTranslation();

    if (message) {
        return (
            <Notice tone="warning" inset>
                {message}
            </Notice>
        );
    }

    // The breakdown itself, its figures still being worked out.
    if (plan === null) {
        return working ? (
            <section className="border-border space-y-2 rounded-lg border p-3">
                <p role="status" className="sr-only">
                    {t('payables.adjust.breakdown_wait')}
                </p>
                <h3 className="text-sm font-semibold">
                    {t('payables.adjust.breakdown')}
                </h3>
                <dl className="space-y-1.5 text-sm">
                    <Line label={t('payables.adjust.amount')}>
                        <Bar words={[4.4]} />
                        <span className="text-muted-foreground px-1.5">→</span>
                        <Bar words={[4.4]} />
                    </Line>
                    <div className="border-border border-t pt-1.5">
                        <Line label={t('payables.adjust.outstanding_after')}>
                            <Bar words={[4.4]} />
                        </Line>
                    </div>
                    <Line label={t('payables.adjust.status_after')}>
                        <Bar words={[4]} />
                    </Line>
                </dl>
            </section>
        ) : null;
    }

    const lines: [string, Money, string?][] = [
        ['payables.adjust.to_collect', plan.increase, '+'],
        ['payables.adjust.let_go', plan.let_go, '−'],
        ['payables.adjust.refund', plan.refund],
    ];

    return (
        <section
            className="border-border space-y-2 rounded-lg border p-3"
            aria-live="polite"
            data-test="adjust-breakdown"
        >
            <h3 className="text-sm font-semibold">
                {t('payables.adjust.breakdown')}
            </h3>
            <dl className="space-y-1.5 text-sm">
                <Line label={t('payables.adjust.amount')}>
                    <MoneyAmount amount={plan.amount_before} />
                    <span className="text-muted-foreground px-1.5">→</span>
                    <MoneyAmount
                        amount={plan.amount_after}
                        className="font-semibold"
                    />
                </Line>
                {lines.map(
                    ([label, amount, sign]) =>
                        isPositive(amount) && (
                            <Line key={label} label={t(label)}>
                                {sign}
                                <MoneyAmount amount={amount} />
                            </Line>
                        ),
                )}
                <div className="border-border border-t pt-1.5">
                    <Line label={t('payables.adjust.outstanding_after')}>
                        <MoneyAmount
                            amount={plan.outstanding_after}
                            className="font-semibold"
                        />
                    </Line>
                </div>
                <Line label={t('payables.adjust.status_after')}>
                    <StatusPill
                        tone={plan.status_after_tone}
                        label={plan.status_after_label}
                    />
                </Line>
            </dl>
        </section>
    );
}

function Line({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-center justify-between gap-4">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="flex items-center tabular-nums">{children}</dd>
        </div>
    );
}
