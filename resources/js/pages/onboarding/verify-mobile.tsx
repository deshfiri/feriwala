import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import MobileVerificationController from '@/actions/App/Http/Controllers/Erp/MobileVerificationController';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import CodeEntry, { useCode } from '@/components/onboarding/code-entry';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { status as onboardingStatus } from '@/routes/onboarding';

type Props = {
    /** Masked server-side — enough to spot a typo, not to read over a shoulder. */
    mobile: string;
    /** Whether a code is out and still usable. Never the code itself. */
    code_pending: boolean;
    code_length: number;
};

/**
 * Confirming the mobile number an account registered with (§5.1).
 *
 * One page and no popup (the owner, D150), laid out as the Business step: the
 * button at the bottom sends the code, and once it is out the boxes for it are
 * in the card and the same button verifies it. Opening the page sends nothing —
 * a text goes out only from the button, so a reload or a prefetch cannot send
 * somebody a stream of codes.
 */
export default function VerifyMobile({
    mobile,
    code_pending,
    code_length,
}: Props) {
    const { t } = useTranslation();
    const [sentAt, setSentAt] = useState(0);
    const send = useForm({});
    const check = useForm({ code: '' });
    const typed = useCode(check.processing);
    const refused = send.errors as Record<string, string>;

    // Cleared first, so the same refusal twice is said twice.
    const sendCode = () => {
        send.clearErrors();
        check.clearErrors();
        send.submit(MobileVerificationController.send(), {
            preserveScroll: true,
            onSuccess: () => {
                typed.setCode('');
                setSentAt(Date.now());
            },
        });
    };

    const verify = (code: string) => {
        if (check.processing || code.length !== code_length) {
            return;
        }

        send.clearErrors();
        check.clearErrors();
        check.transform(() => ({ code }));
        check.submit(MobileVerificationController.verify(), {
            preserveScroll: true,
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (code_pending) {
            verify(typed.code);
        } else {
            sendCode();
        }
    };

    return (
        <>
            <Head title={t('common.verify_mobile.title')} />

            <PageContainer width="form">
                <OnboardingSteps />
                <PageHeader
                    title={t('common.verify_mobile.title')}
                    description={
                        code_pending
                            ? t('onboarding.contact.code_sent', { mobile })
                            : t('common.verify_mobile.description', {
                                  mobile,
                                  length: code_length,
                              })
                    }
                />

                <form onSubmit={submit} className="space-y-6">
                    <SectionCard title={t('onboarding.mobile.number')}>
                        <div className="space-y-6">
                            <div className="space-y-1">
                                <p className="font-medium tabular-nums">
                                    {mobile}
                                </p>
                                <p className="text-muted-foreground text-sm">
                                    {t('common.verify_mobile.why')}
                                </p>
                            </div>

                            {code_pending && (
                                <CodeEntry
                                    {...typed}
                                    length={code_length}
                                    error={check.errors.code}
                                    checking={check.processing}
                                    onComplete={verify}
                                    sentAt={sentAt}
                                    sending={send.processing}
                                    onSendAgain={sendCode}
                                />
                            )}
                            {/* A wait, not a failure — the cooldown answers on
                                its own key. */}
                            <InputError message={refused.resend} />
                        </div>
                    </SectionCard>

                    {/* On a phone the two stack the width of the form, the
                        step forward on top. */}
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                        <Button variant="outline" asChild>
                            <Link href={onboardingStatus()}>
                                {t('common.verify_mobile.back')}
                            </Link>
                        </Button>
                        {code_pending ? (
                            <SubmitButton
                                processing={check.processing}
                                disabled={typed.code.length !== code_length}
                                data-test="verify-mobile-button"
                            >
                                {t('onboarding.contact.verify')}
                            </SubmitButton>
                        ) : (
                            <SubmitButton
                                processing={send.processing}
                                processingLabel={t(
                                    'common.verify_mobile.sending',
                                )}
                                data-test="send-mobile-code-button"
                            >
                                {t('common.verify_mobile.send')}
                            </SubmitButton>
                        )}
                    </div>
                </form>
            </PageContainer>
        </>
    );
}
