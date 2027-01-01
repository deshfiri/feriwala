import { useState } from 'react';
import { DetailItem } from '@/components/detail-list';
import { Eye } from '@/components/icons';
import DocumentViewer from '@/components/kyc/document-viewer';
import {
    KycFactValue,
    type KycFacts,
    type SubmittedDocument,
    type SubmittedKyc,
} from '@/components/kyc/submitted-kyc';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { evidenceValue } from '@/routes/admin/kyc';
import { show as kycDocument } from '@/routes/kyc/documents';

type Revealing = {
    /** The round the numbers are read from, for the recorded reveal. */
    round: string | null | undefined;
    allowed: boolean;
};

const revealUrl =
    (round: Revealing['round']) => (requirement: string, slot: string) =>
        evidenceValue.url(round ?? '', { query: { requirement, slot } });

/** The identity document's number, on the Personal details card (D130). */
export function KycPersonalId({
    facts,
    round,
    allowed,
}: Revealing & { facts: KycFacts | null | undefined }) {
    const { t } = useTranslation();

    return (
        <DetailItem
            label={
                facts?.id_number?.label ??
                t('account.profile_edit.facts.id_number')
            }
        >
            <KycFactValue
                fact={facts?.id_number}
                allowed={allowed}
                url={revealUrl(round)}
            />
        </DetailItem>
    );
}

/** The licence and tax numbers, on the Business details card (D130). */
export function KycBusinessNumbers({
    facts,
    round,
    allowed,
}: Revealing & { facts: KycFacts | null | undefined }) {
    const { t } = useTranslation();

    return (
        <>
            {(
                [
                    ['trade_licence', facts?.trade_licence_number],
                    ['tin', facts?.tin_number],
                    ['bin', facts?.bin_number],
                ] as const
            ).map(([key, fact]) => (
                <DetailItem
                    key={key}
                    label={t(`account.profile_edit.facts.${key}`)}
                >
                    <KycFactValue
                        fact={fact}
                        allowed={allowed}
                        url={revealUrl(round)}
                    />
                </DetailItem>
            ))}
        </>
    );
}

/**
 * The home address given for verification: as typed, as the document that
 * proves it, or both. `recorded` is the one on the account itself, which
 * comes first.
 */
export function KycAddress({
    address,
    recorded,
    round,
    allowed,
}: Revealing & {
    address: SubmittedKyc['address'];
    recorded: string[];
}) {
    const text = recorded.length > 0 ? recorded.join(', ') : address?.text;
    const documents = address?.documents ?? [];

    return (
        <span className="flex flex-col items-start gap-1">
            {text ? (
                <span>{text}</span>
            ) : (
                (address?.hidden || documents.length === 0) && (
                    <KycFactValue
                        fact={address?.hidden ?? null}
                        allowed={allowed}
                        url={revealUrl(round)}
                    />
                )
            )}
            {documents.map((document) => (
                <AddressDocument
                    key={document.id}
                    document={document}
                    canOpen={address?.can_open ?? false}
                />
            ))}
        </span>
    );
}

function AddressDocument({
    document,
    canOpen,
}: {
    document: SubmittedDocument;
    canOpen: boolean;
}) {
    const { t } = useTranslation();
    const [viewing, setViewing] = useState(false);
    const title = document.label ?? document.original_name;

    return (
        <span className="flex flex-wrap items-center gap-2">
            <span>{title}</span>
            {canOpen && (
                <>
                    <Button
                        type="button"
                        variant="link"
                        size="sm"
                        className="h-auto p-0"
                        aria-label={`${t('kyc.detail.view')}: ${title}`}
                        onClick={() => setViewing(true)}
                    >
                        <Eye className="size-4" aria-hidden="true" />
                        {t('kyc.detail.view')}
                    </Button>
                    <DocumentViewer
                        open={viewing}
                        onClose={() => setViewing(false)}
                        title={title}
                        description={document.original_name}
                        image={document.image}
                        url={kycDocument.url(document.id)}
                    />
                </>
            )}
        </span>
    );
}
