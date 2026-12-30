import { Head } from '@inertiajs/react';
import { ArrowLeft } from '@/components/icons';
import {
    BillingDocument,
    DocumentActions,
    type BillingDocumentData,
} from '@/components/billing-document';
import BackLink from '@/components/back-link';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import {
    index as receiptIndex,
    pdf as receiptPdf,
    print as receiptPrint,
} from '@/routes/subscription/receipts';
import type { Money } from '@/lib/money';

type Props = {
    receipt: {
        id: string;
        number: string;
        payment_reference: string;
        purpose: string;
        paid_at: string;
        lines: {
            type: string;
            label: string;
            amount: Money;
            is_deduction: boolean;
        }[];
        amount: Money;
        /** What the provider settled, when it differed from what was charged. */
        settled: Money | null;
        gateway: string;
        is_sandbox: boolean;
        gateway_reference: string | null;
        refunds: { amount: Money; processed_at: string | null }[];
        refunded_total: Money | null;
    };
    /** The receipt laid out as a document, the same one the PDF draws. */
    document: BillingDocumentData;
};

/**
 * One receipt (§26.4), issued by Banij's company, with a PDF copy to download.
 *
 * Everything here came from a column a server-to-server verification wrote.
 * Nothing is computed in the browser and nothing arrived from a redirect
 * (§36.1) — a receipt is the document somebody keeps for their accounts, and it
 * must not be able to say something the platform never confirmed.
 *
 * What is absent is the other half of the point: no signatures, no provider
 * payloads, no internal notes. The provider's transaction reference is here
 * because a dispute needs it; nothing else about the exchange is.
 */
export default function Receipt({ receipt, document }: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={receipt.number} />

            <h1 className="sr-only">{receipt.number}</h1>

            <PageContainer>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button asChild variant="ghost" size="sm" className="-ml-2">
                        <BackLink href={receiptIndex()}>
                            <ArrowLeft aria-hidden="true" />
                            {t('package.receipts.back')}
                        </BackLink>
                    </Button>

                    <DocumentActions
                        printUrl={receiptPrint.url(receipt.id, {
                            query: { autoprint: 1 },
                        })}
                        pdfUrl={receiptPdf(receipt.id).url}
                        number={receipt.number}
                    />
                </div>

                {/*
                    A sandbox payment moved no real money. The document carries
                    a watermark too; this says it in words before anything else.
                */}
                {receipt.is_sandbox && (
                    <Notice tone="warning">
                        {t('package.receipts.sandbox_notice')}
                    </Notice>
                )}

                <BillingDocument document={document} />
            </PageContainer>
        </>
    );
}
