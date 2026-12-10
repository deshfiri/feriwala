import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { REGEXP_ONLY_DIGITS } from 'input-otp';
import { CircleCheck, Clock, ShieldCheck } from 'lucide-react';
import { useEffect, useState } from 'react';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

type Props =
    | { expired: true; channel: 'email' | 'mobile' }
    | {
          expired: false;
          channel: 'email' | 'mobile';
          /** Masked: enough to recognise, not to reuse. */
          contact: string;
          verified: boolean;
          code_length: number;
          resend_in: number;
          verify_url: string;
          resend_url: string;
      };

/**
 * Verifying an email address or mobile number from an emailed link, without
 * signing in. The code is typed here by the person themselves; staff never see
 * it and never need it.
 */
export default function VerifyContact(props: Props) {
    const { t } = useTranslation();
    const channelName = t(`contact_verification.channels.${props.channel}`);
    const title = props.expired
        ? t('contact_verification.page.expired_title')
        : !props.expired && props.verified
          ? t('contact_verification.page.done_title')
          : t(`contact_verification.page.${props.channel}_title`);

    setLayoutProps({ title, description: '' });

    if (props.expired) {
        return (
            <>
                <Head title={title} />
                <div className="flex flex-col items-center gap-3 text-center">
                    <Clock
                        className="text-muted-foreground size-10"
                        aria-hidden="true"
                    />
                    <p className="text-muted-foreground text-sm">
                        {t('contact_verification.page.expired')}
                    </p>
                </div>
            </>
        );
    }

    if (props.verified) {
        return (
            <>
                <Head title={title} />
                <div
                    className="flex flex-col items-center gap-3 text-center"
                    data-test="contact-verified"
                >
                    <CircleCheck
                        className="size-10 text-emerald-600"
                        aria-hidden="true"
                    />
                    <p className="text-sm">
                        {t('contact_verification.page.done', {
                            channel: channelName.toLowerCase(),
                        })}
                    </p>
                </div>
            </>
        );
    }

    return <CodeForm {...props} title={title} />;
}

function CodeForm({
    title,
    contact,
    code_length,
    resend_in,
    verify_url,
    resend_url,
}: Extract<Props, { expired: false }> & { title: string }) {
    const { t } = useTranslation();
    const [code, setCode] = useState('');
    const [wait, setWait] = useState(resend_in);

    useEffect(() => setWait(resend_in), [resend_in]);

    useEffect(() => {
        if (wait <= 0) {
            return;
        }

        const timer = window.setTimeout(() => setWait((s) => s - 1), 1000);

        return () => window.clearTimeout(timer);
    }, [wait]);

    return (
        <>
            <Head title={title} />

            <div className="space-y-6">
                <p className="text-muted-foreground text-center text-sm">
                    {t('contact_verification.page.sent_to', { contact })}
                </p>

                <Form
                    action={verify_url}
                    method="post"
                    onError={() => setCode('')}
                    className="space-y-3"
                >
                    {({ processing, errors }) => (
                        <>
                            <Label htmlFor="contact-code">
                                {t('contact_verification.page.code')}
                            </Label>
                            <InputOTP
                                id="contact-code"
                                name="code"
                                maxLength={code_length}
                                value={code}
                                onChange={setCode}
                                disabled={processing}
                                pattern={REGEXP_ONLY_DIGITS}
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                autoFocus
                                containerClassName="justify-center"
                                aria-invalid={errors.code ? true : undefined}
                            >
                                <InputOTPGroup>
                                    {Array.from(
                                        { length: code_length },
                                        (_, index) => (
                                            <InputOTPSlot
                                                key={index}
                                                index={index}
                                            />
                                        ),
                                    )}
                                </InputOTPGroup>
                            </InputOTP>
                            <InputError message={errors.code} />
                            <SubmitButton
                                className="w-full"
                                processing={processing}
                                disabled={code.length !== code_length}
                                data-test="verify-contact-button"
                            >
                                {t('contact_verification.page.verify')}
                            </SubmitButton>
                        </>
                    )}
                </Form>

                <Form
                    action={resend_url}
                    method="post"
                    onSuccess={() => setWait(60)}
                >
                    {({ processing, errors }) => (
                        <div className="space-y-1 text-center">
                            <Button
                                type="submit"
                                variant="ghost"
                                size="sm"
                                disabled={processing || wait > 0}
                            >
                                {wait > 0
                                    ? t('contact_verification.page.resend_in', {
                                          seconds: wait,
                                      })
                                    : t('contact_verification.page.resend')}
                            </Button>
                            <InputError message={errors.resend} />
                        </div>
                    )}
                </Form>

                <p className="text-muted-foreground flex items-center justify-center gap-1.5 text-xs">
                    <ShieldCheck className="size-3.5" aria-hidden="true" />
                    {t('contact_verification.page.never_share')}
                </p>
            </div>
        </>
    );
}
