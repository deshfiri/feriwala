import { Form, Head, Link, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import SupplierPayableController from '@/actions/App/Http/Controllers/Admin/SupplierPayableController';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import Textarea from '@/components/forms/textarea';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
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
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index } from '@/routes/admin/supplier-payables';
import { show as purchaseInvoice } from '@/routes/admin/supplier-purchase-invoices';
import { uuid } from '@/lib/uuid';

type Payable = {
    id: string;
    reference: string;
    supplier: string;
    order_reference: string;
    product_name: string;
    variant_label: string | null;
    quantity: number;
    supplier_rate: Money;
    gross_amount: Money;
    net_amount: Money;
    status: string;
    status_label: string;
    status_tone: string;
    paid_on_approval: boolean;
    approved_quantity: number;
    purchase_invoice: { id: string; number: string } | null;
    left_quantity: number;
    delivered_at: string | null;
    payment_settled_at: string | null;
    eligible_at: string | null;
    settled_at: string | null;
    settlement_reference: string | null;
    created_at: string;
    reversals: {
        kind: string;
        kind_label: string;
        quantity: number;
        amount: Money;
        reason: string;
        wallet_reference: string | null;
        created_at: string;
    }[];
    history: {
        previous_status: string | null;
        new_status: string;
        reason: string | null;
        changed_by: string | null;
        changed_at: string;
    }[];
};

export default function AdminSupplierPayableShow({
    payable,
    can,
}: {
    payable: Payable;
    can: { settle: boolean; claim: boolean; cancel: boolean };
}) {
    const { t, locale } = useTranslation();
    const [claiming, setClaiming] = useState(false);
    const [cancelling, setCancelling] = useState(false);

    return (
        <>
            <Head title={payable.reference} />

            <PageContainer>
                <PageHeader
                    title={`${payable.product_name}${payable.variant_label ? ` · ${payable.variant_label}` : ''}`}
                    description={`${payable.reference} · ${payable.supplier} · ${payable.order_reference}`}
                    back={{
                        href: index(),
                        label: t('supplier.admin.suppliers.back'),
                    }}
                    actions={
                        <>
                            {payable.purchase_invoice && (
                                <Button variant="outline" asChild>
                                    <Link
                                        href={purchaseInvoice(
                                            payable.purchase_invoice.id,
                                        )}
                                    >
                                        {t('supplier.purchase_invoices.view')}
                                    </Link>
                                </Button>
                            )}
                            {can.cancel && (
                                <Button
                                    variant="outline"
                                    onClick={() => setCancelling(true)}
                                >
                                    {t('supplier.admin.payables.cancel.title')}
                                </Button>
                            )}
                            {can.claim && (
                                <Button
                                    variant="outline"
                                    onClick={() => setClaiming(true)}
                                >
                                    {t('supplier.admin.payables.claim.title')}
                                </Button>
                            )}
                            <StatusPill
                                tone={payable.status_tone as never}
                                label={payable.status_label}
                            />
                        </>
                    }
                />

                {payable.status === 'eligible' && can.settle && (
                    <SectionCard title={t('supplier.payables.settled_at')}>
                        <Form
                            {...SupplierPayableController.settle.form(
                                payable.id,
                            )}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing, errors }) => (
                                <>
                                    <p className="text-muted-foreground mb-3 text-sm">
                                        {t(
                                            'supplier.admin.payables.settle_confirm',
                                        )}
                                    </p>
                                    <ConfirmButton
                                        type="submit"
                                        disabled={processing}
                                        confirm={{
                                            description: (
                                                <>
                                                    {t(
                                                        'supplier.admin.payables.settle_confirm',
                                                    )}{' '}
                                                    <span className="text-foreground font-medium">
                                                        {payable.reference} ·{' '}
                                                        <MoneyAmount
                                                            amount={
                                                                payable.net_amount
                                                            }
                                                        />
                                                    </span>
                                                </>
                                            ),
                                            confirmLabel: t(
                                                'supplier.admin.payables.settle',
                                            ),
                                        }}
                                    >
                                        {processing && <Spinner />}
                                        {t('supplier.admin.payables.settle')}
                                    </ConfirmButton>
                                    {errors.settlement && (
                                        <p className="text-destructive mt-2 text-sm">
                                            {errors.settlement}
                                        </p>
                                    )}
                                </>
                            )}
                        </Form>
                    </SectionCard>
                )}

                {payable.settled_at && (
                    <SectionCard title={t('supplier.payables.settled_at')}>
                        <p className="text-sm">
                            {new Date(payable.settled_at).toLocaleString(
                                locale,
                            )}
                        </p>
                        <p className="text-muted-foreground font-mono text-xs">
                            {t('supplier.payables.settlement_reference')}:{' '}
                            {payable.settlement_reference}
                        </p>
                    </SectionCard>
                )}

                <SectionCard
                    title={t('supplier.admin.payables.columns.amount')}
                >
                    <dl className="grid gap-4 text-sm sm:grid-cols-4">
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t(
                                    'supplier.admin.allocations.columns.quantity',
                                )}
                            </dt>
                            <dd>{payable.quantity.toLocaleString(locale)}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t(
                                    'supplier.admin.offers.columns.supplier_rate',
                                )}
                            </dt>
                            <dd>
                                <MoneyAmount amount={payable.supplier_rate} />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.payables.gross_amount')}
                            </dt>
                            <dd>
                                <MoneyAmount
                                    amount={payable.gross_amount}
                                    size="large"
                                />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.payables.net_amount')}
                            </dt>
                            <dd>
                                <MoneyAmount
                                    amount={payable.net_amount}
                                    size="large"
                                />
                            </dd>
                        </div>
                    </dl>
                    <p className="text-muted-foreground mt-4 text-sm">
                        {payable.paid_on_approval ? (
                            <>
                                {t('supplier.payables.paid_on_approval')}
                                {' · '}
                                {payable.eligible_at
                                    ? t('supplier.payables.approved_units', {
                                          approved: String(
                                              payable.approved_quantity,
                                          ),
                                          quantity: String(payable.quantity),
                                      })
                                    : t('supplier.payables.awaiting_approval')}
                            </>
                        ) : (
                            <>
                                {payable.delivered_at
                                    ? t('supplier.payables.delivered')
                                    : t('supplier.payables.awaiting_delivery')}
                                {' · '}
                                {payable.payment_settled_at
                                    ? t('supplier.payables.payment_settled')
                                    : t('supplier.payables.awaiting_payment')}
                            </>
                        )}
                    </p>
                </SectionCard>

                {payable.reversals.length > 0 && (
                    <SectionCard title={t('supplier.payables.reversals')}>
                        <ul className="divide-border divide-y text-sm">
                            {payable.reversals.map((reversal, position) => (
                                <li
                                    key={position}
                                    className="space-y-0.5 py-2 first:pt-0 last:pb-0"
                                >
                                    <div className="flex flex-wrap justify-between gap-2">
                                        <span className="flex items-center gap-2">
                                            <MoneyAmount
                                                amount={reversal.amount}
                                                direction="debit"
                                            />
                                            <span className="text-muted-foreground">
                                                {reversal.kind_label} ·{' '}
                                                {reversal.quantity.toLocaleString(
                                                    locale,
                                                )}
                                            </span>
                                        </span>
                                        <span className="text-muted-foreground text-xs">
                                            {new Date(
                                                reversal.created_at,
                                            ).toLocaleDateString(locale)}
                                        </span>
                                    </div>
                                    <p className="text-muted-foreground">
                                        {reversal.reason}
                                    </p>
                                    {reversal.wallet_reference && (
                                        <p className="text-muted-foreground font-mono text-xs">
                                            {t(
                                                'supplier.payables.wallet_reference',
                                            )}
                                            : {reversal.wallet_reference}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </SectionCard>
                )}

                <SectionCard title={t('supplier.payables.history')}>
                    <ol className="divide-border divide-y text-sm">
                        {payable.history.map((change, position) => (
                            <li
                                key={position}
                                className="py-2 first:pt-0 last:pb-0"
                            >
                                <div className="flex flex-wrap justify-between gap-2">
                                    <span>
                                        {change.new_status} ·{' '}
                                        {change.changed_by ?? '—'}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        {new Date(
                                            change.changed_at,
                                        ).toLocaleString(locale)}
                                    </span>
                                </div>
                                {change.reason && (
                                    <p className="text-muted-foreground">
                                        {change.reason}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ol>
                </SectionCard>
            </PageContainer>

            {can.cancel && (
                <CancelPayableDialog
                    open={cancelling}
                    onOpenChange={setCancelling}
                    payableId={payable.id}
                />
            )}

            {can.claim && (
                <ClaimBackDialog
                    open={claiming}
                    onOpenChange={setClaiming}
                    payableId={payable.id}
                    left={payable.left_quantity}
                />
            )}
        </>
    );
}

function ClaimBackDialog({
    open,
    onOpenChange,
    payableId,
    left,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    payableId: string;
    left: number;
}) {
    const { t } = useTranslation();
    const form = useForm({
        quantity: '1',
        reason: '',
        request_key: uuid(),
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.submit(SupplierPayableController.claim(payableId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                form.setData('request_key', uuid());
                onOpenChange(false);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('supplier.admin.payables.claim.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('supplier.admin.payables.claim.help')}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-4">
                    <FormField
                        label={t('supplier.admin.payables.claim.quantity')}
                        error={form.errors.quantity}
                        required
                    >
                        {(field) => (
                            <Input
                                {...field}
                                type="number"
                                min={1}
                                max={left}
                                value={form.data.quantity}
                                onChange={(e) =>
                                    form.setData('quantity', e.target.value)
                                }
                                required
                            />
                        )}
                    </FormField>
                    <FormField
                        label={t('supplier.admin.payables.claim.reason')}
                        error={form.errors.reason}
                        required
                    >
                        {(field) => (
                            <Textarea
                                {...field}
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
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton processing={form.processing}>
                            {t('supplier.admin.payables.claim.save')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function CancelPayableDialog({
    open,
    onOpenChange,
    payableId,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    payableId: string;
}) {
    const { t } = useTranslation();
    const form = useForm({ reason: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.submit(SupplierPayableController.cancel(payableId), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onOpenChange(false);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('supplier.admin.payables.cancel.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('supplier.admin.payables.cancel.help')}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-4">
                    <FormField
                        label={t('supplier.admin.payables.cancel.reason')}
                        error={form.errors.reason}
                        required
                    >
                        {(field) => (
                            <Textarea
                                {...field}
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
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton
                            processing={form.processing}
                            variant="destructive"
                        >
                            {t('supplier.admin.payables.cancel.save')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

AdminSupplierPayableShow.layout = {
    breadcrumbs: [{ title: 'nav.supplier_payables', href: index() }],
};
