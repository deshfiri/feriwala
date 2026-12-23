import { Head, Link, useForm, useHttp } from '@inertiajs/react';
import { Check, TriangleAlert } from 'lucide-react';
import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import OnboardingApplicationController from '@/actions/App/Http/Controllers/Erp/OnboardingApplicationController';
import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SubmitButton from '@/components/forms/submit-button';
import CorrectionLine from '@/components/forms/correction-line';
import Notice, { noticeTones } from '@/components/notice';
import CorrectionNotice, {
    askedFor,
    type CorrectionField,
} from '@/components/onboarding/correction-notice';
import CodeEntry from '@/components/onboarding/code-entry';
import MobileField, {
    type DiallingCode,
} from '@/components/onboarding/mobile-field';
import OnboardingSteps from '@/components/onboarding/onboarding-steps';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import type { StatusTone } from '@/lib/status';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { readPhone } from '@/lib/phone';
import { areas, districts } from '@/routes/locations';

type Props = {
    business: {
        name: string;
        domain_name: string;
        domain_extension: string;
        use_personal_mobile: boolean;
        mobile_country: string;
        mobile_number: string;
        use_personal_email: boolean;
        email: string;
        has_address: boolean;
        address: {
            detailed_address: string;
            postcode: string | null;
            location: AddressPlace;
        } | null;
    };
    personal: { mobile: string | null; email: string };
    /** The business mobile and email already proved, as stored (D113). */
    proved: { mobile: string | null; email: string | null };
    extensions: string[];
    dialling_codes: DiallingCode[];
    /** What Banij asked to be fixed here (D117): its message and the exact fields. */
    correction: { feedback: string | null; fields?: CorrectionField[] } | null;
};

const districtsUrl = districts.url();
// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

/**
 * Onboarding step 6 (D39): only what is needed to establish the online store.
 *
 * The domain is a name and one of the extensions Banij offers, checked with
 * its registry (D113) and bought by our team once the application is approved.
 * A mobile or email of the business's own is proved before it counts: a code
 * for the mobile, a link for the email.
 */
export default function OnboardingBusiness({
    business,
    personal,
    proved,
    extensions,
    dialling_codes,
    correction,
}: Props) {
    const { t } = useTranslation();
    const form = useForm({
        name: business.name,
        domain_name: business.domain_name,
        domain_extension: business.domain_extension,
        use_personal_mobile: business.use_personal_mobile,
        mobile_country: business.mobile_country,
        mobile_number: business.mobile_number,
        use_personal_email: business.use_personal_email,
        email: business.email,
        has_address: business.has_address,
        area_id: business.address?.location.area?.id ?? '',
        detailed_address: business.address?.detailed_address ?? '',
        postcode: business.address?.postcode ?? '',
    });
    const errors = form.errors as Record<string, string>;
    // Proved as typed: a change to the number or address needs proving again.
    const [mobileProved, setMobileProved] = useState(
        proved.mobile !== null && !business.use_personal_mobile,
    );
    const [emailProved, setEmailProved] = useState<string | null>(proved.email);
    const emailIsProved =
        emailProved !== null &&
        emailProved === form.data.email.trim().toLowerCase();

    const setPlace = (area: string) => form.setData('area_id', area);

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.submit(OnboardingApplicationController.updateBusiness(), {
            preserveScroll: true,
        });
    };

    const toggle = (
        name: 'use_personal_mobile' | 'use_personal_email' | 'has_address',
        label: string,
    ) => (
        <div className="flex items-start gap-2">
            <Checkbox
                id={name}
                checked={form.data[name]}
                onCheckedChange={(checked) =>
                    form.setData(name, checked === true)
                }
            />
            <Label htmlFor={name} className="text-sm leading-snug font-normal">
                {label}
            </Label>
        </div>
    );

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

                    <SectionCard title={t('onboarding.business.shop')}>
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
                                />
                            )}
                        </FormField>
                    </SectionCard>

                    <SectionCard
                        title={t('onboarding.business.domain')}
                        description={t('onboarding.business.domain_help')}
                    >
                        <CorrectionLine
                            className="mb-3"
                            note={askedFor(correction?.fields, 'domain')}
                        />
                        <DomainCheck
                            name={form.data.domain_name}
                            extension={form.data.domain_extension}
                            extensions={extensions}
                            errors={{
                                name: errors.domain_name,
                                extension: errors.domain_extension,
                            }}
                            onChange={(name, extension) =>
                                form.setData({
                                    ...form.data,
                                    domain_name: name,
                                    domain_extension: extension,
                                })
                            }
                        />
                    </SectionCard>

                    <SectionCard
                        title={t('onboarding.business.contact')}
                        description={t('onboarding.business.contact_hint')}
                    >
                        <div className="space-y-5">
                            <CorrectionLine
                                label={t('onboarding.business.mobile')}
                                note={askedFor(
                                    correction?.fields,
                                    'business_mobile',
                                )}
                            />
                            <CorrectionLine
                                label={t('onboarding.business.email')}
                                note={askedFor(
                                    correction?.fields,
                                    'business_email',
                                )}
                            />
                            <div className="space-y-3">
                                {toggle(
                                    'use_personal_mobile',
                                    t(
                                        'onboarding.business.use_personal_mobile',
                                        {
                                            mobile:
                                                readPhone(personal.mobile)
                                                    ?.shown ??
                                                personal.mobile ??
                                                '',
                                        },
                                    ),
                                )}
                                {!form.data.use_personal_mobile && (
                                    <BusinessMobile
                                        country={form.data.mobile_country}
                                        number={form.data.mobile_number}
                                        dialling_codes={dialling_codes}
                                        proved={mobileProved}
                                        error={
                                            errors.mobile_number ??
                                            errors.mobile_country
                                        }
                                        onChange={(country, number) => {
                                            setMobileProved(false);
                                            form.setData({
                                                ...form.data,
                                                mobile_country: country,
                                                mobile_number: number,
                                            });
                                        }}
                                        onProved={() => setMobileProved(true)}
                                    />
                                )}
                            </div>

                            <div className="space-y-3 border-t pt-5">
                                {toggle(
                                    'use_personal_email',
                                    t(
                                        'onboarding.business.use_personal_email',
                                        {
                                            email: personal.email,
                                        },
                                    ),
                                )}
                                {!form.data.use_personal_email && (
                                    <BusinessEmail
                                        email={form.data.email}
                                        proved={emailIsProved}
                                        error={errors.email}
                                        onChange={(email) =>
                                            form.setData('email', email)
                                        }
                                        onProved={setEmailProved}
                                    />
                                )}
                            </div>
                        </div>
                    </SectionCard>

                    <SectionCard title={t('onboarding.business.address')}>
                        <div className="space-y-4">
                            <CorrectionLine
                                note={askedFor(
                                    correction?.fields,
                                    'business_address',
                                )}
                            />
                            {toggle(
                                'has_address',
                                t('onboarding.business.has_address'),
                            )}
                            {form.data.has_address && (
                                <>
                                    <AreaPicker
                                        initial={business.address?.location}
                                        districtsUrl={districtsUrl}
                                        areasUrl={areasUrl}
                                        onChange={setPlace}
                                        error={errors.area_id}
                                        postcode={business.address?.postcode}
                                        onPostcodeChange={(postcode) =>
                                            form.setData('postcode', postcode)
                                        }
                                        postcodeError={errors.postcode}
                                    />
                                    <FormField
                                        label={t(
                                            'onboarding.details.detailed_address',
                                        )}
                                        error={errors.detailed_address}
                                        required
                                    >
                                        {(props) => (
                                            <Input
                                                {...props}
                                                name="detailed_address"
                                                value={
                                                    form.data.detailed_address
                                                }
                                                onChange={(event) =>
                                                    form.setData(
                                                        'detailed_address',
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        )}
                                    </FormField>
                                </>
                            )}
                        </div>
                    </SectionCard>

                    {errors.onboarding && (
                        <Notice tone="danger">{errors.onboarding}</Notice>
                    )}

                    {/* On a phone the two stack the width of the form, the
                        step forward on top. */}
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                        <Button variant="outline" asChild>
                            <Link
                                href={OnboardingApplicationController.details.url()}
                            >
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

/** A verified tick beside what was proved. */
function Proved({ children }: { children?: ReactNode }) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-wrap items-center gap-3">
            {children}
            <StatusPill
                tone="success"
                label={t('onboarding.details.verified')}
            />
        </div>
    );
}

/** A business mobile of its own, proved by a code (D113). */
function BusinessMobile({
    country,
    number,
    dialling_codes,
    proved,
    error,
    onChange,
    onProved,
}: {
    country: string;
    number: string;
    dialling_codes: DiallingCode[];
    proved: boolean;
    error?: string;
    onChange: (country: string, number: string) => void;
    onProved: () => void;
}) {
    const { t } = useTranslation();
    const [sentTo, setSentTo] = useState<string | null>(null);
    const send = useHttp<
        { mobile_country: string; mobile_number: string },
        { sent: boolean; mobile: string }
    >({ mobile_country: country, mobile_number: number });
    const confirm = useHttp<
        { mobile_country: string; mobile_number: string; code: string },
        { verified: boolean }
    >({ mobile_country: country, mobile_number: number, code: '' });
    const fail = { ...send.errors, ...confirm.errors } as Record<
        string,
        string
    >;

    const sendCode = () => {
        send.transform(() => ({
            mobile_country: country,
            mobile_number: number,
        }));
        send.submit(OnboardingApplicationController.sendBusinessMobileCode())
            .then((answer) => setSentTo(answer.mobile))
            .catch(() => undefined);
    };

    const check = (code: string) => {
        confirm.transform(() => ({
            mobile_country: country,
            mobile_number: number,
            code,
        }));
        confirm
            .submit(OnboardingApplicationController.confirmBusinessMobile())
            .then(() => {
                setSentTo(null);
                onProved();
            })
            .catch(() => undefined);
    };

    return (
        <div className="space-y-3">
            <MobileField
                label={t('onboarding.business.mobile')}
                help=""
                countries={dialling_codes}
                country={country}
                number={number}
                onCountryChange={(value) => {
                    setSentTo(null);
                    onChange(value, number);
                }}
                onNumberChange={(value) => {
                    setSentTo(null);
                    onChange(country, value);
                }}
                error={error ?? fail.mobile_number ?? fail.mobile_country}
            />

            {proved ? (
                <Proved />
            ) : sentTo === null ? (
                <div className="space-y-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={sendCode}
                        disabled={send.processing || number.trim() === ''}
                    >
                        {send.processing && <Spinner className="size-3.5" />}
                        {t('onboarding.contact.send_code')}
                    </Button>
                    {fail.code && (
                        <p className="text-danger text-sm">{fail.code}</p>
                    )}
                </div>
            ) : (
                <CodeEntry
                    sentTo={sentTo}
                    error={fail.code}
                    processing={confirm.processing}
                    onConfirm={check}
                    onResend={sendCode}
                />
            )}
        </div>
    );
}

/**
 * A business email of its own, proved by opening a link (D113). While the link
 * is out the page asks every few seconds whether it has been opened, so the
 * partner does not have to come back and reload.
 */
function BusinessEmail({
    email,
    proved,
    error,
    onChange,
    onProved,
}: {
    email: string;
    proved: boolean;
    error?: string;
    onChange: (email: string) => void;
    onProved: (email: string | null) => void;
}) {
    const { t } = useTranslation();
    const [sentTo, setSentTo] = useState<string | null>(null);
    const send = useHttp<{ email: string }, { sent: boolean }>({ email });
    const fail = send.errors as Record<string, string>;

    useEffect(() => {
        if (sentTo === null || proved) {
            return;
        }

        const timer = window.setInterval(() => {
            fetch(OnboardingApplicationController.businessContactState.url(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((state: { email: string | null } | null) => {
                    if (state?.email) {
                        onProved(state.email);
                    }
                })
                .catch(() => undefined);
        }, 4000);

        return () => window.clearInterval(timer);
    }, [sentTo, proved, onProved]);

    const sendLink = () => {
        send.transform(() => ({ email }));
        send.submit(OnboardingApplicationController.sendBusinessEmailLink())
            .then(() => setSentTo(email.trim()))
            .catch(() => undefined);
    };

    return (
        <div className="space-y-3">
            <FormField
                label={t('onboarding.business.email')}
                error={error ?? fail.email}
                required
            >
                {(props) => (
                    <Input
                        {...props}
                        type="email"
                        name="email"
                        autoComplete="email"
                        value={email}
                        onChange={(event) => {
                            setSentTo(null);
                            onChange(event.target.value);
                        }}
                    />
                )}
            </FormField>

            {proved ? (
                <Proved />
            ) : (
                <div className="space-y-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={sendLink}
                        disabled={send.processing || email.trim() === ''}
                    >
                        {send.processing && <Spinner className="size-3.5" />}
                        {t(
                            sentTo === null
                                ? 'onboarding.contact.send_link'
                                : 'onboarding.contact.send_again',
                        )}
                    </Button>
                    {sentTo !== null && (
                        <Notice tone="info">
                            {t('onboarding.contact.link_sent', {
                                email: sentTo,
                            })}
                        </Notice>
                    )}
                    {fail.code && (
                        <p className="text-danger text-sm">{fail.code}</p>
                    )}
                </div>
            )}
        </div>
    );
}

type DomainStatus =
    | 'available'
    | 'registered'
    | 'taken_on_banij'
    | 'unknown'
    | 'invalid';

type DomainCheckResult = {
    domain: string | null;
    status: DomainStatus;
    reason: string | null;
    disclaimer: string;
};

const statusTone: Record<DomainStatus, StatusTone> = {
    available: 'success',
    registered: 'danger',
    taken_on_banij: 'danger',
    unknown: 'warning',
    invalid: 'danger',
};

/**
 * The preferred domain and its check (D113): asked of the domain's registry.
 * A free name is selected with one press; a taken one says in a line how to
 * change it (D119), with no other names suggested.
 */
function DomainCheck({
    name,
    extension,
    extensions,
    errors,
    onChange,
}: {
    name: string;
    extension: string;
    extensions: string[];
    errors: { name?: string; extension?: string };
    onChange: (name: string, extension: string) => void;
}) {
    const { t } = useTranslation();
    const [checking, setChecking] = useState(false);
    const [result, setResult] = useState<DomainCheckResult | null>(null);
    // A free name is taken up with Select; changing the name lets it go.
    const [selected, setSelected] = useState(false);
    const taken =
        result?.status === 'registered' || result?.status === 'taken_on_banij';

    const check = async () => {
        if (name.trim() === '') {
            return;
        }

        setChecking(true);
        setSelected(false);

        try {
            const response = await fetch(
                OnboardingApplicationController.checkDomain.url({
                    query: {
                        name: name.trim().toLowerCase(),
                        extension,
                    },
                }),
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                },
            );

            setResult(
                response.ok
                    ? ((await response.json()) as DomainCheckResult)
                    : null,
            );
        } finally {
            setChecking(false);
        }
    };

    const change = (nextName: string, nextExtension: string) => {
        setResult(null);
        setSelected(false);
        onChange(nextName, nextExtension);
    };

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-[minmax(0,1fr)_minmax(0,8rem)] items-end gap-x-2 gap-y-3 sm:grid-cols-[minmax(0,1fr)_8rem_auto]">
                <FormField
                    label={t('onboarding.business.domain_name')}
                    error={errors.name}
                    required
                >
                    {(props) => (
                        <Input
                            {...props}
                            name="domain_name"
                            value={name}
                            autoComplete="off"
                            spellCheck={false}
                            onChange={(event) =>
                                change(
                                    event.target.value
                                        .toLowerCase()
                                        .replace(/\s+/g, ''),
                                    extension,
                                )
                            }
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    void check();
                                }
                            }}
                        />
                    )}
                </FormField>
                <FormField
                    label={t('onboarding.business.domain_extension')}
                    error={errors.extension}
                    required
                >
                    {(props) => (
                        <NativeSelect
                            {...props}
                            name="domain_extension"
                            value={extension}
                            onChange={(event) =>
                                change(name, event.target.value)
                            }
                        >
                            {extensions.map((option) => (
                                <option key={option} value={option}>
                                    {option}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </FormField>
                <Button
                    type="button"
                    variant="outline"
                    className="col-span-2 sm:col-span-1"
                    onClick={() => void check()}
                    disabled={checking || name.trim() === ''}
                >
                    {checking && <Spinner className="size-3.5" />}
                    {t('onboarding.business.domain_check')}
                </Button>
            </div>

            {/* Taken: no names are suggested (Project Owner,
                2026-12-23), only one thin line on what to change. */}
            {result && taken && (
                <div
                    role="status"
                    data-test="domain-unavailable"
                    className={cn(
                        'flex items-start gap-2 rounded-lg border px-3 py-2 text-sm',
                        noticeTones.warning.surface,
                    )}
                >
                    <TriangleAlert
                        aria-hidden="true"
                        className="text-warning mt-0.5 size-4 shrink-0"
                    />
                    <p className="min-w-0">
                        <span className="font-semibold">
                            {t('onboarding.business.domain_unavailable_title')}
                        </span>{' '}
                        <span className="text-muted-foreground">
                            {t('onboarding.business.domain_unavailable_body')}
                        </span>
                    </p>
                </div>
            )}

            {result && !taken && (
                <div
                    className={cn(
                        'space-y-2 rounded-lg border px-3 py-2',
                        selected && noticeTones.success.surface,
                    )}
                    role="status"
                >
                    <div className="flex min-h-8 flex-wrap items-center gap-x-3 gap-y-2">
                        <span className="min-w-0 font-medium break-all">
                            {result.domain ?? name}
                        </span>
                        <StatusPill
                            tone={statusTone[result.status]}
                            label={
                                result.reason ??
                                t(
                                    `onboarding.business.domain_status.${result.status}`,
                                )
                            }
                        />
                        {result.status === 'available' &&
                            (selected ? (
                                <span
                                    className="text-success ms-auto inline-flex items-center gap-1.5 text-sm font-medium"
                                    data-test="domain-selected"
                                >
                                    <Check
                                        aria-hidden="true"
                                        className="size-4"
                                    />
                                    {t('onboarding.business.domain_selected')}
                                </span>
                            ) : (
                                <Button
                                    type="button"
                                    size="sm"
                                    className="ms-auto"
                                    onClick={() => setSelected(true)}
                                    data-test="domain-select"
                                >
                                    {t('onboarding.business.domain_select')}
                                </Button>
                            ))}
                    </div>
                    {(result.status === 'available' ||
                        result.status === 'unknown') && (
                        <p className="text-muted-foreground text-sm">
                            {result.disclaimer}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
