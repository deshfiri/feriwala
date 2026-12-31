import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import OnboardingApplicationController from '@/actions/App/Http/Controllers/Erp/OnboardingApplicationController';
import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import CorrectionLine from '@/components/forms/correction-line';
import Notice from '@/components/notice';
import CorrectionNotice, {
    askedFor,
    type CorrectionField,
} from '@/components/onboarding/correction-notice';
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
    /** What was given at registration: the business uses it until another is typed. */
    personal: {
        mobile: string | null;
        mobile_country: string;
        mobile_number: string;
        email: string;
    };
    dialling_codes: DiallingCode[];
    /** What Banij asked to be fixed here (D117): its message and the exact fields. */
    correction: { feedback: string | null; fields?: CorrectionField[] } | null;
};

const districtsUrl = districts.url();
// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

const sameEmail = (one: string, other: string) =>
    one.trim().toLowerCase() === other.trim().toLowerCase();

/**
 * Onboarding step 6 (D39, D150): the name of the business, how to reach it, and
 * where it is. No domain is asked for.
 *
 * The mobile and email are filled in from registration, and may be changed with
 * nothing to verify (D153). The address may stay empty.
 */
export default function OnboardingBusiness({
    business,
    personal,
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

    const mobile = parsePhone(
        form.data.mobile_country,
        form.data.mobile_number,
    )?.e164;
    const mobileIsPersonal =
        (mobile !== undefined && mobile === personal.mobile) ||
        (form.data.mobile_country === personal.mobile_country &&
            form.data.mobile_number === personal.mobile_number);
    const emailIsPersonal = sameEmail(form.data.email, personal.email);

    // An area or a road makes the rest of the address needed; with neither
    // there is none.
    const hasAddress =
        form.data.area_id !== '' || form.data.detailed_address.trim() !== '';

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
                                    placeholder={t('placeholder.website')}
                                    autoComplete="organization"
                                    value={form.data.name}
                                    onChange={(event) =>
                                        form.setData('name', event.target.value)
                                    }
                                />
                            )}
                        </FormField>

                        <div className="grid gap-x-4 gap-y-5 sm:grid-cols-2">
                            <div className="min-w-0 space-y-3">
                                <MobileField
                                    label={t('onboarding.business.mobile')}
                                    help=""
                                    countries={dialling_codes}
                                    country={form.data.mobile_country}
                                    number={form.data.mobile_number}
                                    onCountryChange={(country) =>
                                        form.setData('mobile_country', country)
                                    }
                                    onNumberChange={(number) =>
                                        form.setData('mobile_number', number)
                                    }
                                    error={
                                        errors.mobile_number ??
                                        errors.mobile_country
                                    }
                                />
                                <CorrectionLine
                                    note={askedFor(
                                        correction?.fields,
                                        'business_mobile',
                                    )}
                                />
                            </div>
                            <FormField
                                label={t('onboarding.business.email')}
                                error={errors.email}
                                correction={askedFor(
                                    correction?.fields,
                                    'business_email',
                                )}
                                required
                            >
                                {(props) => (
                                    <Input
                                        {...props}
                                        type="email"
                                        name="email"
                                        autoComplete="email"
                                        placeholder="email@example.com"
                                        value={form.data.email}
                                        onChange={(event) =>
                                            form.setData(
                                                'email',
                                                event.target.value,
                                            )
                                        }
                                    />
                                )}
                            </FormField>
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
                                        placeholder={t(
                                            'address.banij.detailed_placeholder',
                                        )}
                                        value={form.data.detailed_address}
                                        onChange={(event) =>
                                            form.setData(
                                                'detailed_address',
                                                event.target.value,
                                            )
                                        }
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
