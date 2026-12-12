import { Form, Head } from '@inertiajs/react';
import { CheckCircle2, ShieldCheck } from 'lucide-react';
import SubmitButton from '@/components/forms/submit-button';
import BatchKycForm from '@/components/kyc/batch-form';
import KycRequirementList, {
    outstandingRequirements,
    type KycRequirement,
} from '@/components/kyc/requirement-list';
import PageContainer from '@/components/page-container';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { submit } from '@/routes/supplier/kyc';
import { store } from '@/routes/supplier/kyc/documents';
import { show as ownDocument } from '@/routes/supplier/kyc/documents';
import * as evidence from '@/routes/supplier/kyc/evidence';
import type { KycBatch } from '@/types';

type Round = {
    id: string;
    status: string;
    status_label: string;
    is_editable: boolean;
    decision_note: string | null;
    submitted_at: string | null;
    documents: {
        id: string;
        type: string;
        label: string;
        original_name: string;
        size_bytes: number;
        mime_type: string;
    }[];
};

const TONES: Record<string, StatusTone> = {
    approved: 'success',
    rejected: 'danger',
    correction_required: 'warning',
    under_review: 'info',
    submitted: 'info',
    draft: 'neutral',
};

export default function SupplierKyc({
    round,
    history,
    requirements,
    batch = null,
}: {
    /** Set for a round on a batch version (D30); null keeps the flat form. */
    batch?: KycBatch | null;
    supplier_status: string;
    round: Round;
    history: {
        id: string;
        submitted_at: string | null;
        status: string;
        status_label: string;
        reviewed_at: string | null;
        decision_note: string | null;
    }[];
    /** The simple list, in the shape the partner's cards take (`uploaded` filled in here). */
    requirements: Omit<KycRequirement, 'uploaded'>[];
}) {
    const { t, locale } = useTranslation();

    // The simple list's cards are the partner's: each says what was uploaded.
    const cards: KycRequirement[] = requirements.map((requirement) => {
        const document = round.documents.find(
            (one) => one.type === requirement.key,
        );

        return {
            ...requirement,
            uploaded: document
                ? {
                      name: document.original_name,
                      size_bytes: document.size_bytes,
                  }
                : null,
        };
    });
    const outstanding = outstandingRequirements(cards);

    return (
        <>
            <Head title={t('supplier.kyc.title')} />

            {/* The checklist form has a progress panel beside it: give it room. */}
            <PageContainer
                width={round.is_editable && batch ? undefined : 'narrow'}
            >
                <header className="space-y-2">
                    <div className="flex flex-wrap items-center gap-3">
                        <h1 className="text-xl font-semibold tracking-tight">
                            {t('supplier.kyc.title')}
                        </h1>
                        <StatusPill
                            tone={TONES[round.status] ?? 'neutral'}
                            label={round.status_label}
                        />
                    </div>
                    <p className="text-muted-foreground text-sm">
                        {t('supplier.kyc.description')}
                    </p>
                </header>

                {/* Why the documents are safe to send, as on a partner's form. */}
                <p className="text-muted-foreground bg-muted flex items-start gap-2 rounded-lg p-3 text-xs">
                    <ShieldCheck
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>{t('kyc.submission.privacy')}</span>
                </p>

                {round.decision_note && (
                    <section
                        className="bg-warning-subtle border-warning/30 space-y-1 rounded-lg border p-4"
                        role="alert"
                    >
                        <p className="text-sm font-semibold">
                            {t('supplier.kyc.feedback')}
                        </p>
                        <p className="text-ink-2 text-sm">
                            {round.decision_note}
                        </p>
                    </section>
                )}

                {!round.is_editable ? (
                    <section className="bg-card border-border space-y-3 rounded-xl border p-5 text-center shadow-sm">
                        <CheckCircle2
                            className="text-success mx-auto size-6"
                            aria-hidden="true"
                        />
                        <p className="text-sm font-medium">
                            {t('kyc.submission.with_team_title')}
                        </p>
                        <p className="text-muted-foreground text-sm">
                            {t('supplier.kyc.locked')}
                        </p>
                    </section>
                ) : batch ? (
                    <BatchKycForm
                        batch={batch}
                        endpoints={{
                            file: evidence.file.url(),
                            value: evidence.value.url(),
                            remove: evidence.remove.url(),
                            choose: evidence.choose.url(),
                            deselect: evidence.deselect.url(),
                            submit: submit.url(),
                            preview: (id) => ownDocument.url(id),
                        }}
                    />
                ) : (
                    <>
                        <KycRequirementList
                            requirements={cards}
                            documentUrl={store.url()}
                        />

                        <Form
                            {...submit.form()}
                            className="bg-card border-border flex flex-wrap items-center gap-4 rounded-xl border p-5 shadow-sm"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="min-w-0 flex-1 space-y-1">
                                        <p className="text-sm font-medium">
                                            {outstanding.length === 0
                                                ? t(
                                                      'kyc.submission.all_provided',
                                                  )
                                                : t(
                                                      'kyc.submission.still_needed',
                                                      {
                                                          count: outstanding.length,
                                                      },
                                                  )}
                                        </p>
                                        {errors.submission && (
                                            <p className="text-danger text-xs font-medium">
                                                {errors.submission}
                                            </p>
                                        )}
                                        {outstanding.length > 0 && (
                                            <p className="text-muted-foreground text-xs">
                                                {outstanding
                                                    .map((one) => one.name)
                                                    .join(', ')}
                                            </p>
                                        )}
                                    </div>

                                    <SubmitButton
                                        processing={processing}
                                        processingLabel={t(
                                            'kyc.submission.submitting',
                                        )}
                                        disabled={outstanding.length > 0}
                                    >
                                        {t('supplier.kyc.submit')}
                                    </SubmitButton>
                                </>
                            )}
                        </Form>
                    </>
                )}

                {history.length > 1 && (
                    <SectionCard title={t('supplier.kyc.history')}>
                        <ul className="divide-border divide-y text-sm">
                            {history
                                .filter((item) => item.id !== round.id)
                                .map((item) => (
                                    <li
                                        key={item.id}
                                        className="flex flex-wrap justify-between gap-2 py-2"
                                    >
                                        <span>
                                            {item.submitted_at
                                                ? new Date(
                                                      item.submitted_at,
                                                  ).toLocaleDateString(locale)
                                                : t('supplier.kyc.entry')}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {item.status_label}
                                        </span>
                                        {item.decision_note && (
                                            <p className="w-full">
                                                {item.decision_note}
                                            </p>
                                        )}
                                    </li>
                                ))}
                        </ul>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}
