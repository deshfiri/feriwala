import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * An invoice or receipt as the server laid it out
 * (App\Domain\Billing\Documents\BillingDocument): the same document the PDF
 * download draws, shown as a sheet of paper. Every figure arrives formatted;
 * nothing is added up here (§36.1).
 */
export type BillingDocumentData = {
    kind: 'invoice' | 'receipt';
    title: string;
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
    details: {
        label: string;
        value: string;
        mono: boolean;
        /** A page the value links to, such as the order an invoice is for. */
        href?: string;
    }[];
    lines: { label: string; value: string; deduction: boolean }[];
    totals: { label: string; value: string; grand: boolean }[];
    tax: { label: string; value: string }[];
    refunds: { label: string; value: string }[];
    notes: string[];
};

const toneClasses: Record<BillingDocumentData['status']['tone'], string> = {
    paid: 'bg-success-subtle text-success',
    due: 'bg-warning-subtle text-warning',
    refunded: 'bg-muted text-muted-foreground',
    test: 'bg-danger-subtle text-danger',
};

export function BillingDocument({
    document,
}: {
    document: BillingDocumentData;
}) {
    const { t } = useTranslation();
    const { issuer, customer } = document;

    const registrations = [
        issuer.bin && `${t('package.document.bin')}: ${issuer.bin}`,
        issuer.tin && `${t('package.document.tin')}: ${issuer.tin}`,
        issuer.trade_licence &&
            `${t('package.document.trade_licence')}: ${issuer.trade_licence}`,
    ].filter((line): line is string => Boolean(line));

    return (
        <article
            aria-label={`${document.title} ${document.number}`}
            className="bg-card text-card-foreground relative overflow-hidden rounded-2xl border shadow-sm"
        >
            <div className="bg-brand h-1.5" aria-hidden="true" />

            {document.is_sandbox && (
                <div
                    aria-hidden="true"
                    className="text-danger/10 pointer-events-none absolute inset-0 flex items-center justify-center text-6xl font-black tracking-widest select-none sm:text-7xl"
                    style={{ transform: 'rotate(-24deg)' }}
                >
                    {t('package.document.test_watermark')}
                </div>
            )}

            <div className="relative space-y-7 p-5 sm:p-8">
                {/* Head: who is billing, and what this is. */}
                <header className="flex flex-wrap items-start justify-between gap-4">
                    {issuer.logo ? (
                        <img
                            src={issuer.logo}
                            alt={issuer.trading_name}
                            className="h-10 max-w-44 object-contain object-left"
                        />
                    ) : (
                        <span className="text-xl font-bold">
                            {issuer.trading_name}
                        </span>
                    )}

                    <div className="text-right">
                        <p className="text-2xl font-bold tracking-[0.18em] uppercase sm:text-3xl">
                            {document.title}
                        </p>
                        <p className="text-muted-foreground mt-1 font-mono text-xs">
                            {document.number}
                        </p>
                        <span
                            className={cn(
                                'mt-2 inline-flex rounded-md px-2.5 py-0.5 text-xs font-semibold tracking-wide uppercase',
                                toneClasses[document.status.tone],
                            )}
                        >
                            {document.status.label}
                        </span>
                    </div>
                </header>

                {/* From and to. */}
                <div className="grid gap-6 border-t pt-6 sm:grid-cols-2">
                    <Party label={t('package.document.from')}>
                        <p className="text-foreground font-semibold">
                            {issuer.legal_name}
                        </p>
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
                        {issuer.phone && (
                            <p>
                                {t('package.document.phone')}: {issuer.phone}
                            </p>
                        )}
                        {issuer.email && (
                            <p>
                                {t('package.document.email')}: {issuer.email}
                            </p>
                        )}
                        {issuer.website && <p>{issuer.website}</p>}
                        {registrations.map((line) => (
                            <p key={line}>{line}</p>
                        ))}
                    </Party>

                    <Party
                        label={t(
                            document.kind === 'receipt'
                                ? 'package.document.received_from'
                                : 'package.document.billed_to',
                        )}
                    >
                        <p className="text-foreground font-semibold">
                            {customer.name}
                        </p>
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
                        {customer.phone && (
                            <p>
                                {t('package.document.phone')}: {customer.phone}
                            </p>
                        )}
                        {customer.email && (
                            <p>
                                {t('package.document.email')}: {customer.email}
                            </p>
                        )}
                    </Party>
                </div>

                {/* The facts of the document. */}
                <dl className="bg-brand-subtle/60 grid gap-x-6 gap-y-3 rounded-xl px-4 py-3.5 sm:grid-cols-3">
                    {document.details.map((detail) => (
                        <div key={detail.label} className="min-w-0">
                            <dt className="text-muted-foreground text-[11px] font-medium tracking-wide uppercase">
                                {detail.label}
                            </dt>
                            <dd
                                className={cn(
                                    'truncate text-sm font-semibold',
                                    detail.mono && 'font-mono text-xs',
                                )}
                            >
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

                {/* What it was for. */}
                <div className="overflow-hidden rounded-xl border">
                    <table className="w-full text-sm">
                        <thead className="bg-foreground text-background">
                            <tr>
                                <th
                                    scope="col"
                                    className="w-10 px-4 py-2.5 text-left text-[11px] font-semibold tracking-wider uppercase"
                                >
                                    #
                                </th>
                                <th
                                    scope="col"
                                    className="px-4 py-2.5 text-left text-[11px] font-semibold tracking-wider uppercase"
                                >
                                    {t('package.document.item')}
                                </th>
                                <th
                                    scope="col"
                                    className="px-4 py-2.5 text-right text-[11px] font-semibold tracking-wider uppercase"
                                >
                                    {t('package.document.amount')}
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {document.lines.map((line, index) => (
                                <tr
                                    key={`${line.label}-${index}`}
                                    className="even:bg-muted/40"
                                >
                                    <td className="text-muted-foreground px-4 py-2.5">
                                        {index + 1}
                                    </td>
                                    <td className="px-4 py-2.5">
                                        {line.label}
                                    </td>
                                    <td
                                        className={cn(
                                            'px-4 py-2.5 text-right tabular-nums',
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

                {/* Totals. */}
                <div className="flex justify-end">
                    <dl className="w-full max-w-sm overflow-hidden rounded-xl border text-sm">
                        {document.totals.map((total) => (
                            <div
                                key={total.label}
                                className={cn(
                                    'flex items-center justify-between gap-4 px-4 py-2',
                                    total.grand &&
                                        'bg-brand text-brand-foreground py-3 text-base font-semibold',
                                )}
                            >
                                <dt>{total.label}</dt>
                                <dd className="tabular-nums">{total.value}</dd>
                            </div>
                        ))}
                    </dl>
                </div>

                {document.tax.length > 0 && (
                    <SubList
                        title={t('package.document.tax_breakdown')}
                        rows={document.tax}
                    />
                )}

                {document.refunds.length > 0 && (
                    <SubList
                        title={t('package.document.refunds')}
                        rows={document.refunds}
                    />
                )}

                {[
                    ...document.notes,
                    ...(issuer.document_note ? [issuer.document_note] : []),
                ].map((note) => (
                    <p
                        key={note}
                        className="border-brand bg-muted/50 text-muted-foreground border-l-2 px-4 py-2.5 text-sm whitespace-pre-line"
                    >
                        {note}
                    </p>
                ))}

                <footer className="text-muted-foreground border-t pt-4 text-center text-xs">
                    <p>
                        <span className="text-foreground font-medium">
                            {issuer.legal_name}
                        </span>
                        {issuer.trading_as &&
                            ` · ${t('package.document.trading_as', { name: issuer.trading_as })}`}
                    </p>
                    <p className="mt-1">
                        {t('package.document.computer_generated')}
                    </p>
                </footer>
            </div>
        </article>
    );
}

function Party({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="text-muted-foreground space-y-0.5 text-sm">
            <p className="text-brand mb-1.5 text-[11px] font-semibold tracking-wider uppercase">
                {label}
            </p>
            {children}
        </div>
    );
}

function SubList({
    title,
    rows,
}: {
    title: string;
    rows: { label: string; value: string }[];
}) {
    return (
        <section className="space-y-2">
            <h2 className="text-brand text-[11px] font-semibold tracking-wider uppercase">
                {title}
            </h2>
            <dl className="divide-y rounded-xl border text-sm">
                {rows.map((row, index) => (
                    <div
                        key={`${row.label}-${index}`}
                        className="text-muted-foreground flex items-center justify-between gap-4 px-4 py-2"
                    >
                        <dt>{row.label}</dt>
                        <dd className="tabular-nums">{row.value}</dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}
