import { Head, Link } from '@inertiajs/react';
import { ArrowRight, CheckCircle2, Clock } from 'lucide-react';
import Notice from '@/components/notice';
import ActivationStepper from '@/components/onboarding/activation-stepper';
import PageContainer from '@/components/page-container';
import StatusPill from '@/components/status-pill';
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
                <header className="space-y-1.5 text-center">
                    <h1 className="text-xl font-semibold tracking-tight">
                        {progress.is_complete
                            ? t('onboarding.status.complete_heading')
                            : t('onboarding.status.incomplete_heading')}
                    </h1>
                    <p className="text-muted-foreground text-sm">
                        {progress.is_complete
                            ? t('onboarding.status.complete_description')
                            : t('onboarding.status.incomplete_description')}
                    </p>
                </header>

                <div className="bg-card border-border rounded-xl border p-4 shadow-sm sm:p-5">
                    <ActivationStepper steps={progress.steps} />
                </div>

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
                            <p className="text-xs">{progress.pending.note}</p>
                        )}
                    </Notice>
                )}

                <section className="bg-card border-border flex flex-wrap items-center gap-4 rounded-xl border p-4 shadow-sm sm:p-5">
                    <div className="min-w-48 flex-1 space-y-1">
                        <p className="text-muted-foreground text-xs font-medium">
                            {t('onboarding.status.current_status')}
                        </p>
                        <StatusPill
                            tone={progress.status.tone}
                            label={progress.status.label}
                        />
                    </div>

                    {progress.action ? (
                        <Button asChild className="w-full sm:w-auto">
                            <Link href={progress.action.url}>
                                {progress.action.label}
                                <ArrowRight
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            </Link>
                        </Button>
                    ) : progress.is_complete ? (
                        <span className="text-success flex items-center gap-1.5 text-sm font-medium">
                            <CheckCircle2
                                className="size-4"
                                aria-hidden="true"
                            />
                            {t('onboarding.status.complete')}
                        </span>
                    ) : (
                        /* Saying "nothing to do" is better than a button that
                           does nothing. */
                        <span className="text-muted-foreground flex items-center gap-1.5 text-sm">
                            <Clock className="size-4" aria-hidden="true" />
                            {t('onboarding.status.waiting')}
                        </span>
                    )}
                </section>

                <p className="text-muted-foreground text-center text-xs">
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
