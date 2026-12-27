import { Head, Link } from '@inertiajs/react';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import {
    PayableBreakdownList,
    PayableProgress,
    type PayableBreakdown,
} from '@/components/supplier/payable-breakdown';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index } from '@/routes/supplier/payables';
import { show as purchaseInvoice } from '@/routes/supplier/purchase-invoices';

type Payable = {
    id: string;
    reference: string;
    order_reference: string;
    product_name: string;
    variant_label: string | null;
    quantity: number;
    supplier_rate: Money;
    breakdown: PayableBreakdown;
    status: string;
    status_label: string;
    status_tone: string;
    paid_on_approval: boolean;
    approved_quantity: number;
    purchase_invoice: { id: string; number: string } | null;
    delivered_at: string | null;
    payment_settled_at: string | null;
    eligible_at: string | null;
    settled_at: string | null;
    created_at: string;
    reversals: {
        kind: string;
        kind_label: string;
        quantity: number;
        amount: Money;
        reason: string;
        created_at: string;
    }[];
    history: {
        previous_status: string | null;
        new_status: string;
        reason: string | null;
        changed_at: string;
    }[];
};

export default function SupplierPayableShow({ payable }: { payable: Payable }) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={payable.reference} />

            <PageContainer width="narrow">
                <PageHeader
                    title={payable.product_name}
                    description={`${payable.reference} · ${payable.order_reference}`}
                    back={{
                        href: index(),
                        label: t('supplier.nav.payables'),
                    }}
                    meta={
                        <StatusPill
                            tone={payable.status_tone as never}
                            label={payable.status_label}
                        />
                    }
                    actions={
                        payable.purchase_invoice && (
                            <Button variant="outline" asChild>
                                <Link
                                    href={purchaseInvoice(
                                        payable.purchase_invoice.id,
                                    )}
                                >
                                    {t('supplier.purchase_invoices.view')}
                                </Link>
                            </Button>
                        )
                    }
                />

                <SectionCard title={t('supplier.payables.amount')}>
                    <PayableBreakdownList
                        breakdown={payable.breakdown}
                        quantity={payable.quantity}
                        rate={payable.supplier_rate}
                    />
                    <PayableProgress payable={payable} className="mt-4" />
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
                                </li>
                            ))}
                        </ul>
                    </SectionCard>
                )}

                {/* Nothing has happened yet: no empty history. */}
                {payable.history.length > 0 && (
                    <SectionCard title={t('supplier.payables.history')}>
                        <ol className="divide-border divide-y text-sm">
                            {payable.history.map((change, position) => (
                                <li
                                    key={position}
                                    className="py-2 first:pt-0 last:pb-0"
                                >
                                    <div className="flex flex-wrap justify-between gap-2">
                                        <span>{change.new_status}</span>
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
                )}
            </PageContainer>
        </>
    );
}
