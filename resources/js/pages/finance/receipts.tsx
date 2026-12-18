import { Head, Link } from '@inertiajs/react';
import { ReceiptText } from 'lucide-react';
import { DocumentActions } from '@/components/billing-document';
import DataTable from '@/components/data-table/data-table';
import {
    DocumentDateRange,
    FinanceDocumentsFrame,
    type BillingFigures,
    type DocumentFilters,
} from '@/components/finance-documents';
import NativeSelect from '@/components/forms/native-select';
import MoneyAmount from '@/components/money-amount';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import {
    pdf as receiptPdf,
    print as receiptPrint,
    show as receiptShow,
} from '@/routes/subscription/receipts';
import type { Money } from '@/lib/money';
import type { Column, Paginator } from '@/types';

export type ReceiptRow = {
    id: string;
    number: string;
    purpose: string;
    amount: Money;
    paid_at: string;
    is_sandbox: boolean;
    refunded_total: Money | null;
};

type Props = {
    receipts: Paginator<ReceiptRow>;
    filters: DocumentFilters;
    figures: BillingFigures;
};

/**
 * Proof of what this account has paid (§26.4), the second tab of Invoices and
 * receipts.
 *
 * Not the invoice list. An invoice says what was owed and exists before anybody
 * pays; a receipt exists only because money arrived, which is why nothing
 * unsettled appears here at all.
 */
export default function Receipts({ receipts, filters, figures }: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: ['receipts', 'filters'] });
    const date = (value: string) => new Date(value).toLocaleDateString(locale);
    const filtered = Object.values(filters).some(Boolean);

    // A sandbox payment must never look like proof of real money, so it says
    // so wherever it appears.
    const flags = (receipt: ReceiptRow) => (
        <div className="flex flex-wrap items-center gap-1.5">
            {receipt.is_sandbox && (
                <StatusPill
                    tone="warning"
                    label={t('package.receipts.sandbox')}
                />
            )}
            {receipt.refunded_total ? (
                <StatusPill
                    tone="neutral"
                    label={t('package.receipts.refunded')}
                />
            ) : (
                <StatusPill tone="success" label={t('package.receipts.paid')} />
            )}
        </div>
    );
    const actions = (receipt: ReceiptRow) => (
        <DocumentActions
            compact
            printUrl={receiptPrint.url(receipt.id, {
                query: { autoprint: 1 },
            })}
            pdfUrl={receiptPdf(receipt.id).url}
            number={receipt.number}
        />
    );

    const columns: Column<ReceiptRow>[] = [
        {
            key: 'number',
            header: t('package.document.receipt'),
            priority: 'primary',
            cell: (receipt) => (
                <Link
                    href={receiptShow(receipt.id)}
                    className="font-medium hover:underline"
                >
                    {receipt.number}
                </Link>
            ),
        },
        {
            key: 'purpose',
            header: t('package.documents.purpose'),
            cell: (receipt) => receipt.purpose,
        },
        {
            key: 'paid',
            header: t('package.receipts.paid_on'),
            cell: (receipt) => (
                <span className="whitespace-nowrap">
                    {date(receipt.paid_at)}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('package.invoices.status'),
            priority: 'primary',
            cell: flags,
        },
        {
            key: 'amount',
            header: t('package.invoices.total'),
            align: 'end',
            cell: (receipt) => <MoneyAmount amount={receipt.amount} />,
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
            <Head title={t('package.receipts.title')} />

            <FinanceDocumentsFrame current="receipts" figures={figures}>
                <DataTable
                    columns={columns}
                    paginator={receipts}
                    rowKey={(receipt) => receipt.id}
                    caption={t('package.receipts.title')}
                    searchPlaceholder={t('package.documents.search_receipts')}
                    onlyReload={['receipts', 'filters']}
                    activeFilters={
                        [filters.status, filters.from, filters.to].filter(
                            Boolean,
                        ).length
                    }
                    filters={
                        <>
                            <NativeSelect
                                size="sm"
                                aria-label={t('package.invoices.status')}
                                value={filters.status ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'status',
                                        event.target.value || undefined,
                                    )
                                }
                                className="w-auto min-w-36"
                                data-test="receipt-status-filter"
                            >
                                <option value="">
                                    {t('package.documents.all')}
                                </option>
                                <option value="refunded">
                                    {t('package.receipts.refunds')}
                                </option>
                            </NativeSelect>
                            <DocumentDateRange
                                filters={filters}
                                setFilter={setFilter}
                            />
                        </>
                    }
                    renderCard={(receipt) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-2">
                                <Link
                                    href={receiptShow(receipt.id)}
                                    className="font-medium"
                                >
                                    {receipt.number}
                                </Link>
                                {flags(receipt)}
                            </div>
                            <p className="text-muted-foreground text-sm">
                                {receipt.purpose} · {date(receipt.paid_at)}
                            </p>
                            <div className="flex items-center justify-between gap-2">
                                <MoneyAmount amount={receipt.amount} />
                                {actions(receipt)}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={ReceiptText}
                            title={t(
                                filtered
                                    ? 'package.documents.no_match'
                                    : 'package.receipts.empty',
                            )}
                            description={t(
                                filtered
                                    ? 'common.table.no_results'
                                    : 'package.receipts.empty_help',
                            )}
                        />
                    }
                />
            </FinanceDocumentsFrame>
        </>
    );
}
