import { useState } from 'react';
import {
    Download,
    Eye,
    FileText,
    Hash,
    Image as ImageIcon,
} from '@/components/icons';
import BatchReview, { RevealableValue } from '@/components/kyc/batch-review';
import DocumentViewer from '@/components/kyc/document-viewer';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { KycBatchForReview } from '@/types';

export type SubmittedDocument = {
    id: string;
    label: string | null;
    original_name: string;
    size_bytes: number | null;
    image: boolean;
};

/** One typed answer, as its masked preview and where to reveal it. */
export type KycFact = {
    label: string;
    preview: string | null;
    requirement: string;
    slot: string;
    /** A number staff typed in by hand (D134): its own recorded reveal route. */
    url?: string;
    /** When staff typed it in. */
    entered_at?: number | null;
} | null;

/** What the account page's cards take from the round (D130). */
export type KycFacts = {
    id_document: string | null;
    id_number: KycFact;
    date_of_birth: string | null;
    trade_licence_number: KycFact;
    tin_number: KycFact;
    bin_number: KycFact;
};

export type SubmittedKyc = {
    round: string;
    submitted_at: string | null;
    batch: KycBatchForReview | null;
    facts: KycFacts;
    /** The home address given with the documents; a partner's only. */
    address?: {
        text: string | null;
        hidden: KycFact;
        documents: SubmittedDocument[];
        can_open: boolean;
    } | null;
    documents: SubmittedDocument[];
    fields: { label: string | null; value: string }[];
};

const formatSize = (bytes: number): string =>
    bytes < 1024 ? `${bytes} B` : `${Math.round(bytes / 1024)} KB`;

/**
 * Everything a partner or a vendor sent for verification, on their account
 * page (D130): the review page's own groups, read-only, so a document opens
 * and downloads the same way and a secret value is revealed only on request,
 * each one recorded by the server. Deciding stays on the review page.
 */
export default function SubmittedKycSection({
    submitted,
    documentUrl,
    downloadUrl,
    revealUrl,
}: {
    submitted: SubmittedKyc | null;
    documentUrl: (documentId: string) => string;
    downloadUrl: (documentId: string) => string;
    /** Reveals one typed value in full; needs the round it belongs to. */
    revealUrl: (round: string, requirement: string, slot: string) => string;
}) {
    const { t } = useTranslation();

    if (submitted === null) {
        return (
            <SectionCard title={t('account.profile_edit.submitted.title')}>
                <p className="text-muted-foreground text-sm">
                    {t('account.profile_edit.submitted.empty')}
                </p>
            </SectionCard>
        );
    }

    if (submitted.batch) {
        return (
            <BatchReview
                readOnly
                batch={submitted.batch}
                verdictUrl=""
                documentUrl={documentUrl}
                downloadUrl={downloadUrl}
                revealUrl={(requirement, slot) =>
                    revealUrl(submitted.round, requirement, slot)
                }
            />
        );
    }

    // A round from before batches: its documents and typed details as listed.
    return (
        <SectionCard
            title={t('account.profile_edit.submitted.title')}
            contentClassName="p-0"
        >
            <ul className="divide-border divide-y">
                {submitted.fields.map((field, index) => (
                    <li
                        key={`field-${index}`}
                        className="flex items-center gap-3 px-4 py-3 sm:px-5"
                    >
                        <span className="bg-muted text-muted-foreground grid size-10 shrink-0 place-items-center rounded-lg border">
                            <Hash className="size-5" aria-hidden="true" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium">
                                {field.label ??
                                    t('account.profile_edit.not_provided')}
                            </p>
                            <p className="text-sm tabular-nums">
                                {field.value ||
                                    t('account.profile_edit.not_provided')}
                            </p>
                        </div>
                    </li>
                ))}
                {submitted.documents.map((document) => (
                    <DocumentRow
                        key={document.id}
                        document={document}
                        url={documentUrl(document.id)}
                        download={downloadUrl(document.id)}
                    />
                ))}
            </ul>
        </SectionCard>
    );
}

function DocumentRow({
    document,
    url,
    download,
}: {
    document: SubmittedDocument;
    url: string;
    download: string;
}) {
    const { t } = useTranslation();
    const [viewing, setViewing] = useState(false);
    const title = document.label ?? document.original_name;
    const description = [
        document.original_name,
        document.size_bytes !== null ? formatSize(document.size_bytes) : null,
    ]
        .filter(Boolean)
        .join(' · ');

    return (
        <li className="flex flex-wrap items-center gap-3 px-4 py-3 sm:px-5">
            <span className="bg-muted text-muted-foreground grid size-10 shrink-0 place-items-center rounded-lg border">
                {document.image ? (
                    <ImageIcon className="size-5" aria-hidden="true" />
                ) : (
                    <FileText className="size-5" aria-hidden="true" />
                )}
            </span>
            <div className="min-w-0 flex-1 basis-40">
                <p className="text-sm font-medium">{title}</p>
                <p className="text-muted-foreground truncate text-sm">
                    {description}
                </p>
            </div>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setViewing(true)}
            >
                <Eye className="size-4" aria-hidden="true" />
                {t('kyc.detail.view')}
            </Button>
            <Button variant="outline" size="sm" asChild>
                <a href={download} download>
                    <Download className="size-4" aria-hidden="true" />
                    {t('kyc.detail.download')}
                </a>
            </Button>
            <DocumentViewer
                open={viewing}
                onClose={() => setViewing(false)}
                title={title}
                description={description}
                image={document.image}
                url={url}
            />
        </li>
    );
}

/**
 * A number from the round on a details card (D130): "Not provided" until it
 * is given, then its masked preview with "Show full value" for those allowed.
 */
export function KycFactValue({
    fact,
    fallback,
    allowed,
    url,
}: {
    fact: KycFact | undefined;
    /** What the record itself holds, shown when the round has nothing. */
    fallback?: string | null;
    allowed: boolean;
    url: (requirement: string, slot: string) => string;
}) {
    const { t } = useTranslation();

    if (fact?.preview) {
        const own = fact.url;

        return (
            <RevealableValue
                // A number changed since it was shown in full is hidden again.
                key={`${fact.requirement}|${fact.preview}|${fact.entered_at ?? ''}`}
                requirement={fact.requirement}
                slot={fact.slot}
                preview={fact.preview}
                allowed={allowed}
                url={own ? () => own : url}
            />
        );
    }

    return fallback ? (
        <span>{fallback}</span>
    ) : (
        <span className="text-muted-foreground">
            {t('account.profile_edit.not_provided')}
        </span>
    );
}
