import { Head, Link } from '@inertiajs/react';
import { ReceiptText } from 'lucide-react';
import Heading from '@/components/heading';
import MoneyAmount from '@/components/money-amount';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { DocumentActions } from '@/components/billing-document';
import { useTranslation } from '@/hooks/use-translation';
import {
    pdf as invoicePdf,
    print as invoicePrint,
    show as invoiceShow,
} from '@/routes/subscription/invoices';
import type { Money } from '@/lib/money';

export type InvoiceRow = {
    id: string;
    number: string;
    purpose: string;
    purpose_label: string;
    total: Money;
    issued_at: string;
    is_paid: boolean;
    payment_reference: string | null;
    payment_status: string | null;
    paid_at: string | null;
};

type Props = {
    invoices: {
        data: InvoiceRow[];
        current_page: number;
        last_page: number;
        total: number;
    };
};

/**
 * Invoices and package payment history (§8.2).
 *
 * Paid or not is the column that matters, and it is never colour alone (§33.9):
 * the pill carries its own label. Whether an invoice has been paid comes from
 * its payment on the server, so the list cannot disagree with the money.
 */
export default function Invoices({ invoices }: Props) {
    const { t, locale } = useTranslation();

    const date = (value: string) => new Date(value).toLocaleDateString(locale);

    return (
        <>
            <Head title={t('package.invoices.title')} />

            <h1 className="sr-only">{t('package.invoices.title')}</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('package.invoices.title')}
                    description={t('package.invoices.description')}
                />

                {invoices.data.length === 0 ? (
                    <EmptyState
                        icon={ReceiptText}
                        title={t('package.invoices.empty_title')}
                        description={t('package.invoices.empty_description')}
                    />
                ) : (
                    <ul className="bg-card divide-border divide-y overflow-hidden rounded-xl border">
                        {invoices.data.map((invoice) => (
                            <li
                                key={invoice.id}
                                className="hover:bg-muted/50 flex items-center gap-2 pr-3 transition-colors"
                            >
                                {/* The row opens the invoice; Print and Download sit beside it. */}
                                <Link
                                    href={invoiceShow(invoice.id)}
                                    aria-label={`${t('package.document.view')} ${invoice.number}`}
                                    className="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-3 px-4 py-3"
                                >
                                    <div className="min-w-0 space-y-0.5">
                                        <p className="text-sm font-medium">
                                            {invoice.number}
                                        </p>
                                        <p className="text-muted-foreground text-sm">
                                            {invoice.purpose_label} ·{' '}
                                            {date(invoice.issued_at)}
                                        </p>
                                    </div>

                                    <div className="flex items-center gap-3">
                                        <StatusPill
                                            tone={
                                                invoice.is_paid
                                                    ? 'success'
                                                    : 'warning'
                                            }
                                            label={t(
                                                invoice.is_paid
                                                    ? 'package.invoices.paid'
                                                    : 'package.invoices.unpaid',
                                            )}
                                        />

                                        <MoneyAmount amount={invoice.total} />
                                    </div>
                                </Link>

                                <DocumentActions
                                    compact
                                    printUrl={invoicePrint.url(invoice.id, {
                                        query: { autoprint: 1 },
                                    })}
                                    pdfUrl={invoicePdf(invoice.id).url}
                                    number={invoice.number}
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
