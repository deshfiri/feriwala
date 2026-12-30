import { Head, Link } from '@inertiajs/react';
import { ReceiptText } from '@/components/icons';
import { DocumentActions } from '@/components/billing-document';
import DataTable from '@/components/data-table/data-table';
import {
    DocumentDateRange,
    FinanceDocumentsFrame,
    type BillingFigures,
    type DocumentFilters,
} from '@/components/finance-documents';
import MoneyAmount from '@/components/money-amount';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import {
    pdf as invoicePdf,
    print as invoicePrint,
    show as invoiceShow,
} from '@/routes/subscription/invoices';
import type { Money } from '@/lib/money';
import type { Column, Paginator } from '@/types';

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
    invoices: Paginator<InvoiceRow>;
    filters: DocumentFilters;
    /** How many each state holds under the other filters. */
    counts: Record<string, number>;
    figures: BillingFigures;
};

/**
 * Invoices and package payment history (§8.2), the first tab of Invoices and
 * receipts.
 *
 * Paid or not is the column that matters, and it is never colour alone (§33.9):
 * the pill carries its own label. Whether an invoice has been paid comes from
 * its payment on the server, so the list cannot disagree with the money.
 */
export default function Invoices({
    invoices,
    filters,
    counts,
    figures,
}: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({
        only: ['invoices', 'filters', 'counts'],
    });
    const date = (value: string) => new Date(value).toLocaleDateString(locale);
    const filtered = Object.values(filters).some(Boolean);

    const paid = (invoice: InvoiceRow) => (
        <StatusPill
            tone={invoice.is_paid ? 'success' : 'warning'}
            label={t(
                invoice.is_paid
                    ? 'package.invoices.paid'
                    : 'package.invoices.unpaid',
            )}
        />
    );
    const actions = (invoice: InvoiceRow) => (
        <DocumentActions
            compact
            printUrl={invoicePrint.url(invoice.id, {
                query: { autoprint: 1 },
            })}
            pdfUrl={invoicePdf(invoice.id).url}
            number={invoice.number}
        />
    );

    const columns: Column<InvoiceRow>[] = [
        {
            key: 'number',
            header: t('package.invoices.number'),
            priority: 'primary',
            cell: (invoice) => (
                <Link
                    href={invoiceShow(invoice.id)}
                    className="font-medium hover:underline"
                >
                    {invoice.number}
                </Link>
            ),
        },
        {
            key: 'purpose',
            header: t('package.documents.purpose'),
            cell: (invoice) => invoice.purpose_label,
        },
        {
            key: 'issued',
            header: t('package.invoices.issued'),
            cell: (invoice) => (
                <span className="whitespace-nowrap">
                    {date(invoice.issued_at)}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('package.invoices.status'),
            priority: 'primary',
            cell: paid,
        },
        {
            key: 'total',
            header: t('package.invoices.total'),
            align: 'end',
            cell: (invoice) => <MoneyAmount amount={invoice.total} />,
        },
        {
            key: 'actions',
            header: t('package.document.view'),
            alwaysVisible: true,
            align: 'end',
            cell: actions,
        },
    ];

    return (
        <>
            <Head title={t('package.invoices.title')} />

            <FinanceDocumentsFrame
                current="invoices"
                figures={figures}
                states={[
                    { value: 'paid', label: t('package.invoices.paid') },
                    { value: 'unpaid', label: t('package.invoices.unpaid') },
                ]}
                counts={counts}
                status={filters.status}
                onStatus={(status) => setFilter('status', status)}
            >
                {(board) => (
                    <DataTable
                        board={board}
                        columns={columns}
                        paginator={invoices}
                        rowKey={(invoice) => invoice.id}
                        caption={t('package.invoices.title')}
                        searchPlaceholder={t('common.search.invoices')}
                        searchHelp={t('package.documents.search_invoices')}
                        onlyReload={['invoices', 'filters', 'counts']}
                        activeFilters={
                            [filters.from, filters.to].filter(Boolean).length
                        }
                        inlineFilters
                        filters={
                            <>
                                <DocumentDateRange
                                    filters={filters}
                                    setFilter={setFilter}
                                />
                            </>
                        }
                        renderCard={(invoice) => (
                            <div className="space-y-2">
                                <div className="flex items-start justify-between gap-2">
                                    <Link
                                        href={invoiceShow(invoice.id)}
                                        className="font-medium"
                                    >
                                        {invoice.number}
                                    </Link>
                                    {paid(invoice)}
                                </div>
                                <p className="text-muted-foreground text-sm">
                                    {invoice.purpose_label} ·{' '}
                                    {date(invoice.issued_at)}
                                </p>
                                <div className="flex items-center justify-between gap-2">
                                    <MoneyAmount amount={invoice.total} />
                                    {actions(invoice)}
                                </div>
                            </div>
                        )}
                        emptyState={
                            <EmptyState
                                icon={ReceiptText}
                                title={t(
                                    filtered
                                        ? 'package.documents.no_match'
                                        : 'package.invoices.empty_title',
                                )}
                                description={t(
                                    filtered
                                        ? 'common.table.no_results'
                                        : 'package.invoices.empty_description',
                                )}
                            />
                        }
                    />
                )}
            </FinanceDocumentsFrame>
        </>
    );
}
