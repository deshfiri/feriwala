import { Head, Link } from '@inertiajs/react';
import { ArrowRight, CheckCircle2, Clock } from '@/components/icons';
import Notice from '@/components/notice';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { OnboardingProgress } from '@/types';

/**
 * Where a user sees how far through activation they are (§33.4).
 *
 * The page answers, in this order: where am I, what is wrong, what do I do
 * next. Anything else is secondary — someone who has just been told their KYC
 * was rejected is not reading a feature list.
 */
export default function OnboardingStatus({
    progress,
}: {
    progress: OnboardingProgress;
}) {
    const { t } = useTranslation();
    const isBlocked = progress.blocked_reason !== null;

    return (
        <>
            <Head title={t('onboarding.status.title')} />

            <PageContainer width="form">
                <OnboardingSteps steps={progress.steps} />

                <PageHeader
                    title={
                        progress.is_complete
                            ? t('onboarding.status.complete_heading')
                            : t('onboarding.status.incomplete_heading')
                    }
                    description={
                        progress.is_complete
                            ? t('onboarding.status.complete_description')
                            : t('onboarding.status.incomplete_description')
                    }
                />

                {/* What is wrong comes before what to do — the reason explains
                    the action. */}
                {isBlocked && (
                    <Notice
                        tone="danger"
                        role="alert"
                        title={progress.blocked_reason}
                    >
                        {/* Exactly what to fix, with Banij's note on each (D117). */}
                        {(progress.corrections ?? []).length > 0 && (
                            <ul className="mb-2 list-disc space-y-0.5 pl-5">
                                {(progress.corrections ?? []).map((field) => (
                                    <li key={field.key}>
                                        <span className="font-medium">
                                            {field.label}
                                        </span>
                                        {field.note && `: ${field.note}`}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {progress.feedback && (
                            <p className="whitespace-pre-line">
                                {progress.feedback}
                            </p>
                        )}
                    </Notice>
                )}

                {/* Banij chose the package, or waived its payment (D109): why
                    those steps were not asked of the partner. */}
                {progress.package && (
                    <Notice tone="info" title={progress.package.heading}>
                        <p>{progress.package.body}</p>
                    </Notice>
                )}

                {/* Submitted and waiting on Banij (D39): what happens next, and the invoice. */}
                {progress.pending && (
                    <Notice
                        tone="success"
                        title={progress.pending.heading}
                        action={
                            <Link
                                href={progress.pending.invoice_url}
                                className="text-foreground inline-block text-sm underline underline-offset-4"
                            >
                                {t('onboarding.pending.invoice')}
                            </Link>
                        }
                    >
                        <p>{progress.pending.body}</p>
                        {progress.pending.note && (
                            <p>{progress.pending.note}</p>
                        )}
                    </Notice>
                )}

                {/* The one thing to do next. The stepper above already says
                    where the account stands, so no status pill repeats it. */}
                <section
                    className="bg-card border-border flex flex-wrap items-center gap-4 rounded-xl border p-4 shadow-sm sm:p-5"
                    data-test="onboarding-next"
                >
                    {progress.action ? (
                        <>
                            <div className="min-w-48 flex-1 space-y-0.5">
                                <h2 className="text-muted-foreground text-sm">
                                    {t('onboarding.status.next_step')}
                                </h2>
                                <p className="text-base font-semibold">
                                    {progress.action.label}
                                </p>
                            </div>
                            <Button asChild className="w-full sm:w-auto">
                                <Link href={progress.action.url}>
                                    {t('onboarding.status.continue')}
                                    <ArrowRight
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </Button>
                        </>
                    ) : progress.is_complete ? (
                        <p className="text-success flex items-center gap-2 text-sm font-medium">
                            <CheckCircle2
                                className="size-5"
                                aria-hidden="true"
                            />
                            {t('onboarding.status.complete')}
                        </p>
                    ) : (
                        /* Saying "nothing to do" is better than a button that
                           does nothing. */
                        <p className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                            <Clock className="size-5" aria-hidden="true" />
                            {t('onboarding.status.waiting')}
                        </p>
                    )}
                </section>

                <p className="text-muted-foreground text-center text-sm">
                    {t('onboarding.status.help')}{' '}
                    <Link
                        href="/support"
                        className="text-foreground underline underline-offset-4"
                    >
                        {t('onboarding.status.contact_support')}
                    </Link>
                </p>
            </PageContainer>
        </>
    );
}
