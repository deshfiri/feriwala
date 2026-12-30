import { Head } from '@inertiajs/react';
import { ArrowLeft } from '@/components/icons';
import BackLink from '@/components/back-link';
import {
    BillingDocument,
    DocumentActions,
    type BillingDocumentData,
} from '@/components/billing-document';
import PageContainer from '@/components/page-container';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { index, pdf, print } from '@/routes/admin/supplier-purchase-invoices';
import type { PurchaseInvoiceRow } from '@/pages/supplier/purchase-invoices/index';

/**
 * A vendor's purchase invoice, for staff (D131, release 4): the same document the PDF and the
 * print page draw, with both a click away.
 */
export default function AdminSupplierPurchaseInvoiceShow({
    invoice,
    document,
}: {
    invoice: PurchaseInvoiceRow;
    document: BillingDocumentData;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={invoice.number} />

            <h1 className="sr-only">{invoice.number}</h1>

            <PageContainer>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button asChild variant="ghost" size="sm" className="-ml-2">
                        <BackLink href={index()}>
                            <ArrowLeft aria-hidden="true" />
                            {t('supplier.purchase_invoices.back')}
                        </BackLink>
                    </Button>

                    <DocumentActions
                        printUrl={print.url(invoice.id, {
                            query: { autoprint: 1 },
                        })}
                        pdfUrl={pdf(invoice.id).url}
                        number={invoice.number}
                    />
                </div>

                <BillingDocument document={document} />
            </PageContainer>
        </>
    );
}

AdminSupplierPurchaseInvoiceShow.layout = {
    breadcrumbs: [{ title: 'nav.supplier_purchase_invoices', href: index() }],
};
