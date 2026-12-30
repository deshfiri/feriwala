import { Link, useForm, useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Eye, Lock, Pencil } from '@/components/icons';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import Textarea from '@/components/forms/textarea';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import {
    StorefrontProfitCard,
    type StorefrontProfitSummary,
} from '@/components/storefront-profit-card';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import {
    preview as previewCod,
    store as storeCod,
} from '@/routes/admin/orders/storefront-cod-collection';
import { show as showProfit } from '@/routes/admin/storefront-profits';

/** The "COD collected" box: read-only, corrected through Edit until the profit is credited. */
export type AdminCodCollection = {
    collected: Money | null;
    short_by: Money | null;
    confirmed_by: string | null;
    reason: string | null;
    can_edit: boolean;
    locked_reason: string | null;
};

export type AdminStorefrontProfit = {
    summary: StorefrontProfitSummary | null;
    id: string | null;
    cod: AdminCodCollection | null;
    total: Money;
};

type PreviewAnswer = {
    valid: boolean;
    message: string | null;
    preview?: Record<string, Money | string | null>;
};

/**
 * A Storefront order's Partner profit on the admin order page, and the cash
 * collected on delivery: shown, not typed into, and corrected through Edit
 * while the profit is still to be credited (D55).
 */
export default function AdminStorefrontProfitPanel({
    orderId,
    data,
}: {
    orderId: string;
    data: AdminStorefrontProfit;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-3">
            <StorefrontProfitCard
                profit={data.summary}
                actions={
                    data.id ? (
                        <Button asChild variant="outline" size="sm">
                            <Link href={showProfit(data.id)}>
                                <Eye className="size-4" aria-hidden="true" />
                                {t('storefront_profit.actions.view')}
                            </Link>
                        </Button>
                    ) : undefined
                }
            />

            {data.cod && (
                <CodCollectedBox
                    orderId={orderId}
                    cod={data.cod}
                    total={data.total}
                />
            )}
        </div>
    );
}

function CodCollectedBox({
    orderId,
    cod,
    total,
}: {
    orderId: string;
    cod: AdminCodCollection;
    total: Money;
}) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState(false);

    return (
        <SectionCard
            title={t('storefront_profit.cod.title')}
            actions={
                cod.can_edit ? (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing(true)}
                        data-test="cod-edit"
                    >
                        <Pencil className="size-4" aria-hidden="true" />
                        {t('storefront_profit.cod.edit')}
                    </Button>
                ) : undefined
            }
        >
            <div data-test="cod-collected">
                {cod.collected === null ? (
                    <p className="text-muted-foreground text-sm">
                        {cod.locked_reason ??
                            t('storefront_profit.cod.not_yet')}
                    </p>
                ) : (
                    // Laid out as the Storefront profit card is: a tag and the
                    // figure on one line, the words under it.
                    <div className="space-y-3 text-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <StatusPill
                                tone={cod.short_by ? 'warning' : 'success'}
                                label={
                                    cod.short_by
                                        ? t('storefront_profit.cod.short_by', {
                                              amount: cod.short_by.formatted,
                                          })
                                        : t('storefront_profit.cod.full')
                                }
                            />
                            <MoneyAmount
                                amount={cod.collected}
                                direction="neutral"
                                className="text-base font-semibold"
                            />
                        </div>
                        <p className="text-muted-foreground">
                            {t('storefront_profit.cod.order_total', {
                                total: total.formatted,
                            })}
                            {' · '}
                            {cod.confirmed_by
                                ? t('storefront_profit.cod.confirmed_by', {
                                      name: cod.confirmed_by,
                                  })
                                : t('storefront_profit.cod.assumed')}
                        </p>
                        {cod.reason && (
                            <p className="text-muted-foreground">
                                {t('storefront_profit.cod.reason', {
                                    reason: cod.reason,
                                })}
                            </p>
                        )}
                        {cod.locked_reason && (
                            <p className="text-muted-foreground flex items-start gap-1.5 border-t pt-3">
                                <Lock
                                    className="mt-0.5 size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                                {cod.locked_reason}
                            </p>
                        )}
                    </div>
                )}
            </div>

            {cod.can_edit && (
                <CorrectCodDialog
                    orderId={orderId}
                    open={editing}
                    onOpenChange={setEditing}
                    start={(cod.collected ?? total).amount}
                    total={total}
                />
            )}
        </SectionCard>
    );
}

const isZeroDecimal = (value: string) => /^-?0+(\.0+)?$/.test(value);

function CorrectCodDialog({
    orderId,
    open,
    onOpenChange,
    start,
    total,
}: {
    orderId: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    start: string;
    total: Money;
}) {
    const { t } = useTranslation();
    const form = useForm({ amount_collected: start, adjustment_reason: '' });
    const http = useHttp<
        { amount_collected: string; adjustment_reason: string },
        PreviewAnswer
    >({ amount_collected: start, adjustment_reason: '' });
    const [answer, setAnswer] = useState<PreviewAnswer | null>(null);
    const [working, setWorking] = useState(false);
    const sequence = useRef(0);

    // Ask the server what the correction would do, a moment after the last change.
    useEffect(() => {
        if (!open || form.data.amount_collected === '') {
            setAnswer(null);

            return;
        }

        const ticket = ++sequence.current;
        const timer = window.setTimeout(() => {
            setWorking(true);
            http.transform(() => ({
                amount_collected: form.data.amount_collected,
                adjustment_reason: form.data.adjustment_reason,
            }));
            http.submit(previewCod(orderId))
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
        }, 400);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        open,
        form.data.amount_collected,
        form.data.adjustment_reason,
        orderId,
    ]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(storeCod.url(orderId), {
            preserveScroll: true,
            onSuccess: () => {
                onOpenChange(false);
                form.reset('adjustment_reason');
            },
        });
    };

    const figures = answer?.valid ? answer.preview : undefined;
    const money = (key: string): Money | null => {
        const value = figures?.[key];

        return value && typeof value === 'object' ? value : null;
    };
    const profit = money('partner_profit');
    const owes = money('partner_payable');
    const charges = [
        'product_cost',
        'delivery_charge',
        'platform_fee',
        'cod_charge',
        'other_charges',
    ] as const;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('storefront_profit.cod.dialog_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('storefront_profit.cod.dialog_help')}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="space-y-4">
                    <div className="space-y-1">
                        <MoneyInput
                            id="storefront-cod-amount"
                            name="amount_collected"
                            label={t('storefront_profit.cod.amount')}
                            value={form.data.amount_collected}
                            onChange={(value) =>
                                form.setData('amount_collected', value)
                            }
                            error={form.errors.amount_collected}
                            required
                        />
                        <p className="text-muted-foreground text-xs">
                            {t('storefront_profit.cod.of_total', {
                                total: total.formatted,
                            })}
                        </p>
                    </div>

                    <FormField
                        label={t('storefront_profit.cod.why')}
                        description={t('storefront_profit.cod.why_help')}
                        error={form.errors.adjustment_reason}
                    >
                        {(field) => (
                            <Textarea
                                {...field}
                                rows={2}
                                value={form.data.adjustment_reason}
                                onChange={(event) =>
                                    form.setData(
                                        'adjustment_reason',
                                        event.target.value,
                                    )
                                }
                                placeholder={t('placeholder.less_collected')}
                            />
                        )}
                    </FormField>

                    {/* What the owner's rules make of it, worked out by the server. */}
                    <div className="bg-muted/40 space-y-1.5 rounded-lg p-3 text-sm">
                        <p className="text-muted-foreground text-xs font-medium">
                            {t('storefront_profit.cod.after')}
                        </p>
                        {answer && !answer.valid ? (
                            <p className="text-warning text-sm" role="status">
                                {answer.message}
                            </p>
                        ) : !figures ? (
                            <p className="text-muted-foreground text-sm">
                                {working
                                    ? t('storefront_profit.cod.working_out')
                                    : '—'}
                            </p>
                        ) : (
                            <dl className="space-y-1">
                                {charges.map((key) => {
                                    const value = money(key);

                                    return value ? (
                                        <div
                                            key={key}
                                            className="flex justify-between gap-3"
                                        >
                                            <dt className="text-muted-foreground">
                                                {t(
                                                    `storefront_profit.cod.${key}`,
                                                )}
                                            </dt>
                                            <dd className="tabular-nums">
                                                {value.formatted}
                                            </dd>
                                        </div>
                                    ) : null;
                                })}
                                {profit && (
                                    <div className="flex justify-between gap-3 border-t pt-1.5 font-semibold">
                                        <dt>
                                            {t(
                                                'storefront_profit.cod.partner_profit',
                                            )}
                                        </dt>
                                        <dd className="tabular-nums">
                                            {profit.formatted}
                                        </dd>
                                    </div>
                                )}
                                {owes && !isZeroDecimal(owes.amount) && (
                                    <div className="text-danger flex justify-between gap-3 font-medium">
                                        <dt>
                                            {t(
                                                'storefront_profit.cod.partner_owes',
                                            )}
                                        </dt>
                                        <dd className="tabular-nums">
                                            {owes.formatted}
                                        </dd>
                                    </div>
                                )}
                            </dl>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton
                            processing={form.processing}
                            disabled={answer?.valid === false}
                        >
                            {t('storefront_profit.cod.save')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
