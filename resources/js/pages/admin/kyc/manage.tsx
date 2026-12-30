import { Form, Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowUpRight, RotateCcw, UserCog } from '@/components/icons';
import type { CountryOption } from '@/components/forms/country-list';
import SubmitButton from '@/components/forms/submit-button';
import BatchKycForm from '@/components/kyc/batch-form';
import {
    IssuingCountryChoice,
    KycHeader,
    KycWithTeam,
} from '@/components/kyc/kyc-page-parts';
import KycRequirementList, {
    outstandingRequirements,
    type KycRequirement,
} from '@/components/kyc/requirement-list';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import RequestKycUpdateDialog, {
    type ConsequenceOption,
    type RequestBatch,
} from '@/pages/admin/accounts/request-kyc-update-dialog';
import type { KycBatch } from '@/types';

type Props = {
    subject: {
        kind: 'partner' | 'vendor';
        name: string;
        number: string | null;
        status_label: string;
        status_tone: StatusTone;
        back_url: string;
    };
    submission: {
        status: string;
        status_label: string;
        status_tone: StatusTone;
        is_editable: boolean;
        deadline_at: string | null;
        /** Where the KYC team decides it, once it has been sent. */
        review_url: string | null;
        /** Partners only: the country their identity document is from. */
        issuing_country?: string | null;
    };
    feedback: string | null;
    batch: KycBatch | null;
    requirements: KycRequirement[];
    endpoints: {
        document: string;
        submit: string;
        /** With `__action__` in place of file, value, remove, choose or deselect. */
        evidence: string;
        /** With `__document__` in place of the document's id. */
        preview: string;
        /** Partners only: where staff save the document's issuing country. */
        issuing_country?: string;
    };
    /** Partners only: the countries a document may be issued in. */
    issuing_countries?: CountryOption[];
    /** Once approved: asking them to verify again (Vendors too, D114). */
    verify_again?: {
        /** A Partner's account; a Vendor's request is sent to `form_url`. */
        account_id?: string;
        form_url?: string;
        batches: RequestBatch[];
        can_choose_batch: boolean;
        consequences: ConsequenceOption[];
    } | null;
};

/**
 * A partner's or vendor's KYC, managed from the admin panel on the same screen
 * they fill in: every document as a card with its badges, upload or type each
 * one, then send it for review. The KYC team approves it from KYC Review.
 */
export default function ManageKyc({
    subject,
    submission,
    feedback,
    batch,
    requirements,
    endpoints,
    issuing_countries = [],
    verify_again = null,
}: Props) {
    const { t, locale } = useTranslation();
    const outstanding = outstandingRequirements(requirements);
    const [country, setCountry] = useState(submission.issuing_country ?? 'BD');
    const [asking, setAsking] = useState(false);
    const evidence = (action: string) =>
        endpoints.evidence.replace('__action__', action);

    return (
        <>
            <Head title={t('kyc.manage.title', { name: subject.name })} />

            {/* One column, as the applicant's own page is. */}
            <PageContainer
                width={submission.is_editable && batch ? 'form' : 'narrow'}
            >
                <KycHeader
                    back={{
                        href: subject.back_url,
                        label:
                            subject.kind === 'partner'
                                ? t('kyc.manage.back_partner')
                                : t('kyc.manage.back_vendor'),
                    }}
                    title={t('kyc.manage.title', { name: subject.name })}
                    status={
                        <>
                            <StatusPill
                                tone={subject.status_tone}
                                label={subject.status_label}
                            />
                            {/* Still being filled in says nothing worth a pill
                                (Project Owner, 2026-12-23: "remove this draft"). */}
                            {submission.status !== 'draft' && (
                                <StatusPill
                                    tone={submission.status_tone}
                                    label={t('kyc.manage.round_status', {
                                        status: submission.status_label,
                                    })}
                                />
                            )}
                        </>
                    }
                    description={[
                        subject.number && (
                            <span key="number" className="font-mono text-xs">
                                {subject.number}
                            </span>
                        ),
                        // Due only while there is something still to send.
                        submission.is_editable && submission.deadline_at && (
                            <span key="due">
                                {t('kyc.manage.due', {
                                    date: new Date(
                                        submission.deadline_at,
                                    ).toLocaleDateString(locale, {
                                        dateStyle: 'medium',
                                    }),
                                })}
                            </span>
                        ),
                    ]
                        .filter(Boolean)
                        .flatMap((part, index) =>
                            index === 0
                                ? [part]
                                : [
                                      <span
                                          key={`dot-${index}`}
                                          aria-hidden="true"
                                          className="mx-1.5"
                                      >
                                          ·
                                      </span>,
                                      part,
                                  ],
                        )}
                />

                {/* What acting for them means: short, in the shared notice,
                    while there is something to fill in. */}
                {submission.is_editable && (
                    <Notice tone="info" icon={UserCog}>
                        {t(
                            subject.kind === 'partner'
                                ? 'kyc.manage.staff_note_partner'
                                : 'kyc.manage.staff_note_vendor',
                        )}
                    </Notice>
                )}

                {feedback && (
                    <Notice tone="warning" title={t('kyc.manage.feedback')}>
                        <p className="whitespace-pre-line">{feedback}</p>
                    </Notice>
                )}

                {!submission.is_editable ? (
                    <KycWithTeam
                        approved={submission.status === 'approved'}
                        title={
                            submission.status === 'approved'
                                ? t('kyc.manage.approved_title')
                                : t('kyc.manage.with_team_title')
                        }
                        description={
                            submission.status === 'approved'
                                ? t('kyc.manage.approved_help')
                                : t('kyc.manage.with_team_help')
                        }
                        action={
                            <div className="flex flex-wrap justify-center gap-2">
                                {/* Approved, and still able to ask again:
                                    a document expired, a rule changed. */}
                                {submission.status === 'approved' &&
                                    verify_again && (
                                        <Button
                                            type="button"
                                            size="sm"
                                            onClick={() => setAsking(true)}
                                            data-test="kyc-verify-again"
                                        >
                                            <RotateCcw aria-hidden="true" />
                                            {t('kyc.manage.verify_again')}
                                        </Button>
                                    )}
                                {submission.review_url && (
                                    <Button asChild variant="outline" size="sm">
                                        <Link href={submission.review_url}>
                                            {t('kyc.manage.open_review')}
                                            <ArrowUpRight aria-hidden="true" />
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        }
                    />
                ) : batch ? (
                    <BatchKycForm
                        batch={batch}
                        identityLead={
                            subject.kind === 'partner' &&
                            endpoints.issuing_country &&
                            issuing_countries.length > 0 ? (
                                <IssuingCountryChoice
                                    staff
                                    value={country}
                                    options={issuing_countries}
                                    onChange={(value) => {
                                        setCountry(value);
                                        router.put(
                                            endpoints.issuing_country as string,
                                            { issuing_country: value },
                                            {
                                                preserveScroll: true,
                                                preserveState: true,
                                            },
                                        );
                                    }}
                                />
                            ) : undefined
                        }
                        endpoints={{
                            file: evidence('file'),
                            value: evidence('value'),
                            remove: evidence('remove'),
                            choose: evidence('choose'),
                            deselect: evidence('deselect'),
                            submit: endpoints.submit,
                            preview: (id) =>
                                endpoints.preview.replace('__document__', id),
                        }}
                    />
                ) : requirements.length === 0 ? (
                    <Notice tone="neutral">{t('kyc.manage.nothing')}</Notice>
                ) : (
                    <>
                        <KycRequirementList
                            requirements={requirements}
                            documentUrl={endpoints.document}
                            showStaffBadge
                        />

                        <Form
                            action={endpoints.submit}
                            method="post"
                            options={{ preserveScroll: true }}
                            className="bg-card border-border flex flex-wrap items-center gap-4 rounded-xl border p-4 shadow-sm sm:p-5"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="min-w-0 flex-1 space-y-1">
                                        <p className="text-sm font-medium">
                                            {outstanding.length === 0
                                                ? t('kyc.manage.ready')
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
                                        <p className="text-muted-foreground text-xs">
                                            {outstanding.length > 0
                                                ? outstanding
                                                      .map((r) => r.name)
                                                      .join(', ')
                                                : t('kyc.manage.ready_help')}
                                        </p>
                                    </div>

                                    <SubmitButton
                                        processing={processing}
                                        processingLabel={t(
                                            'kyc.submission.submitting',
                                        )}
                                        disabled={outstanding.length > 0}
                                        className="max-sm:w-full"
                                    >
                                        {t('kyc.manage.send')}
                                    </SubmitButton>
                                </>
                            )}
                        </Form>
                    </>
                )}
            </PageContainer>

            {verify_again && (
                <RequestKycUpdateDialog
                    open={asking}
                    onOpenChange={setAsking}
                    accountId={verify_again.account_id ?? ''}
                    form={
                        verify_again.form_url
                            ? { action: verify_again.form_url, method: 'post' }
                            : undefined
                    }
                    batches={verify_again.batches}
                    canChooseBatch={verify_again.can_choose_batch}
                    consequenceOptions={verify_again.consequences}
                />
            )}
        </>
    );
}
