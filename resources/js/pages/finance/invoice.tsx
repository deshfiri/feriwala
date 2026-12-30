import { Head } from '@inertiajs/react';
import { ArrowLeft } from '@/components/icons';
import {
    BillingDocument,
    DocumentActions,
    type BillingDocumentData,
} from '@/components/billing-document';
import BackLink from '@/components/back-link';
import PageContainer from '@/components/page-container';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import {
    index as invoiceIndex,
    pdf as invoicePdf,
    print as invoicePrint,
} from '@/routes/subscription/invoices';
import type { Money } from '@/lib/money';
import type { InvoiceRow } from './invoices';

type Props = {
    invoice: InvoiceRow & {
        /** The wholesale order this invoice records the sale of (P4-11). */
        order?: { id: string; reference: string } | null;
        subtotal: Money;
        lines: {
            type: string;
            label: string;
            amount: Money;
            is_deduction: boolean;
        }[];
        /** Per rate, as it was on the day (D19). */
        tax: {
            label: string;
            rate: string;
            is_inclusive: boolean;
            net: Money;
            tax: Money;
        }[];
    };
    /** The invoice laid out as a document, the same one the PDF draws. */
    document: BillingDocumentData;
};

/**
 * One invoice, issued by Banij's company and itemised (§8.2, §9), with a PDF
 * copy to download.
 *
 * The lines are the ones stored at issue, labels included — a fee renamed since
 * must not retitle a line on a document somebody already has. Nothing is
 * computed here; every figure arrives calculated (§36.1). An unpaid invoice
 * says so plainly, on screen and on paper.
 */
export default function Invoice({ invoice, document }: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={invoice.number} />

            <h1 className="sr-only">{invoice.number}</h1>

            <PageContainer>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button asChild variant="ghost" size="sm" className="-ml-2">
                        <BackLink href={invoiceIndex()}>
                            <ArrowLeft aria-hidden="true" />
                            {t('package.invoices.back')}
                        </BackLink>
                    </Button>

                    <DocumentActions
                        printUrl={invoicePrint.url(invoice.id, {
                            query: { autoprint: 1 },
                        })}
                        pdfUrl={invoicePdf(invoice.id).url}
                        number={invoice.number}
                    />
                </div>

                <BillingDocument document={document} />
            </PageContainer>
        </>
    );
}
