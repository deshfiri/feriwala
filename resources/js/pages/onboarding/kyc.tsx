import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowRight, History } from '@/components/icons';
import SubmitButton from '@/components/forms/submit-button';
import BatchKycForm from '@/components/kyc/batch-form';
import {
    IssuingCountryChoice,
    KycHeader,
    KycPrivacy,
    KycWithTeam,
    type KycSentItem,
} from '@/components/kyc/kyc-page-parts';
import KycRequirementList, {
    outstandingRequirements,
    type KycRequirement,
} from '@/components/kyc/requirement-list';
import Notice from '@/components/notice';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PageContainer from '@/components/page-container';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { history as kycHistory } from '@/routes/kyc';
import { show as documentShow } from '@/routes/kyc/documents';
import * as evidence from '@/routes/kyc/evidence';
import type { KycBatch } from '@/types';

type Requirement = KycRequirement;

type Submission = {
    id: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    is_editable: boolean;
    deadline_at: string | null;
    issuing_country?: string | null;
};

/** Banij asked a trading partner to verify again: what for, and by when. */
type VerifyAgain = {
    instructions: string | null;
    deadline_at: string | null;
};

/**
 * The applicant's KYC form (§7).
 *
 * Each requirement saves on its own. A KYC form can carry six documents, and
 * making someone re-pick all of them because the last was too large is the
 * fastest way to lose them at the most fragile point of signing up.
 */
export default function KycForm({
    submission,
    requirements,
    feedback,
    group_feedback = {},
    batch = null,
    issuing_countries = [],
    verify_again = null,
}: {
    /** Set when Banij asked this (already trading) partner to verify again. */
    verify_again?: VerifyAgain | null;
    submission: Submission;
    requirements: Requirement[];
    feedback: string | null;
    /** The same, by the group each part of it is about. */
    group_feedback?: Record<string, string[]>;
    /** Set for a round on a batch version (D30); null keeps the flat form. */
    batch?: KycBatch | null;
    /** Every country, for the document's issuing country (D39). */
    issuing_countries?: { value: string; label: string }[];
}) {
    const { t, locale } = useTranslation();
    const [country, setCountry] = useState(submission.issuing_country ?? 'BD');

    const outstanding = outstandingRequirements(requirements);

    // The next step, once the documents are sent: straight on, rather than
    // back to the status page first.
    const next = usePage().props.onboarding?.action ?? null;

    // What was sent, a row per verification: its name and the documents in
    // it, the selfie with the identity documents.
    const selfieWith = batch?.selfie?.slot.current
        ? (
              batch.groups.find((group) => group.kind === 'identity') ??
              batch.groups[0]
          )?.key
        : undefined;
    const sentItems: KycSentItem[] = batch
        ? batch.groups.map((group) => ({
              key: group.key,
              name: group.name,
              kind: group.kind,
              detail: [
                  ...group.options
                      .filter((option) => option.chosen)
                      .map((option) => option.name),
                  ...(group.key === selfieWith
                      ? [t('kyc.batch.selfie_label')]
                      : []),
              ].join(' · '),
          }))
        : requirements.map((requirement) => ({
              key: requirement.key,
              name: requirement.name,
          }));

    // Which country issued the document (D39): saved on its own, as soon as
    // it is chosen, at the top of the identity group.
    const saveCountry = (value: string) => {
        setCountry(value);
        router.put(
            '/kyc/issuing-country',
            { issuing_country: value },
            { preserveScroll: true, preserveState: true },
        );
    };
    const issuingCountry =
        submission.is_editable && issuing_countries.length > 0 ? (
            <IssuingCountryChoice
                value={country}
                options={issuing_countries}
                onChange={saveCountry}
            />
        ) : null;

    return (
        <>
            <Head title={t('kyc.submission.page_title')} />

            {/* One column, wide enough for the groups' cards side by side,
                never the whole width of a large screen. */}
            <PageContainer width="form">
                <OnboardingSteps />
                <KycHeader
                    title={t('kyc.submission.title')}
                    description={
                        verify_again
                            ? t('kyc.submission.help_again')
                            : t('kyc.submission.help')
                    }
                    status={
                        // Still being filled in says nothing worth a pill
                        // (Project Owner, 2026-12-23: "remove this draft").
                        submission.status !== 'draft' && (
                            <StatusPill
                                tone={submission.status_tone}
                                label={submission.status_label}
                            />
                        )
                    }
                    controls={
                        // Reachable from the form rather than only from a menu:
                        // "what did they ask me last time" arises here, while the
                        // applicant is looking at a round they were sent back from.
                        <Button asChild variant="outline" size="sm">
                            <Link href={kycHistory()}>
                                <History aria-hidden="true" />
                                <span className="hidden sm:inline">
                                    {t('kyc.submission.view_history')}
                                </span>
                                <span className="sm:hidden">
                                    {t('kyc.submission.history_short')}
                                </span>
                            </Link>
                        </Button>
                    }
                />

                {/* Asked again by Banij: why, and by when, before the form. */}
                {verify_again && submission.is_editable && (
                    <Notice
                        tone="info"
                        title={t('kyc.submission.verify_again_title')}
                        data-test="kyc-verify-again"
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
                {feedback &&
                    (submission.is_editable
                        ? !batch
                        : submission.status === 'rejected') && (
                        <Notice
                            tone="warning"
                            role="alert"
                            title={t('kyc.submission.feedback_title')}
                        >
                            <p className="whitespace-pre-line">{feedback}</p>
                        </Notice>
                    )}

                {!submission.is_editable ? (
                    <KycWithTeam
                        description={t('kyc.submission.with_team_description')}
                        items={sentItems}
                        status={
                            <StatusPill
                                tone={submission.status_tone}
                                label={submission.status_label}
                            />
                        }
                        action={
                            next ? (
                                <Button asChild className="w-full sm:w-auto">
                                    <Link href={next.url}>
                                        {next.label}
                                        <ArrowRight
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                </Button>
                            ) : (
                                <Button
                                    asChild
                                    variant="outline"
                                    className="w-full sm:w-auto"
                                >
                                    <Link href="/onboarding">
                                        {t('kyc.submission.back_to_status')}
                                    </Link>
                                </Button>
                            )
                        }
                    />
                ) : batch ? (
                    <BatchKycForm
                        batch={batch}
                        feedback={group_feedback}
                        identityLead={issuingCountry}
                        endpoints={{
                            file: evidence.file.url(),
                            value: evidence.value.url(),
                            remove: evidence.remove.url(),
                            choose: evidence.choose.url(),
                            deselect: evidence.deselect.url(),
                            submit: '/kyc/submit',
                            preview: (id) => documentShow.url(id),
                        }}
                    />
                ) : (
                    <>
                        {issuingCountry && (
                            <SectionCard>{issuingCountry}</SectionCard>
                        )}
                        {/* Every batch that applies, on one form: the applicant
                            completes them all and submits once. */}
                        <KycRequirementList
                            requirements={requirements}
                            documentUrl="/kyc/documents"
                        />

                        <Form
                            action="/kyc/submit"
                            method="post"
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
                                                    .map((r) => r.name)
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
                                        {t('kyc.submission.submit')}
                                    </SubmitButton>
                                </>
                            )}
                        </Form>
                    </>
                )}
                {/* Why the documents are safe to send: said while they are
                    being sent, not after. */}
                {submission.is_editable && <KycPrivacy />}
            </PageContainer>
        </>
    );
}
