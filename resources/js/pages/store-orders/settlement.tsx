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

type Props = {
    order: { id: string; reference: string };
    /** The statement laid out as a document, the same one the PDF draws. */
    document: BillingDocumentData;
    urls: { back: string; pdf: string; print: string };
};

/**
 * A delivered storefront order's settlement statement: what the customer
 * paid, what Banij kept, and the Partner's profit — as the server froze it,
 * the same document the PDF and the print page draw.
 */
export default function StoreOrderSettlement({ order, document, urls }: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head
                title={`${t('storefront_profit.statement.title')} · ${order.reference}`}
            />

            <h1 className="sr-only">
                {t('storefront_profit.statement.title')}
            </h1>

            <PageContainer>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button asChild variant="ghost" size="sm" className="-ml-2">
                        <BackLink href={urls.back}>
                            <ArrowLeft aria-hidden="true" />
                            {order.reference}
                        </BackLink>
                    </Button>

                    <DocumentActions
                        printUrl={urls.print}
                        pdfUrl={urls.pdf}
                        number={order.reference}
                    />
                </div>

                <BillingDocument document={document} />
            </PageContainer>
        </>
    );
}
