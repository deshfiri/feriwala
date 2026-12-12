import { Form, Head, Link, router } from '@inertiajs/react';
import { CheckCircle2, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SubmitButton from '@/components/forms/submit-button';
import BatchKycForm from '@/components/kyc/batch-form';
import KycRequirementList, {
    outstandingRequirements,
    type KycRequirement,
} from '@/components/kyc/requirement-list';
import PageContainer from '@/components/page-container';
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
    const [issuingCountry, setIssuingCountry] = useState(
        submission.issuing_country ?? 'BD',
    );

    const outstanding = outstandingRequirements(requirements);

    return (
        <>
            <Head title={t('kyc.submission.page_title')} />

            {/* The checklist form has a progress panel beside it: give it room. */}
            <PageContainer
                width={submission.is_editable && batch ? undefined : 'narrow'}
            >
                <header className="space-y-2">
                    <div className="flex flex-wrap items-center gap-3">
                        <h1 className="text-xl font-semibold tracking-tight">
                            {t('kyc.submission.title')}
                        </h1>
                        <StatusPill
                            tone={submission.status_tone}
                            label={submission.status_label}
                        />
                    </div>
                    <p className="text-muted-foreground text-sm">
                        {t('kyc.submission.help')}
                    </p>

                    {/*
                     * Reachable from the form rather than only from a menu:
                     * "what did they ask me last time" is a question that
                     * arises here, while the applicant is looking at a round
                     * they have been sent back from.
                     */}
                    <Button variant="link" size="sm" className="px-0" asChild>
                        <Link href={kycHistory()}>
                            {t('kyc.submission.view_history')}
                        </Link>
                    </Button>
                </header>

                {/* Why the documents are safe to send matters more here than
                    anywhere else in the product. */}
                <p className="text-muted-foreground bg-muted flex items-start gap-2 rounded-lg p-3 text-xs">
                    <ShieldCheck
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>{t('kyc.submission.privacy')}</span>
                </p>

                {feedback && (
                    <section
                        className="bg-warning-subtle border-warning/30 space-y-1 rounded-lg border p-4"
                        role="alert"
                    >
                        <p className="text-sm font-semibold">
                            {t('kyc.submission.feedback_title')}
                        </p>
                        <p className="text-ink-2 text-sm">{feedback}</p>
                    </section>
                )}

                {/* Which country issued the document (D39): saved on its own,
                    as soon as it is chosen. */}
                {submission.is_editable && issuing_countries.length > 0 && (
                    <section className="bg-card border-border space-y-2 rounded-xl border p-5 shadow-sm">
                        <FormField
                            label={t('kyc.submission.issuing_country')}
                            description={t(
                                'kyc.submission.issuing_country_help',
                            )}
                            required
                        >
                            {(props) => (
                                <NativeSelect
                                    {...props}
                                    name="issuing_country"
                                    value={issuingCountry}
                                    onChange={(event) => {
                                        setIssuingCountry(event.target.value);
                                        router.put(
                                            '/kyc/issuing-country',
                                            {
                                                issuing_country:
                                                    event.target.value,
                                            },
                                            {
                                                preserveScroll: true,
                                                preserveState: true,
                                            },
                                        );
                                    }}
                                >
                                    {issuing_countries.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
                    </section>
                )}

                {!submission.is_editable ? (
                    <section className="bg-card border-border space-y-3 rounded-xl border p-5 text-center shadow-sm">
                        <CheckCircle2
                            className="text-success mx-auto size-6"
                            aria-hidden="true"
                        />
                        <p className="text-sm font-medium">
                            {t('kyc.submission.with_team_title')}
                        </p>
                        <p className="text-muted-foreground text-sm">
                            {t('kyc.submission.with_team_description')}
                        </p>
                        <Button asChild variant="outline" size="sm">
                            <Link href="/onboarding">
                                {t('kyc.submission.back_to_status')}
                            </Link>
                        </Button>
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
                            submit: '/kyc/submit',
                            preview: (id) => documentShow.url(id),
                        }}
                    />
                ) : (
                    <>
                        {/* Every batch that applies, on one form: the applicant
                            completes them all and submits once. */}
                        <KycRequirementList
                            requirements={requirements}
                            documentUrl="/kyc/documents"
                        />

                        <Form
                            action="/kyc/submit"
                            method="post"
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
