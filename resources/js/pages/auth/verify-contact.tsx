import { Form, Head } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ShieldCheck } from '@/components/icons';
import CodeField from '@/components/forms/code-field';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { verifyContactTitle } from '@/lib/auth-heading';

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
    const title = t(verifyContactTitle(props));

    if (props.expired) {
        return (
            <>
                <Head title={title} />
                <Notice tone="warning" inset>
                    {t('contact_verification.page.expired')}
                </Notice>
            </>
        );
    }

    if (props.verified) {
        return (
            <>
                <Head title={title} />
                <Notice tone="success" inset data-test="contact-verified">
                    {t('contact_verification.page.done', {
                        channel: channelName.toLowerCase(),
                    })}
                </Notice>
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

            <div className="grid gap-5">
                <p className="text-muted-foreground text-center text-sm">
                    {t('contact_verification.page.sent_to', { contact })}
                </p>

                <Form action={verify_url} method="post" className="grid gap-5">
                    {({ processing, errors }) => (
                        <>
                            <CodeField
                                label={t('contact_verification.page.code')}
                                error={errors.code}
                                name="code"
                                length={code_length}
                                value={code}
                                onChange={setCode}
                                checking={processing}
                            />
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
