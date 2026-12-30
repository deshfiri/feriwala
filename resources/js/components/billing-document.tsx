import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Download, Printer } from '@/components/icons';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';

/**
 * An invoice or receipt as the server laid it out
 * (App\Domain\Billing\Documents\BillingDocument): the on-screen twin of the
 * PDF (resources/views/billing/document.blade.php) — same parts, same order,
 * same words — so what someone reads here is what they download and print.
 * Every figure arrives formatted; nothing is added up here (§36.1).
 */
export type BillingDocumentData = {
    kind: 'invoice' | 'receipt' | 'settlement' | 'purchase_invoice';
    title: string;
    number_label: string;
    number: string;
    status: { label: string; tone: 'paid' | 'due' | 'refunded' | 'test' };
    is_sandbox: boolean;
    issuer: {
        legal_name: string;
        trading_name: string;
        trading_as: string | null;
        address: string | null;
        phone: string | null;
        email: string | null;
        website: string | null;
        bin: string | null;
        tin: string | null;
        trade_licence: string | null;
        document_note: string | null;
        logo: string | null;
        accent: string;
    };
    customer: {
        name: string;
        contact: string | null;
        email: string | null;
        phone: string | null;
        address: string[];
    };
    customer_label: string;
    /** The key facts, shown four across under the heading. */
    meta: Fact[];
    /** Everything else worth knowing, beside the customer. */
    details: (Fact & {
        /** A page the value links to, such as the order an invoice is for. */
        href?: string;
    })[];
    currency: string;
    lines: { label: string; value: string; deduction: boolean }[];
    totals: { label: string; value: string; grand: boolean }[];
    grand_total: string;
    amount_in_words: string;
    tax: { label: string; base: string; value: string }[];
    refunds: { label: string; value: string }[];
    notes: string[];
    thanks: string | null;
    generated_at: string;
};

type Fact = { label: string; value: string; mono: boolean };

const statusTones: Record<BillingDocumentData['status']['tone'], StatusTone> = {
    paid: 'success',
    due: 'warning',
    refunded: 'neutral',
    test: 'danger',
};

export function BillingDocument({
    document,
}: {
    document: BillingDocumentData;
}) {
    const { t } = useTranslation();
    const { issuer, customer } = document;

    const contact = [issuer.phone, issuer.email, issuer.website].filter(
        (line): line is string => Boolean(line),
    );

    const registrations = [
        issuer.bin && `${t('package.document.bin')} ${issuer.bin}`,
        issuer.tin && `${t('package.document.tin')} ${issuer.tin}`,
        issuer.trade_licence &&
            `${t('package.document.trade_licence')} ${issuer.trade_licence}`,
    ].filter((line): line is string => Boolean(line));

    const notes = [
        ...document.notes,
        ...(issuer.document_note ? [issuer.document_note] : []),
    ];

    const firstAfterGrand =
        document.totals.findIndex((total) => total.grand) + 1;

    return (
        <article
            aria-label={`${document.title} ${document.number}`}
            className="bg-card text-card-foreground relative overflow-hidden rounded-xl border text-sm shadow-sm"
        >
            {document.is_sandbox && (
                <div
                    aria-hidden="true"
                    className="text-danger/10 pointer-events-none absolute inset-0 flex items-center justify-center text-5xl font-bold tracking-widest select-none sm:text-7xl"
                    style={{ transform: 'rotate(-24deg)' }}
                >
                    {t('package.document.test_watermark')}
                </div>
            )}

            <div className="relative space-y-4 p-4 sm:p-6">
                {/* Head: who issued it, and what it is. */}
                <header className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0 space-y-0.5">
                        {issuer.logo && (
                            <img
                                src={issuer.logo}
                                alt={issuer.trading_name}
                                className="mb-2 h-6 max-w-40 object-contain object-left"
                            />
                        )}
                        <p className="text-foreground font-semibold">
                            {issuer.legal_name}
                        </p>
                        <div className="text-muted-foreground space-y-0.5 text-xs">
                            {issuer.trading_as && (
                                <p>
                                    {t('package.document.trading_as', {
                                        name: issuer.trading_as,
                                    })}
                                </p>
                            )}
                            {issuer.address && (
                                <p className="whitespace-pre-line">
                                    {issuer.address}
                                </p>
                            )}
                            {contact.length > 0 && (
                                <p>{contact.join('  ·  ')}</p>
                            )}
                            {registrations.length > 0 && (
                                <p>{registrations.join('  ·  ')}</p>
                            )}
                        </div>
                    </div>

                    <div className="space-y-1 sm:text-right">
                        <p className="text-brand text-xl font-medium tracking-wide uppercase">
                            {document.title}
                        </p>
                        <p className="text-sm">
                            <span className="text-muted-foreground">
                                {document.number_label}
                            </span>{' '}
                            <span className="font-medium break-all">
                                {document.number}
                            </span>
                        </p>
                        <StatusPill
                            tone={statusTones[document.status.tone]}
                            label={document.status.label}
                        />
                    </div>
                </header>

                {/* The key facts. */}
                <dl className="bg-muted/40 grid grid-cols-2 gap-x-4 gap-y-2 rounded-lg border px-4 py-2 lg:grid-cols-4">
                    {document.meta.map((fact) => (
                        <div key={fact.label} className="min-w-0">
                            <dt className="text-muted-foreground text-2xs tracking-wide uppercase">
                                {fact.label}
                            </dt>
                            <dd className="font-semibold break-words">
                                {fact.value}
                            </dd>
                        </div>
                    ))}
                </dl>

                {/* Who it is for, and the rest of the details. */}
                <div className="grid gap-4 sm:grid-cols-2 sm:gap-6">
                    <section className="min-w-0">
                        <Heading>{document.customer_label}</Heading>
                        <p className="text-foreground mt-1 font-semibold">
                            {customer.name}
                        </p>
                        <div className="text-muted-foreground space-y-0.5">
                            {customer.contact && (
                                <p>
                                    {t('package.document.attention', {
                                        name: customer.contact,
                                    })}
                                </p>
                            )}
                            {customer.address.map((line) => (
                                <p key={line}>{line}</p>
                            ))}
                            {customer.phone && <p>{customer.phone}</p>}
                            {customer.email && (
                                <p className="break-all">{customer.email}</p>
                            )}
                        </div>
                    </section>

                    <section className="min-w-0 sm:border-l sm:pl-6">
                        <Heading>{t('package.document.details')}</Heading>
                        <dl className="mt-1 space-y-1">
                            {document.details.map((detail) => (
                                <div
                                    key={detail.label}
                                    className="grid grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-3"
                                >
                                    <dt className="text-muted-foreground">
                                        {detail.label}
                                    </dt>
                                    <dd className="font-medium break-all">
                                        {detail.href ? (
                                            <Link
                                                href={detail.href}
                                                className="underline underline-offset-4"
                                            >
                                                {detail.value}
                                            </Link>
                                        ) : (
                                            detail.value
                                        )}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                </div>

                {/* What it was for. Fits a 360px phone whole; narrower
                    than that it scrolls inside its own box. */}
                <div className="-mx-4 overflow-x-auto sm:mx-0">
                    <table className="w-full min-w-[20rem]">
                        <thead>
                            <tr className="bg-brand-subtle text-brand border-brand-border border-b">
                                <th
                                    scope="col"
                                    className="text-2xs w-10 px-3 py-1.5 text-left font-medium tracking-wider uppercase sm:pl-3"
                                >
                                    #
                                </th>
                                <th
                                    scope="col"
                                    className="text-2xs px-3 py-1.5 text-left font-medium tracking-wider uppercase"
                                >
                                    {t('package.document.item')}
                                </th>
                                <th
                                    scope="col"
                                    className="text-2xs px-3 py-1.5 text-right font-medium tracking-wider uppercase"
                                >
                                    {t('package.document.amount_in', {
                                        currency: document.currency,
                                    })}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {document.lines.map((line, index) => (
                                <tr
                                    key={`${line.label}-${index}`}
                                    className="border-b"
                                >
                                    <td className="text-muted-foreground px-3 py-1.5">
                                        {index + 1}
                                    </td>
                                    <td className="px-3 py-1.5">
                                        {line.label}
                                    </td>
                                    <td
                                        className={cn(
                                            'px-3 py-2 text-right whitespace-nowrap tabular-nums',
                                            line.deduction && 'text-success',
                                        )}
                                    >
                                        {line.value}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                {/* The total in words beside the totals. */}
                <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,20rem)] sm:gap-6">
                    <section className="order-2 sm:order-1">
                        <Heading>
                            {t('package.document.amount_in_words')}
                        </Heading>
                        <p className="mt-1">{document.amount_in_words}</p>
                    </section>

                    <dl className="bg-brand-subtle border-brand-border order-1 rounded-lg border px-4 py-2 sm:order-2">
                        {document.totals.map((total, index) => (
                            <div
                                key={total.label}
                                className={cn(
                                    'flex items-center justify-between gap-4 py-1',
                                    total.grand &&
                                        'text-foreground border-brand-border py-2 font-semibold',
                                    total.grand && index > 0 && 'border-t',
                                    !total.grand &&
                                        index >= firstAfterGrand &&
                                        firstAfterGrand > 0 &&
                                        'text-muted-foreground',
                                    index === firstAfterGrand &&
                                        firstAfterGrand > 0 &&
                                        'border-brand-border border-t pt-2',
                                )}
                            >
                                <dt>{total.label}</dt>
                                <dd className="tabular-nums">
                                    {total.grand ? (
                                        <>
                                            <span className="text-muted-foreground mr-1 text-xs font-normal">
                                                {document.currency}
                                            </span>
                                            <span className="text-lg">
                                                {total.value}
                                            </span>
                                        </>
                                    ) : (
                                        total.value
                                    )}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </div>

                {document.tax.length > 0 && (
                    <section>
                        <Heading>{t('package.document.tax_breakdown')}</Heading>
                        <div className="-mx-4 mt-1 overflow-x-auto sm:mx-0">
                            <table className="w-full min-w-[20rem] text-xs">
                                <thead>
                                    <tr className="text-muted-foreground border-b">
                                        <th className="text-2xs px-3 py-1.5 text-left font-normal tracking-wide uppercase">
                                            {t('package.document.tax')}
                                        </th>
                                        <th className="text-2xs px-3 py-1.5 text-right font-normal tracking-wide uppercase">
                                            {t(
                                                'package.document.taxable_value',
                                            )}
                                        </th>
                                        <th className="text-2xs px-3 py-1.5 text-right font-normal tracking-wide uppercase">
                                            {t('package.document.tax_amount')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {document.tax.map((charge, index) => (
                                        <tr
                                            key={`${charge.label}-${index}`}
                                            className="border-b"
                                        >
                                            <td className="px-3 py-1.5">
                                                {charge.label}
                                            </td>
                                            <td className="px-3 py-1.5 text-right tabular-nums">
                                                {charge.base}
                                            </td>
                                            <td className="px-3 py-1.5 text-right tabular-nums">
                                                {charge.value}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                )}

                {document.refunds.length > 0 && (
                    <section>
                        <Heading>{t('package.document.refunds')}</Heading>
                        <dl className="mt-1 text-xs">
                            {document.refunds.map((refund, index) => (
                                <div
                                    key={`${refund.label}-${index}`}
                                    className="flex justify-between gap-4 border-b px-3 py-1.5"
                                >
                                    <dt>{refund.label}</dt>
                                    <dd className="tabular-nums">
                                        {refund.value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </section>
                )}

                {notes.map((note) => (
                    <p
                        key={note}
                        className="border-brand bg-muted/40 text-muted-foreground border-l-2 px-3 py-2 text-xs whitespace-pre-line"
                    >
                        {note}
                    </p>
                ))}

                {document.thanks && (
                    <p className="text-muted-foreground">{document.thanks}</p>
                )}

                <footer className="text-muted-foreground flex flex-col gap-1 border-t pt-3 text-xs sm:flex-row sm:justify-between sm:gap-6">
                    <div>
                        <p className="text-foreground font-medium">
                            {issuer.trading_as
                                ? t('package.document.brand_of', {
                                      brand: issuer.trading_as,
                                      company: issuer.legal_name,
                                  })
                                : issuer.legal_name}
                        </p>
                        <p>{t('package.document.computer_generated')}</p>
                    </div>
                    <p className="shrink-0 sm:text-right">
                        {t('package.document.generated_at', {
                            at: document.generated_at,
                        })}
                    </p>
                </footer>
            </div>
        </article>
    );
}

function Heading({ children }: { children: ReactNode }) {
    return (
        <h2 className="text-brand text-2xs font-medium tracking-wider uppercase">
            {children}
        </h2>
    );
}

/**
 * Print and Download PDF, the same on every invoice and receipt — on its own
 * page and against each row of the lists — and the same as an order's invoice.
 *
 * Print opens the document's print page in a new tab: Banij's print panel above
 * the paper (paper size, copies), with the browser's print dialog straight away.
 * Download PDF saves the PDF file and nothing else; it carries no `download`
 * attribute, so a response that is not a PDF — a signed-out session, an error
 * page — opens as a page instead of being saved as an `.html` file.
 */
export function DocumentActions({
    printUrl,
    pdfUrl,
    number,
    compact = false,
}: {
    /** The print page, already asked to open the print dialog (`autoprint`). */
    printUrl: string;
    pdfUrl: string;
    number: string;
    compact?: boolean;
}) {
    const { t } = useTranslation();
    // Worded, on a phone the two share a row of their own (the back link
    // above them takes the line it sits on).
    const iconOnly = compact ? 'size-8 shrink-0' : 'max-sm:flex-1';

    return (
        <div
            className={cn(
                'flex shrink-0 items-center gap-2',
                !compact && 'max-sm:w-full',
            )}
        >
            <Button
                asChild
                variant="outline"
                size={compact ? 'icon' : 'sm'}
                className={iconOnly}
            >
                <a
                    href={printUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    aria-label={`${t('package.document.print')} ${number}`}
                    title={t('package.document.print')}
                >
                    <Printer aria-hidden="true" />
                    {!compact && t('package.document.print')}
                </a>
            </Button>
            <Button
                asChild
                variant={compact ? 'outline' : 'default'}
                size={compact ? 'icon' : 'sm'}
                className={iconOnly}
            >
                <a
                    href={pdfUrl}
                    aria-label={`${t('package.document.download_pdf')} ${number}`}
                    title={t('package.document.download_pdf')}
                >
                    <Download aria-hidden="true" />
                    {!compact && t('package.document.download_pdf')}
                </a>
            </Button>
        </div>
    );
}
