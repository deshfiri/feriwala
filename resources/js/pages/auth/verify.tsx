import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import VerificationController from '@/actions/App/Http/Controllers/Auth/VerificationController';
import MobileVerificationController from '@/actions/App/Http/Controllers/Erp/MobileVerificationController';
import CodeField from '@/components/forms/code-field';
import FormField from '@/components/forms/form-field';
import PhoneField from '@/components/forms/phone-field';
import type { DiallingCode } from '@/components/forms/phone-field';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import SendAgain, { WAIT_SECONDS } from '@/components/onboarding/send-again';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent } from '@/components/ui/collapsible';
import { Spinner } from '@/components/ui/spinner';
import { useArrivalOfNext } from '@/hooks/use-page-arrival';
import { useTranslation } from '@/hooks/use-translation';
import { warmPage } from '@/lib/warm-next-page';
import { logout } from '@/routes';

type Step = 'email' | 'mobile';

type CodeStepProps = {
    step: Step;
    steps: Step[];
    /** Masked server-side: enough to spot a typo, not to read over a shoulder. */
    contact: string;
    code_length: number;
    code_pending: boolean;
    resend_in: number;
    undelivered: boolean;
    /** The first code has not been asked for yet: the page does it once. */
    send_now: boolean;
    way_out: 'start_over' | 'sign_out' | 'change_number' | null;
    mobile_country?: string;
    dialling_codes?: DiallingCode[];
};

type LinkProps = {
    step: 'confirm';
    confirm_url: string;
};

/** How often a page waiting for the link looks whether it has been opened. */
const LOOK_EVERY = 4000;

/**
 * Verifying the email address and then the mobile number, on one screen (D152).
 *
 * The email carries a link and a code. The link comes first, as it always did;
 * "Enter verification code" opens the boxes for the code instead.
 *
 * The server says which step it is; the next one comes up in the same card. A
 * page waiting on the email moves on by itself when the link is opened in
 * another tab or on another device.
 */
export default function Verify(props: CodeStepProps | LinkProps) {
    return props.step === 'confirm' ? (
        <ConfirmLink {...props} />
    ) : (
        <CodeSteps {...props} />
    );
}

function CodeSteps(props: CodeStepProps) {
    const { t } = useTranslation();
    const { step, steps } = props;
    const last = steps.length > 1 && step === steps.at(-1);

    // The owner goes on to choosing a package.
    useEffect(() => {
        if (last) {
            warmPage('onboarding/packages');
        }
    }, [last]);

    return (
        <>
            <Head title={t(`auth.verify.${step}_title`)} />
            <CodeStep key={step} {...props} />
        </>
    );
}

function CodeStep({
    step,
    contact,
    code_length,
    code_pending,
    resend_in,
    undelivered,
    send_now,
    way_out,
    mobile_country = 'BD',
    dialling_codes = [],
}: CodeStepProps) {
    const { t } = useTranslation();
    const check = useForm({ code: '' });
    const send = useForm({});
    const [code, setCode] = useState('');
    const [changing, setChanging] = useState(false);
    // A text holds nothing but a code; an email is waited on for its link.
    const [entering, setEntering] = useState(step === 'mobile');
    const [sentAt, setSentAt] = useState(() => sentBefore(resend_in));
    const asked = useRef(false);
    const body = useRef<HTMLDivElement>(null);
    useArrivalOfNext(body, changing ? 'number' : 'code');
    const refused = { ...check.errors, ...send.errors } as Record<
        string,
        string | undefined
    >;

    // Kept steady while the page looks for the link: a second either way is
    // the same moment, and the countdown must not jump.
    useEffect(() => {
        const next = sentBefore(resend_in);
        setSentAt((now) => (Math.abs(now - next) < 2500 ? now : next));
    }, [resend_in]);

    const { start, stop } = usePoll(LOOK_EVERY, {}, { autoStart: false });

    useEffect(() => {
        if (step !== 'email') {
            return;
        }

        // Back from the mail app: look at once rather than at the next turn.
        const look = () => {
            if (document.visibilityState === 'visible') {
                router.reload();
            }
        };

        start();
        document.addEventListener('visibilitychange', look);

        return () => {
            stop();
            document.removeEventListener('visibilitychange', look);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [step]);

    /** Nothing else is on its way while the session may be changing. */
    const alone = () => {
        stop();
        router.cancelAll({ sync: false, prefetch: false });
    };

    const again = () => {
        if (step === 'email') {
            start();
        }
    };

    const sendCode = () => {
        // Cleared first, so the same refusal twice is said twice.
        check.clearErrors();
        send.clearErrors();
        alone();
        send.submit(
            step === 'email'
                ? VerificationController.sendEmail()
                : MobileVerificationController.send(),
            { preserveScroll: true, onFinish: again },
        );
    };

    const verify = (typed: string) => {
        if (check.processing || typed.length !== code_length) {
            return;
        }

        send.clearErrors();
        check.clearErrors();
        alone();
        check.transform(() => ({ code: typed }));
        check.submit(
            step === 'email'
                ? VerificationController.verifyEmail()
                : MobileVerificationController.verify(),
            { preserveScroll: true, onError: again },
        );
    };

    useEffect(() => {
        if (send_now && !asked.current) {
            asked.current = true;
            sendCode();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [send_now]);

    if (changing) {
        return (
            <div ref={body}>
                <ChangeNumber
                    codes={dialling_codes}
                    country={mobile_country}
                    onDone={() => setChanging(false)}
                />
            </div>
        );
    }

    const sending = send.processing || (send_now && !refused.resend);
    const saying =
        sending && !code_pending
            ? step === 'email'
                ? 'sending_email'
                : 'sending'
            : !code_pending && (undelivered || refused.resend)
              ? 'not_sent'
              : entering
                ? 'code_sent'
                : 'link_sent';

    return (
        <div ref={body} className="grid gap-5">
            <p
                className="text-muted-foreground text-center text-sm text-balance"
                aria-live="polite"
            >
                <Sentence
                    words={t(`auth.verify.${saying}`)}
                    contact={contact}
                />
            </p>

            <form
                onSubmit={(event: FormEvent) => {
                    event.preventDefault();

                    if (entering) {
                        verify(code);
                    } else {
                        setEntering(true);
                    }
                }}
            >
                <Collapsible open={entering}>
                    {/* Room at the sides, so the box in use keeps its glow. */}
                    <CollapsibleContent className="data-[state=open]:animate-collapsible-down -mx-1 -mt-1 overflow-hidden px-1 pt-1 motion-reduce:animate-none">
                        <div className="pb-5">
                            <CodeField
                                label={t('auth.verify.code')}
                                error={refused.code}
                                name="code"
                                length={code_length}
                                value={code}
                                onChange={setCode}
                                onComplete={verify}
                                checking={check.processing}
                            />
                        </div>
                    </CollapsibleContent>
                </Collapsible>
                {/* One button throughout: it opens the boxes, then checks them. */}
                <SubmitButton
                    className="w-full"
                    processing={check.processing}
                    disabled={entering && code.length !== code_length}
                    data-test={
                        entering ? 'verify-code-button' : 'enter-code-button'
                    }
                >
                    {t(
                        entering
                            ? 'auth.verify.submit'
                            : 'auth.verify.enter_code',
                    )}
                </SubmitButton>
            </form>

            <InputError message={refused.resend} />
            <InputError message={refused.invitation} />
            <InputError
                message={undelivered ? t('auth.verify.undelivered') : undefined}
            />

            <div className="flex flex-wrap items-center justify-center gap-x-5 gap-y-1 text-sm">
                <SendAgain
                    sentAt={sentAt}
                    sending={sending}
                    onSendAgain={sendCode}
                />
                {way_out === 'start_over' && (
                    <Button variant="link" className={wayOut} asChild>
                        <Link
                            href={VerificationController.startOver()}
                            as="button"
                            data-test="change-email"
                        >
                            {t('auth.verify.change_email')}
                        </Link>
                    </Button>
                )}
                {way_out === 'sign_out' && (
                    <Button variant="link" className={wayOut} asChild>
                        <Link href={logout()} as="button">
                            {t('auth.verify.sign_out')}
                        </Link>
                    </Button>
                )}
                {way_out === 'change_number' && (
                    <Button
                        type="button"
                        variant="link"
                        className={wayOut}
                        onClick={() => setChanging(true)}
                        data-test="change-number"
                    >
                        {t('auth.verify.change_number')}
                    </Button>
                )}
            </div>
        </div>
    );
}

const wayOut = 'h-auto px-0 py-0.5';

/** When the last code went out, by how long the server still waits. */
function sentBefore(resendIn: number): number {
    return Date.now() - (WAIT_SECONDS - resendIn) * 1000;
}

/** The sentence with the address or number in it standing out. */
function Sentence({ words, contact }: { words: string; contact: string }) {
    const [before, after] = words.split(':contact');

    return (
        <>
            {before}
            <strong className="text-foreground font-medium wrap-anywhere">
                {contact}
            </strong>
            {after}
        </>
    );
}

/** A number typed wrong at registration, put right without starting again. */
function ChangeNumber({
    codes,
    country: current,
    onDone,
}: {
    codes: DiallingCode[];
    country: string;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const [country, setCountry] = useState(current);
    const [number, setNumber] = useState('');
    const form = useForm({});
    const errors = form.errors as Record<string, string | undefined>;

    const submit = useCallback(
        (event: FormEvent) => {
            event.preventDefault();
            form.clearErrors();
            form.transform(() => ({ mobile: number, mobile_country: country }));
            form.submit(MobileVerificationController.send(), {
                preserveScroll: true,
                onSuccess: onDone,
            });
        },
        [country, form, number, onDone],
    );

    return (
        <form onSubmit={submit} className="grid gap-5">
            <FormField
                label={t('auth.verify.mobile')}
                error={errors.mobile}
                required
            >
                {(props) => (
                    <PhoneField
                        {...props}
                        name="mobile"
                        required
                        autoFocus
                        codes={codes}
                        country={country}
                        number={number}
                        onCountryChange={setCountry}
                        onNumberChange={setNumber}
                    />
                )}
            </FormField>
            <InputError message={errors.resend} />
            <div className="grid gap-2">
                <SubmitButton
                    className="w-full"
                    processing={form.processing}
                    data-test="send-new-number"
                >
                    {t('auth.verify.send_code')}
                </SubmitButton>
                <Button type="button" variant="ghost" onClick={onDone}>
                    {t('auth.verify.cancel')}
                </Button>
            </div>
        </form>
    );
}

/**
 * The link, opened where the form was not filled in: on a phone, say, while the
 * form is on a computer. It verifies by itself (the owner: no screen between).
 * The page does it rather than the address, because mail programs open the
 * addresses in an email to check them, and that must verify nobody.
 */
function ConfirmLink({ confirm_url }: LinkProps) {
    const { t } = useTranslation();
    const confirm = useForm({});
    const asked = useRef(false);
    const [failed, setFailed] = useState(false);

    const verify = () => {
        setFailed(false);
        confirm.post(confirm_url, {
            onError: () => setFailed(true),
            onHttpException: () => setFailed(true),
            onNetworkError: () => setFailed(true),
        });
    };

    useEffect(() => {
        if (!asked.current) {
            asked.current = true;
            verify();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return (
        <>
            <Head title={t('auth.verify.email_title')} />
            <InputError
                message={(confirm.errors as Record<string, string>).invitation}
            />
            {failed ? (
                <Button type="button" className="w-full" onClick={verify}>
                    {t('auth.verify.mail.action')}
                </Button>
            ) : (
                <p className="text-muted-foreground flex items-center justify-center gap-2 text-sm">
                    <Spinner className="size-4" />
                    {t('auth.verify.verifying')}
                </p>
            )}
        </>
    );
}
