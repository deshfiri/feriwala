import { Head, Link, useForm, useHttp } from '@inertiajs/react';
import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import OnboardingApplicationController from '@/actions/App/Http/Controllers/Erp/OnboardingApplicationController';
import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import CorrectionLine from '@/components/forms/correction-line';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import CorrectionNotice, {
    askedFor,
    type CorrectionField,
} from '@/components/onboarding/correction-notice';
import {
    EmailLinkDialog,
    MobileCodeDialog,
} from '@/components/onboarding/contact-proof-dialog';
import VerifyStrip from '@/components/onboarding/verify-strip';
import MobileField, {
    type DiallingCode,
} from '@/components/onboarding/mobile-field';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { parsePhone } from '@/lib/phone';
import { create as kycForm } from '@/routes/kyc';
import { areas, districts } from '@/routes/locations';

type Props = {
    business: {
        name: string;
        /** The business's own mobile and email, or the owner's while it has none. */
        mobile_country: string;
        mobile_number: string;
        email: string;
        address: {
            detailed_address: string;
            postcode: string | null;
            location: AddressPlace;
        } | null;
    };
    /** What was given at registration: kept as it is, it needs no proof. */
    personal: {
        mobile: string | null;
        mobile_country: string;
        mobile_number: string;
        email: string;
    };
    /** The business mobile and email already proved, as stored (D113). */
    proved: { mobile: string | null; email: string | null };
    dialling_codes: DiallingCode[];
    /** What Banij asked to be fixed here (D117): its message and the exact fields. */
    correction: { feedback: string | null; fields?: CorrectionField[] } | null;
};

const districtsUrl = districts.url();
// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

/** Complete enough to send to; the server decides. */
const looksLikeEmail = (text: string) => /^\S+@\S+\.\S+$/.test(text.trim());

const sameEmail = (one: string, other: string | null) =>
    other !== null && one.trim().toLowerCase() === other.trim().toLowerCase();

/**
 * Onboarding step 6 (D39, D150): the name of the business, how to reach it, and
 * where it is. No domain is asked for.
 *
 * The mobile and email are filled in from registration and left as they are
 * need nothing more. One of the business's own is proved before it counts, in a
 * popup: a code for the mobile, a link for the email (D113). The address may
 * stay empty.
 */
export default function OnboardingBusiness({
    business,
    personal,
    proved,
    dialling_codes,
    correction,
}: Props) {
    const { t } = useTranslation();
    const form = useForm({
        name: business.name,
        mobile_country: business.mobile_country,
        mobile_number: business.mobile_number,
        email: business.email,
        area_id: business.address?.location.area?.id ?? '',
        detailed_address: business.address?.detailed_address ?? '',
        postcode: business.address?.postcode ?? '',
    });
    const errors = form.errors as Record<string, string>;

    // Proved as typed: another number or address needs proving again, and
    // typing the first one back does not.
    const [mobileProved, setMobileProved] = useState(proved.mobile);
    const [emailProved, setEmailProved] = useState(proved.email);
    const mobile = parsePhone(
        form.data.mobile_country,
        form.data.mobile_number,
    )?.e164;
    const mobileIsPersonal =
        (mobile !== undefined && mobile === personal.mobile) ||
        (form.data.mobile_country === personal.mobile_country &&
            form.data.mobile_number === personal.mobile_number);
    const emailIsPersonal = sameEmail(form.data.email, personal.email);
    const mobileToProve =
        !mobileIsPersonal && (mobile === undefined || mobile !== mobileProved);
    const emailToProve =
        !emailIsPersonal && !sameEmail(form.data.email, emailProved);

    // An area or a road makes the rest of the address needed; with neither
    // there is none.
    const hasAddress =
        form.data.area_id !== '' || form.data.detailed_address.trim() !== '';

    // What Save said of it no longer holds.
    const { clearErrors } = form;
    const emailIsProved = useCallback(
        (proof: string) => {
            setEmailProved(proof);
            clearErrors('email');
        },
        [clearErrors],
    );

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            use_personal_mobile: mobileIsPersonal,
            use_personal_email: emailIsPersonal,
            has_address: hasAddress,
        }));
        form.submit(OnboardingApplicationController.updateBusiness(), {
            preserveScroll: true,
        });
    };

    return (
        <>
            <Head title={t('onboarding.business.title')} />

            <PageContainer width="form">
                <OnboardingSteps />
                <PageHeader
                    title={t('onboarding.business.title')}
                    description={t('onboarding.business.description')}
                />

                <form onSubmit={save} className="space-y-6">
                    {correction && (
                        <CorrectionNotice
                            fields={correction.fields}
                            feedback={correction.feedback}
                        />
                    )}

                    <SectionCard
                        title={t('onboarding.business.shop')}
                        contentClassName="space-y-6"
                    >
                        <FormField
                            label={t('onboarding.business.name')}
                            error={errors.name}
                            correction={askedFor(
                                correction?.fields,
                                'business_name',
                            )}
                            required
                        >
                            {(props) => (
                                <Input
                                    {...props}
                                    name="name"
                                    autoComplete="organization"
                                    value={form.data.name}
                                    onChange={(event) =>
                                        form.setData('name', event.target.value)
                                    }
                                    placeholder={t('placeholder.website')}
                                />
                            )}
                        </FormField>

                        <div className="space-y-3">
                            <div className="grid gap-x-4 gap-y-5 sm:grid-cols-2">
                                <BusinessMobile
                                    country={form.data.mobile_country}
                                    number={form.data.mobile_number}
                                    dialling_codes={dialling_codes}
                                    toProve={mobileToProve}
                                    correction={askedFor(
                                        correction?.fields,
                                        'business_mobile',
                                    )}
                                    error={
                                        errors.mobile_number ??
                                        errors.mobile_country
                                    }
                                    onCountryChange={(country) =>
                                        form.setData('mobile_country', country)
                                    }
                                    onNumberChange={(number) =>
                                        form.setData('mobile_number', number)
                                    }
                                    onProved={(proof) => {
                                        setMobileProved(proof);
                                        form.clearErrors(
                                            'mobile_country',
                                            'mobile_number',
                                        );
                                    }}
                                />
                                <BusinessEmail
                                    email={form.data.email}
                                    toProve={emailToProve}
                                    correction={askedFor(
                                        correction?.fields,
                                        'business_email',
                                    )}
                                    error={errors.email}
                                    onChange={(email) =>
                                        form.setData('email', email)
                                    }
                                    onProved={emailIsProved}
                                />
                            </div>
                            <p className="text-muted-foreground text-xs">
                                {t('onboarding.business.contact_hint')}
                            </p>
                        </div>

                        <div className="space-y-4">
                            <div className="flex items-center gap-2">
                                <h3 className="text-sm font-semibold">
                                    {t('onboarding.business.address')}
                                </h3>
                                <StatusPill
                                    tone="neutral"
                                    label={t('onboarding.business.optional')}
                                />
                            </div>
                            <CorrectionLine
                                note={askedFor(
                                    correction?.fields,
                                    'business_address',
                                )}
                            />
                            <AreaPicker
                                initial={business.address?.location}
                                districtsUrl={districtsUrl}
                                areasUrl={areasUrl}
                                onChange={(area) =>
                                    form.setData('area_id', area)
                                }
                                error={errors.area_id}
                                postcode={form.data.postcode}
                                onPostcodeChange={(postcode) =>
                                    form.setData('postcode', postcode)
                                }
                                postcodeError={errors.postcode}
                            />
                            <FormField
                                label={t('onboarding.details.detailed_address')}
                                error={errors.detailed_address}
                                required={hasAddress}
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        name="detailed_address"
                                        value={form.data.detailed_address}
                                        onChange={(event) =>
                                            form.setData(
                                                'detailed_address',
                                                event.target.value,
                                            )
                                        }
                                        placeholder={t(
                                            'address.banij.detailed_placeholder',
                                        )}
                                    />
                                )}
                            </FormField>
                        </div>
                    </SectionCard>

                    {errors.onboarding && (
                        <Notice tone="danger">{errors.onboarding}</Notice>
                    )}

                    {/* On a phone the two stack the width of the form, the
                        step forward on top. */}
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                        <Button variant="outline" asChild>
                            <Link href={kycForm.url()}>
                                {t('onboarding.business.back')}
                            </Link>
                        </Button>
                        <SubmitButton processing={form.processing}>
                            {t('onboarding.business.save')}
                        </SubmitButton>
                    </div>
                </form>
            </PageContainer>
        </>
    );
}

/**
 * Says so when a request got no answer to show on a field: asked too often in
 * a minute, or no connection. Without it the button looks as if it is broken.
 */
function useNotAnswered() {
    const { t } = useTranslation();
    const say = () => {
        toast.error(t('onboarding.contact.failed'), { id: 'not-answered' });
    };

    return { onHttpException: say, onNetworkError: say };
}

/** The business mobile; one of its own is proved by a code (D113). */
function BusinessMobile({
    country,
    number,
    dialling_codes,
    toProve,
    correction,
    error,
    onCountryChange,
    onNumberChange,
    onProved,
}: {
    country: string;
    number: string;
    dialling_codes: DiallingCode[];
    /** Another one than registered, not proved yet. */
    toProve: boolean;
    correction?: string;
    error?: string;
    onCountryChange: (country: string) => void;
    onNumberChange: (number: string) => void;
    /** Told the number that was proved, in E.164. */
    onProved: (mobile: string) => void;
}) {
    const { t } = useTranslation();
    const notAnswered = useNotAnswered();
    const [open, setOpen] = useState(false);
    // The code that is out: whose it is, as typed, and when it went.
    const [sent, setSent] = useState<{
        country: string;
        number: string;
        mobile: string;
        at: number;
    } | null>(null);
    const send = useHttp<
        { mobile_country: string; mobile_number: string },
        { sent: boolean; mobile: string }
    >({ mobile_country: country, mobile_number: number });
    const confirm = useHttp<
        { mobile_country: string; mobile_number: string; code: string },
        { verified: boolean; mobile: string }
    >({ mobile_country: country, mobile_number: number, code: '' });
    const sending = send.errors as Record<string, string>;
    const checking = confirm.errors as Record<string, string>;

    // Cleared first, so the same refusal twice is said twice.
    const sendCode = () => {
        send.clearErrors();
        confirm.clearErrors();
        send.transform(() => ({
            mobile_country: country,
            mobile_number: number,
        }));
        // Only on success: a refusal also ends the request without an error.
        send.submit(OnboardingApplicationController.sendBusinessMobileCode(), {
            onSuccess: (answer) => {
                setSent({
                    country,
                    number,
                    mobile: answer.mobile,
                    at: Date.now(),
                });
                setOpen(true);
            },
            ...notAnswered,
        }).catch(() => undefined);
    };

    // A code sent to this number is asked for again, not sent again.
    const verify = () => {
        if (sent?.country === country && sent.number === number) {
            send.clearErrors();
            confirm.clearErrors();
            setOpen(true);
        } else {
            sendCode();
        }
    };

    const check = (code: string) => {
        send.clearErrors();
        confirm.clearErrors();
        confirm.transform(() => ({
            mobile_country: sent?.country ?? country,
            mobile_number: sent?.number ?? number,
            code,
        }));
        confirm
            .submit(OnboardingApplicationController.confirmBusinessMobile(), {
                onSuccess: (answer) => {
                    setOpen(false);
                    setSent(null);
                    onProved(answer.mobile);
                },
                ...notAnswered,
            })
            .catch(() => undefined);
    };

    return (
        <div className="min-w-0 space-y-3">
            <MobileField
                label={t('onboarding.business.mobile')}
                help=""
                countries={dialling_codes}
                country={country}
                number={number}
                onCountryChange={(value) => {
                    send.clearErrors();
                    onCountryChange(value);
                }}
                onNumberChange={(value) => {
                    send.clearErrors();
                    onNumberChange(value);
                }}
                error={error ?? sending.mobile_number ?? sending.mobile_country}
                verify={
                    toProve && parsePhone(country, number) !== null
                        ? {
                              words: t('onboarding.contact.new_number'),
                              processing: send.processing,
                              onVerify: verify,
                          }
                        : null
                }
            />
            <CorrectionLine note={correction} />
            <InputError message={open ? undefined : sending.code} />

            <MobileCodeDialog
                open={open}
                onClose={() => setOpen(false)}
                mobile={sent?.mobile ?? ''}
                error={checking.code ?? sending.code}
                checking={confirm.processing}
                onConfirm={check}
                sentAt={sent?.at ?? 0}
                sending={send.processing}
                onSendAgain={sendCode}
            />
        </div>
    );
}

/**
 * The business email; one of its own is proved by opening a link (D113). While
 * the link is out the page asks every few seconds whether it has been opened,
 * so the partner does not have to come back and reload.
 */
function BusinessEmail({
    email,
    toProve,
    correction,
    error,
    onChange,
    onProved,
}: {
    email: string;
    /** Another one than registered, not proved yet. */
    toProve: boolean;
    correction?: string;
    error?: string;
    onChange: (email: string) => void;
    /** Told the address that was proved. */
    onProved: (email: string) => void;
}) {
    const { t } = useTranslation();
    const notAnswered = useNotAnswered();
    const [open, setOpen] = useState(false);
    // The link that is out: the address it went to, and when.
    const [sent, setSent] = useState<{ email: string; at: number } | null>(
        null,
    );
    const send = useHttp<{ email: string }, { sent: boolean }>({ email });
    const fail = send.errors as Record<string, string>;
    const linkIsOut = sent !== null && sameEmail(email, sent.email);

    useEffect(() => {
        if (!linkIsOut || !toProve) {
            return;
        }

        const timer = window.setInterval(() => {
            fetch(OnboardingApplicationController.businessContactState.url(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((state: { email: string | null } | null) => {
                    if (state?.email && sameEmail(email, state.email)) {
                        setOpen(false);
                        setSent(null);
                        onProved(state.email);
                    }
                })
                .catch(() => undefined);
        }, 4000);

        return () => window.clearInterval(timer);
    }, [linkIsOut, toProve, email, onProved]);

    const sendLink = () => {
        send.clearErrors();
        send.transform(() => ({ email }));
        send.submit(OnboardingApplicationController.sendBusinessEmailLink(), {
            onSuccess: () => {
                setSent({ email: email.trim(), at: Date.now() });
                setOpen(true);
            },
            ...notAnswered,
        }).catch(() => undefined);
    };

    // A link sent to this address is waited for again, not sent again.
    const verify = () => {
        if (linkIsOut) {
            send.clearErrors();
            setOpen(true);
        } else {
            sendLink();
        }
    };

    return (
        <div className="min-w-0 space-y-3">
            <FormField
                label={t('onboarding.business.email')}
                error={error ?? fail.email}
                correction={correction}
                required
            >
                {(props) => (
                    <VerifyStrip
                        verify={
                            toProve && looksLikeEmail(email)
                                ? {
                                      words: t(
                                          'onboarding.contact.new_address',
                                      ),
                                      processing: send.processing,
                                      onVerify: verify,
                                  }
                                : null
                        }
                    >
                        {(className) => (
                            <Input
                                {...props}
                                type="email"
                                name="email"
                                autoComplete="email"
                                className={className}
                                value={email}
                                onChange={(event) => {
                                    send.clearErrors();
                                    onChange(event.target.value);
                                }}
                                placeholder="email@example.com"
                            />
                        )}
                    </VerifyStrip>
                )}
            </FormField>
            <InputError message={open ? undefined : fail.code} />

            <EmailLinkDialog
                open={open}
                onClose={() => setOpen(false)}
                email={sent?.email ?? ''}
                error={fail.code}
                sentAt={sent?.at ?? 0}
                sending={send.processing}
                onSendAgain={sendLink}
            />
        </div>
    );
}
