import { Head, Link, router, useForm, useHttp } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import OnboardingApplicationController from '@/actions/App/Http/Controllers/Erp/OnboardingApplicationController';
import CountryPicker from '@/components/forms/country-picker';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import Notice from '@/components/notice';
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
import PhoneText from '@/components/phone-text';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

type Option = { value: string; label: string };

type Props = {
    details: {
        legal_name: string;
        email: string;
        email_verified: boolean;
        mobile: string | null;
        mobile_country: string;
        mobile_number: string;
        mobile_verified: boolean;
        country: string;
        nationality: string | null;
    };
    countries: Option[];
    nationalities: Option[];
    dialling_codes: DiallingCode[];
    /** What Banij asked to be fixed here (D117): its message and the exact fields. */
    correction: { feedback: string | null; fields?: CorrectionField[] } | null;
};

/**
 * Onboarding step 5 (D39, D113): who the owner is, as on their ID.
 *
 * Name, country and nationality are typed here. The email and mobile were
 * proved at registration and are shown as they are, each with whether it is
 * verified; the mobile is changed in place, with a code to the new number.
 * Date of birth and address are asked in KYC.
 */
export default function OnboardingDetails({
    details,
    countries,
    nationalities,
    dialling_codes,
    correction,
}: Props) {
    const { t } = useTranslation();
    const [changing, setChanging] = useState(false);
    const form = useForm({
        legal_name: details.legal_name,
        country: details.country,
        nationality: details.nationality ?? details.country,
    });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.submit(OnboardingApplicationController.updateDetails(), {
            preserveScroll: true,
        });
    };

    const verifiedPill = (verified: boolean) => (
        <StatusPill
            tone={verified ? 'success' : 'warning'}
            label={t(
                verified
                    ? 'onboarding.details.verified'
                    : 'onboarding.details.not_verified',
            )}
        />
    );

    return (
        <>
            <Head title={t('onboarding.details.title')} />

            <PageContainer width="form">
                <OnboardingSteps />
                <PageHeader
                    title={t('onboarding.details.title')}
                    description={t('onboarding.details.description')}
                />

                <form onSubmit={save} className="space-y-6">
                    {correction && (
                        <CorrectionNotice
                            fields={correction.fields}
                            feedback={correction.feedback}
                        />
                    )}

                    <SectionCard title={t('onboarding.details.identity')}>
                        <div className="space-y-4">
                            <FormField
                                label={t('onboarding.details.legal_name')}
                                error={form.errors.legal_name}
                                correction={askedFor(
                                    correction?.fields,
                                    'legal_name',
                                )}
                                required
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        name="legal_name"
                                        autoComplete="name"
                                        value={form.data.legal_name}
                                        onChange={(event) =>
                                            form.setData(
                                                'legal_name',
                                                event.target.value,
                                            )
                                        }
                                    />
                                )}
                            </FormField>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField
                                    label={t('onboarding.details.country')}
                                    error={form.errors.country}
                                    correction={askedFor(
                                        correction?.fields,
                                        'country',
                                    )}
                                    required
                                >
                                    {(props) => (
                                        <CountryPicker
                                            {...props}
                                            name="country"
                                            label={t(
                                                'onboarding.details.country',
                                            )}
                                            value={form.data.country}
                                            options={countries}
                                            onChange={(value) =>
                                                form.setData('country', value)
                                            }
                                        />
                                    )}
                                </FormField>

                                <FormField
                                    label={t('onboarding.details.nationality')}
                                    error={form.errors.nationality}
                                    correction={askedFor(
                                        correction?.fields,
                                        'nationality',
                                    )}
                                    required
                                >
                                    {(props) => (
                                        <CountryPicker
                                            {...props}
                                            name="nationality"
                                            label={t(
                                                'onboarding.details.nationality',
                                            )}
                                            value={form.data.nationality}
                                            options={nationalities}
                                            onChange={(value) =>
                                                form.setData(
                                                    'nationality',
                                                    value,
                                                )
                                            }
                                        />
                                    )}
                                </FormField>
                            </div>
                        </div>
                    </SectionCard>

                    {/* A verified email or mobile stays as it is while the
                        account is set up (Project Owner, 2026-12-23): it is
                        changed in Settings later, or by support if wrong. */}
                    <SectionCard
                        title={t('onboarding.details.contact')}
                        description={t('onboarding.details.contact_locked')}
                        actions={
                            <Button asChild variant="outline" size="sm">
                                <Link href="/support">
                                    {t('onboarding.status.contact_support')}
                                </Link>
                            </Button>
                        }
                    >
                        <dl className="divide-y">
                            <ContactRow
                                label={t('onboarding.details.email')}
                                value={details.email}
                                pill={verifiedPill(details.email_verified)}
                            />
                            <ContactRow
                                label={t('onboarding.mobile.number')}
                                value={<PhoneText number={details.mobile} />}
                                pill={verifiedPill(details.mobile_verified)}
                                action={
                                    details.mobile_verified ? undefined : (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() => setChanging(true)}
                                        >
                                            {t('onboarding.details.verify')}
                                        </Button>
                                    )
                                }
                            />
                        </dl>
                    </SectionCard>

                    {(form.errors as Record<string, string>).onboarding && (
                        <Notice tone="danger">
                            {(form.errors as Record<string, string>).onboarding}
                        </Notice>
                    )}

                    <div className="flex justify-end">
                        <SubmitButton processing={form.processing}>
                            {t('onboarding.details.save')}
                        </SubmitButton>
                    </div>
                </form>
            </PageContainer>

            <ChangeMobileDialog
                open={changing}
                onOpenChange={setChanging}
                dialling_codes={dialling_codes}
                country={details.mobile_country}
                number={details.mobile_verified ? '' : details.mobile_number}
            />
        </>
    );
}

function ContactRow({
    label,
    value,
    pill,
    action,
}: {
    label: string;
    value: React.ReactNode;
    pill: React.ReactNode;
    action?: React.ReactNode;
}) {
    return (
        <div className="grid min-h-9 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0 sm:grid-cols-[10rem_minmax(0,1fr)_auto]">
            <dt className="text-muted-foreground col-start-1 row-start-1 text-sm">
                {label}
            </dt>
            <dd className="col-span-2 col-start-1 row-start-2 flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 sm:col-span-1 sm:col-start-2 sm:row-start-1">
                <span className="font-medium break-all">{value}</span>
                {pill}
            </dd>
            {action ? (
                <div className="col-start-2 row-start-1 justify-self-end sm:col-start-3">
                    {action}
                </div>
            ) : null}
        </div>
    );
}

/**
 * A new mobile for the owner, proved before it is taken (D113): the number,
 * a code sent to it, and the code typed back. The current number stays until
 * then.
 */
function ChangeMobileDialog({
    open,
    onOpenChange,
    dialling_codes,
    country,
    number,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    dialling_codes: DiallingCode[];
    country: string;
    number: string;
}) {
    const { t } = useTranslation();
    const [sentTo, setSentTo] = useState<string | null>(null);
    const [confirming, setConfirming] = useState(false);
    const [confirmError, setConfirmError] = useState<string>();
    const http = useHttp<
        { mobile_country: string; mobile_number: string },
        { sent: boolean; mobile: string }
    >({ mobile_country: country, mobile_number: number });

    const send = () => {
        setConfirmError(undefined);
        http.submit(OnboardingApplicationController.sendOwnerMobileCode())
            .then((answer) => setSentTo(answer.mobile))
            .catch(() => undefined);
    };

    const confirm = (code: string) => {
        setConfirming(true);
        router.put(
            OnboardingApplicationController.confirmOwnerMobile.url(),
            { ...http.data, code },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSentTo(null);
                    onOpenChange(false);
                },
                onError: (errors) =>
                    setConfirmError(
                        errors.code ??
                            errors.mobile_number ??
                            errors.onboarding,
                    ),
                onFinish: () => setConfirming(false),
            },
        );
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    setSentTo(null);
                }
                onOpenChange(next);
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t('onboarding.contact.change_mobile')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('onboarding.contact.change_mobile_hint')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <MobileField
                        label={t('onboarding.contact.new_mobile')}
                        help=""
                        countries={dialling_codes}
                        country={http.data.mobile_country}
                        number={http.data.mobile_number}
                        onCountryChange={(value) => {
                            setSentTo(null);
                            http.setData('mobile_country', value);
                        }}
                        onNumberChange={(value) => {
                            setSentTo(null);
                            http.setData('mobile_number', value);
                        }}
                        error={
                            http.errors.mobile_number ??
                            http.errors.mobile_country
                        }
                        disabled={http.processing || confirming}
                    />

                    {sentTo === null ? (
                        <div className="space-y-2">
                            <Button
                                type="button"
                                onClick={send}
                                disabled={
                                    http.processing ||
                                    http.data.mobile_number.trim() === ''
                                }
                            >
                                {http.processing && (
                                    <Spinner className="size-3.5" />
                                )}
                                {t('onboarding.contact.send_code')}
                            </Button>
                            {(http.errors as Record<string, string>).code && (
                                <p className="text-danger text-sm">
                                    {
                                        (http.errors as Record<string, string>)
                                            .code
                                    }
                                </p>
                            )}
                        </div>
                    ) : (
                        <CodeEntry
                            sentTo={sentTo}
                            error={confirmError}
                            processing={confirming}
                            onConfirm={confirm}
                            onResend={send}
                        />
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}
