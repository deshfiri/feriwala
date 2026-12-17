import { Form, Head, Link, router } from '@inertiajs/react';
import { History } from 'lucide-react';
import { useState } from 'react';
import CountryPicker from '@/components/forms/country-picker';
import SubmitButton from '@/components/forms/submit-button';
import BatchKycForm from '@/components/kyc/batch-form';
import { KycPrivacy, KycWithTeam } from '@/components/kyc/kyc-page-parts';
import KycRequirementList, {
    outstandingRequirements,
    type KycRequirement,
} from '@/components/kyc/requirement-list';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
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
    batch = null,
    issuing_countries = [],
}: {
    submission: Submission;
    requirements: Requirement[];
    feedback: string | null;
    /** Set for a round on a batch version (D30); null keeps the flat form. */
    batch?: KycBatch | null;
    /** Every country, for the document's issuing country (D39). */
    issuing_countries?: { value: string; label: string }[];
}) {
    const { t } = useTranslation();
    const [country, setCountry] = useState(submission.issuing_country ?? 'BD');

    const outstanding = outstandingRequirements(requirements);

    // Which country issued the document (D39): saved on its own, as soon as it
    // is chosen. A searchable list with flags, not a dropdown of 250 names.
    const issuingCountry =
        submission.is_editable && issuing_countries.length > 0 ? (
            <SectionCard
                title={t('kyc.submission.issuing_country')}
                description={t('kyc.submission.issuing_country_help')}
            >
                <div className="max-w-sm" data-test="kyc-issuing-country">
                    <CountryPicker
                        name="issuing_country"
                        label={t('kyc.submission.issuing_country')}
                        value={country}
                        options={issuing_countries}
                        onChange={(value) => {
                            setCountry(value);
                            router.put(
                                '/kyc/issuing-country',
                                { issuing_country: value },
                                { preserveScroll: true, preserveState: true },
                            );
                        }}
                    />
                </div>
            </SectionCard>
        ) : null;

    return (
        <>
            <Head title={t('kyc.submission.page_title')} />

            {/* The checklist form has a progress panel beside it: a centred column
                with room for both, never the whole width of a large screen. */}
            <PageContainer
                width={submission.is_editable && batch ? 'form' : 'narrow'}
            >
                <PageHeader
                    title={t('kyc.submission.title')}
                    description={t('kyc.submission.help')}
                    meta={
                        <StatusPill
                            tone={submission.status_tone}
                            label={submission.status_label}
                        />
                    }
                    actions={
                        // Reachable from the form rather than only from a menu:
                        // "what did they ask me last time" arises here, while the
                        // applicant is looking at a round they were sent back from.
                        <Button variant="outline" asChild>
                            <Link href={kycHistory()}>
                                <History aria-hidden="true" />
                                {t('kyc.submission.view_history')}
                            </Link>
                        </Button>
                    }
                />

                <KycPrivacy />

                {feedback && (
                    <Notice
                        tone="warning"
                        role="alert"
                        title={t('kyc.submission.feedback_title')}
                    >
                        <p>{feedback}</p>
                    </Notice>
                )}

                {!submission.is_editable ? (
                    <KycWithTeam
                        description={t('kyc.submission.with_team_description')}
                        action={
                            <Button asChild variant="outline" size="sm">
                                <Link href="/onboarding">
                                    {t('kyc.submission.back_to_status')}
                                </Link>
                            </Button>
                        }
                    />
                ) : batch ? (
                    <BatchKycForm
                        batch={batch}
                        before={issuingCountry}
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
                        {issuingCountry}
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
            </PageContainer>
        </>
    );
}
