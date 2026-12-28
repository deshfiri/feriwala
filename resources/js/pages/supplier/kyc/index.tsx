import { Form, Head } from '@inertiajs/react';
import SubmitButton from '@/components/forms/submit-button';
import BatchKycForm from '@/components/kyc/batch-form';
import {
    KycHeader,
    KycPrivacy,
    KycWithTeam,
} from '@/components/kyc/kyc-page-parts';
import KycRequirementList, {
    outstandingRequirements,
    type KycRequirement,
} from '@/components/kyc/requirement-list';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import PagedList from '@/components/paged-list';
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
    group_feedback = {},
    verify_again = null,
}: {
    /** Set for a round on a batch version (D30); null keeps the flat form. */
    batch?: KycBatch | null;
    /** What staff wrote, by the group each part of it is about. */
    group_feedback?: Record<string, string[]>;
    supplier_status: string;
    /** Banij asked this active Vendor to verify part of it again (D114). */
    verify_again?: {
        instructions: string | null;
        deadline_at?: string | null;
    } | null;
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

            {/* One column, wide enough for the groups' cards side by side,
                never the whole width of a large screen. */}
            <PageContainer
                width={round.is_editable && batch ? 'form' : 'narrow'}
            >
                <KycHeader
                    title={t('supplier.kyc.title')}
                    description={t('supplier.kyc.description')}
                    status={
                        // Still being filled in says nothing worth a pill
                        // (Project Owner, 2026-12-23: "remove this draft").
                        round.status !== 'draft' && (
                            <StatusPill
                                tone={TONES[round.status] ?? 'neutral'}
                                label={round.status_label}
                            />
                        )
                    }
                />

                {/* Asked again by Banij: what for, before the form. */}
                {verify_again && round.is_editable && (
                    <Notice
                        tone="info"
                        title={t('kyc.submission.verify_again_title')}
                        data-test="supplier-kyc-verify-again"
                    >
                        {verify_again.instructions && (
                            <p className="whitespace-pre-line">
                                {verify_again.instructions}
                            </p>
                        )}
                        {verify_again.deadline_at && (
                            <p className="mt-1.5 font-medium">
                                {t('kyc.submission.verify_again_due', {
                                    date: new Date(
                                        verify_again.deadline_at,
                                    ).toLocaleDateString(locale, {
                                        dateStyle: 'medium',
                                    }),
                                })}
                            </p>
                        )}
                    </Notice>
                )}

                {/* On the grouped form it is inside the verification it is
                    about, never in the open (Project Owner, 2026-12-28). */}
                {round.decision_note &&
                    (round.is_editable
                        ? !batch
                        : round.status === 'rejected') && (
                        <Notice
                            tone="warning"
                            role="alert"
                            title={t('supplier.kyc.feedback')}
                        >
                            <p>{round.decision_note}</p>
                        </Notice>
                    )}

                {!round.is_editable ? (
                    <KycWithTeam description={t('supplier.kyc.locked')} />
                ) : batch ? (
                    <BatchKycForm
                        batch={batch}
                        feedback={group_feedback}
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
                            className="bg-card border-border flex flex-wrap items-center gap-4 rounded-xl border p-4 shadow-sm sm:p-5"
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
                        <PagedList
                            items={history.filter(
                                (item) => item.id !== round.id,
                            )}
                            pageKey="history_page"
                            bleed
                        >
                            {(rows) => (
                                <ul className="divide-border divide-y text-sm">
                                    {rows.map((item) => (
                                        <li
                                            key={item.id}
                                            className="flex flex-wrap justify-between gap-2 py-2"
                                        >
                                            <span>
                                                {item.submitted_at
                                                    ? new Date(
                                                          item.submitted_at,
                                                      ).toLocaleDateString(
                                                          locale,
                                                      )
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
                            )}
                        </PagedList>
                    </SectionCard>
                )}
                <KycPrivacy />
            </PageContainer>
        </>
    );
}
