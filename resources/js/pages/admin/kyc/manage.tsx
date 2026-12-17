import { Form, Head, Link } from '@inertiajs/react';
import { ArrowUpRight, CheckCircle2, ShieldCheck, UserCog } from 'lucide-react';
import SubmitButton from '@/components/forms/submit-button';
import BatchKycForm from '@/components/kyc/batch-form';
import KycRequirementList, {
    outstandingRequirements,
    type KycRequirement,
} from '@/components/kyc/requirement-list';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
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
    };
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
}: Props) {
    const { t, locale } = useTranslation();
    const outstanding = outstandingRequirements(requirements);
    const evidence = (action: string) =>
        endpoints.evidence.replace('__action__', action);

    return (
        <>
            <Head title={t('kyc.manage.title', { name: subject.name })} />

            {/* The checklist form has a progress panel beside it: a centred column
                with room for both, never the whole width of a large screen. */}
            <PageContainer
                width={submission.is_editable && batch ? 'form' : 'narrow'}
            >
                <PageHeader
                    title={t('kyc.manage.title', { name: subject.name })}
                    back={{
                        href: subject.back_url,
                        label:
                            subject.kind === 'partner'
                                ? t('kyc.manage.back_partner')
                                : t('kyc.manage.back_vendor'),
                    }}
                    meta={
                        <>
                            {subject.number && (
                                <span className="text-muted-foreground font-mono text-xs">
                                    {subject.number}
                                </span>
                            )}
                            <StatusPill
                                tone={subject.status_tone}
                                label={subject.status_label}
                            />
                            <StatusPill
                                tone={submission.status_tone}
                                label={t('kyc.manage.round_status', {
                                    status: submission.status_label,
                                })}
                            />
                            {submission.deadline_at && (
                                <span className="text-muted-foreground text-xs">
                                    {t('kyc.manage.due', {
                                        date: new Date(
                                            submission.deadline_at,
                                        ).toLocaleDateString(locale, {
                                            dateStyle: 'medium',
                                        }),
                                    })}
                                </span>
                            )}
                        </>
                    }
                    actions={
                        submission.review_url && (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={submission.review_url}>
                                    {t('kyc.manage.open_review')}
                                    <ArrowUpRight aria-hidden="true" />
                                </Link>
                            </Button>
                        )
                    }
                />

                <p className="text-muted-foreground bg-muted flex items-start gap-2 rounded-lg p-3 text-xs">
                    <UserCog
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>
                        {t(
                            subject.kind === 'partner'
                                ? 'kyc.manage.help_partner'
                                : 'kyc.manage.help_vendor',
                        )}
                    </span>
                </p>

                {feedback && (
                    <Notice tone="warning" title={t('kyc.manage.feedback')}>
                        {feedback}
                    </Notice>
                )}

                {!submission.is_editable ? (
                    <section className="bg-card border-border space-y-3 rounded-xl border p-4 text-center shadow-sm sm:p-6">
                        {submission.status === 'approved' ? (
                            <ShieldCheck
                                className="text-success mx-auto size-7"
                                aria-hidden="true"
                            />
                        ) : (
                            <CheckCircle2
                                className="text-info mx-auto size-7"
                                aria-hidden="true"
                            />
                        )}
                        <p className="font-medium">
                            {submission.status === 'approved'
                                ? t('kyc.manage.approved_title')
                                : t('kyc.manage.with_team_title')}
                        </p>
                        <p className="text-muted-foreground text-sm">
                            {submission.status === 'approved'
                                ? t('kyc.manage.approved_help')
                                : t('kyc.manage.with_team_help')}
                        </p>
                        {submission.review_url && (
                            <Button asChild variant="outline" size="sm">
                                <Link href={submission.review_url}>
                                    {t('kyc.manage.open_review')}
                                    <ArrowUpRight aria-hidden="true" />
                                </Link>
                            </Button>
                        )}
                    </section>
                ) : batch ? (
                    <BatchKycForm
                        batch={batch}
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
        </>
    );
}
