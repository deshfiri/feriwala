import { Form } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import ApplicationEditController from '@/actions/App/Http/Controllers/Admin/ApplicationEditController';
import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import CountryPicker from '@/components/forms/country-picker';
import type { CountryOption } from '@/components/forms/country-list';
import NativeSelect from '@/components/forms/native-select';
import type { DiallingCode } from '@/components/forms/phone-field';
import PhoneFormInput from '@/components/forms/phone-form-input';
import ReasonTextarea from '@/components/forms/reason-textarea';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { readPhone } from '@/lib/phone';
import { areas, districts } from '@/routes/locations';

export type EditPart = 'personal' | 'business' | 'domain';

/** The application as Banij's edit opens it (D117, D120), with its choices. */
export type ApplicationEditForm = {
    personal: {
        legal_name: string;
        country: string;
        nationality: string;
        email: string;
        mobile: string | null;
        /** The country that issued the identity document; null before any were sent. */
        issuing_country: string | null;
        email_verified: boolean;
        mobile_verified: boolean;
        /** Whether this viewer may verify a sign-in contact by hand, with no code. */
        can_verify_email: boolean;
        can_verify_mobile: boolean;
    };
    business: {
        name: string;
        /** Null means the sign-in mobile or email is used. */
        mobile: string | null;
        email: string | null;
        address: {
            detailed_address: string;
            postcode: string | null;
            location: AddressPlace;
        } | null;
    };
    domain: { name: string; extension: string };
    countries: CountryOption[];
    nationalities: { value: string; label: string }[];
    extensions: string[];
    dialling_codes: DiallingCode[];
};

const districtsUrl = districts.url();
const areasUrl = (district: string) => areas.url({ query: { district } });

/**
 * Banij correcting one part of a partner's application for them (D117), any
 * field of it (D120). The fields are filled with what is stored now; Save
 * sends them through the partner's own save, to the same records, with the
 * reason on record. A business mobile or email set here needs no code: Banij
 * vouches for it.
 */
export default function ApplicationEditDialog({
    accountId,
    part,
    form,
    onClose,
}: {
    accountId: string;
    part: EditPart;
    form: ApplicationEditForm;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [country, setCountry] = useState(form.personal.country);
    const [issuingCountry, setIssuingCountry] = useState(
        form.personal.issuing_country ?? '',
    );
    const [ownMobile, setOwnMobile] = useState(form.business.mobile !== null);
    const [ownEmail, setOwnEmail] = useState(form.business.email !== null);
    const [hasAddress, setHasAddress] = useState(
        form.business.address !== null,
    );
    const [verifyMobile, setVerifyMobile] = useState(false);
    const [verifyEmail, setVerifyEmail] = useState(false);
    const action = ApplicationEditController[part].form(accountId);
    const signInMobile =
        readPhone(form.personal.mobile)?.shown ?? form.personal.mobile ?? '';

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {t(`activation.edit.title.${part}`)}
                    </DialogTitle>
                    <DialogDescription>
                        {t('activation.edit.description')}
                    </DialogDescription>
                </DialogHeader>
                <Form
                    {...action}
                    options={{ preserveScroll: true }}
                    onSuccess={onClose}
                    className="space-y-4"
                >
                    {({ errors, processing }) => (
                        <>
                            {part === 'personal' && (
                                <>
                                    <Field
                                        id="edit-legal-name"
                                        label={t(
                                            'activation.details.legal_name',
                                        )}
                                        error={errors.legal_name}
                                    >
                                        <Input
                                            id="edit-legal-name"
                                            name="legal_name"
                                            required
                                            defaultValue={
                                                form.personal.legal_name
                                            }
                                            placeholder={t(
                                                'placeholder.legal_name',
                                            )}
                                        />
                                    </Field>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <Field
                                            id="edit-country"
                                            label={t(
                                                'onboarding.review.country',
                                            )}
                                            error={errors.country}
                                        >
                                            <CountryPicker
                                                id="edit-country"
                                                name="country"
                                                value={country}
                                                options={form.countries}
                                                label={t(
                                                    'onboarding.review.country',
                                                )}
                                                onChange={setCountry}
                                            />
                                        </Field>
                                        {form.personal.issuing_country !==
                                            null && (
                                            <Field
                                                id="edit-issuing-country"
                                                label={t(
                                                    'activation.details.issuing_country',
                                                )}
                                                error={errors.issuing_country}
                                            >
                                                <CountryPicker
                                                    id="edit-issuing-country"
                                                    name="issuing_country"
                                                    value={issuingCountry}
                                                    options={form.nationalities}
                                                    label={t(
                                                        'activation.details.issuing_country',
                                                    )}
                                                    onChange={setIssuingCountry}
                                                />
                                            </Field>
                                        )}
                                    </div>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="space-y-3">
                                            <Field
                                                id="edit-sign-in-mobile"
                                                label={t(
                                                    'activation.details.login_mobile',
                                                )}
                                                error={errors.mobile}
                                            >
                                                <PhoneFormInput
                                                    id="edit-sign-in-mobile"
                                                    name="mobile"
                                                    codes={form.dialling_codes}
                                                    defaultValue={
                                                        form.personal.mobile
                                                    }
                                                    defaultCountry={country}
                                                    hideMessage={
                                                        errors.mobile !==
                                                        undefined
                                                    }
                                                    required
                                                />
                                            </Field>
                                            {!form.personal.mobile_verified &&
                                                form.personal
                                                    .can_verify_mobile && (
                                                    <VerifyToggle
                                                        id="edit-verify-mobile"
                                                        name="verify_mobile"
                                                        checked={verifyMobile}
                                                        onChange={
                                                            setVerifyMobile
                                                        }
                                                    />
                                                )}
                                        </div>
                                        <div className="space-y-3">
                                            <Field
                                                id="edit-sign-in-email"
                                                label={t(
                                                    'activation.details.login_email',
                                                )}
                                                error={errors.email}
                                            >
                                                <Input
                                                    id="edit-sign-in-email"
                                                    name="email"
                                                    type="email"
                                                    required
                                                    defaultValue={
                                                        form.personal.email
                                                    }
                                                    placeholder="email@example.com"
                                                />
                                            </Field>
                                            {!form.personal.email_verified &&
                                                form.personal
                                                    .can_verify_email && (
                                                    <VerifyToggle
                                                        id="edit-verify-email"
                                                        name="verify_email"
                                                        checked={verifyEmail}
                                                        onChange={
                                                            setVerifyEmail
                                                        }
                                                    />
                                                )}
                                        </div>
                                    </div>
                                </>
                            )}

                            {part === 'business' && (
                                <>
                                    <Field
                                        id="edit-business-name"
                                        label={t(
                                            'activation.details.business_name',
                                        )}
                                        error={errors.name}
                                    >
                                        <Input
                                            id="edit-business-name"
                                            name="name"
                                            required
                                            defaultValue={form.business.name}
                                            placeholder={t(
                                                'placeholder.business',
                                            )}
                                        />
                                    </Field>
                                    <div className="grid gap-4 border-t pt-4 sm:grid-cols-2">
                                        <div className="space-y-3">
                                            <Toggle
                                                id="edit-own-mobile"
                                                checked={!ownMobile}
                                                onChange={(same) =>
                                                    setOwnMobile(!same)
                                                }
                                                label={t(
                                                    'activation.edit.use_owner_mobile',
                                                    { mobile: signInMobile },
                                                )}
                                            />
                                            <input
                                                type="hidden"
                                                name="use_personal_mobile"
                                                value={ownMobile ? '0' : '1'}
                                            />
                                            {ownMobile && (
                                                <Field
                                                    id="edit-business-mobile"
                                                    label={t(
                                                        'activation.details.business_mobile',
                                                    )}
                                                    error={errors.mobile}
                                                >
                                                    <PhoneFormInput
                                                        id="edit-business-mobile"
                                                        name="mobile"
                                                        codes={
                                                            form.dialling_codes
                                                        }
                                                        defaultValue={
                                                            form.business.mobile
                                                        }
                                                        defaultCountry={
                                                            form.personal
                                                                .country
                                                        }
                                                        hideMessage={
                                                            errors.mobile !==
                                                            undefined
                                                        }
                                                        required
                                                    />
                                                </Field>
                                            )}
                                        </div>
                                        <div className="space-y-3">
                                            <Toggle
                                                id="edit-own-email"
                                                checked={!ownEmail}
                                                onChange={(same) =>
                                                    setOwnEmail(!same)
                                                }
                                                label={t(
                                                    'activation.edit.use_owner_email',
                                                    {
                                                        email: form.personal
                                                            .email,
                                                    },
                                                )}
                                            />
                                            <input
                                                type="hidden"
                                                name="use_personal_email"
                                                value={ownEmail ? '0' : '1'}
                                            />
                                            {ownEmail && (
                                                <Field
                                                    id="edit-business-email"
                                                    label={t(
                                                        'activation.details.business_email',
                                                    )}
                                                    error={errors.email}
                                                >
                                                    <Input
                                                        id="edit-business-email"
                                                        name="email"
                                                        type="email"
                                                        required
                                                        defaultValue={
                                                            form.business
                                                                .email ?? ''
                                                        }
                                                        placeholder="email@example.com"
                                                    />
                                                </Field>
                                            )}
                                        </div>
                                    </div>
                                    <div className="space-y-4 border-t pt-4">
                                        {/* An address on record stays: it
                                            can be changed, not taken away. */}
                                        {form.business.address === null && (
                                            <Toggle
                                                id="edit-has-address"
                                                checked={hasAddress}
                                                onChange={setHasAddress}
                                                label={t(
                                                    'activation.edit.add_address',
                                                )}
                                            />
                                        )}
                                        <input
                                            type="hidden"
                                            name="has_address"
                                            value={hasAddress ? '1' : '0'}
                                        />
                                        {hasAddress && (
                                            <>
                                                <AreaPicker
                                                    idPrefix="edit-business"
                                                    initial={
                                                        form.business.address
                                                            ?.location
                                                    }
                                                    districtsUrl={districtsUrl}
                                                    areasUrl={areasUrl}
                                                    error={errors.area_id}
                                                    postcode={
                                                        form.business.address
                                                            ?.postcode
                                                    }
                                                    postcodeName="postcode"
                                                    postcodeError={
                                                        errors.postcode
                                                    }
                                                />
                                                <Field
                                                    id="edit-detailed-address"
                                                    label={t(
                                                        'onboarding.details.detailed_address',
                                                    )}
                                                    error={
                                                        errors.detailed_address
                                                    }
                                                >
                                                    <Input
                                                        id="edit-detailed-address"
                                                        name="detailed_address"
                                                        required
                                                        defaultValue={
                                                            form.business
                                                                .address
                                                                ?.detailed_address ??
                                                            ''
                                                        }
                                                        placeholder={t(
                                                            'address.banij.detailed_placeholder',
                                                        )}
                                                    />
                                                </Field>
                                            </>
                                        )}
                                    </div>
                                </>
                            )}

                            {part === 'domain' && (
                                <div className="grid grid-cols-[1fr_auto] items-start gap-2">
                                    <Field
                                        id="edit-domain-name"
                                        label={t('activation.details.domain')}
                                        error={errors.domain_name}
                                    >
                                        <Input
                                            id="edit-domain-name"
                                            name="domain_name"
                                            required
                                            className="font-mono"
                                            defaultValue={form.domain.name}
                                            placeholder="myshop.com"
                                        />
                                    </Field>
                                    <Field
                                        id="edit-domain-extension"
                                        label={t('activation.edit.extension')}
                                        error={errors.domain_extension}
                                    >
                                        <NativeSelect
                                            id="edit-domain-extension"
                                            name="domain_extension"
                                            className="font-mono"
                                            defaultValue={form.domain.extension}
                                        >
                                            {form.extensions.map(
                                                (extension) => (
                                                    <option
                                                        key={extension}
                                                        value={extension}
                                                    >
                                                        {extension}
                                                    </option>
                                                ),
                                            )}
                                        </NativeSelect>
                                    </Field>
                                </div>
                            )}

                            <Field
                                id="edit-reason"
                                label={t('activation.edit.reason')}
                                error={errors.reason}
                            >
                                <ReasonTextarea
                                    context="account_details"
                                    id="edit-reason"
                                    name="reason"
                                    rows={2}
                                    required
                                />
                            </Field>

                            <DialogFooter className="gap-2 sm:gap-2">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={onClose}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('common.actions.save')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}

function Field({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

function Toggle({
    id,
    checked,
    onChange,
    label,
}: {
    id: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
}) {
    return (
        <div className="flex items-start gap-2">
            <Checkbox
                id={id}
                checked={checked}
                onCheckedChange={(value) => onChange(value === true)}
            />
            <Label htmlFor={id} className="text-sm leading-snug font-normal">
                {label}
            </Label>
        </div>
    );
}

/** Banij vouching for an unverified sign-in contact, with no code (D120). */
function VerifyToggle({
    id,
    name,
    checked,
    onChange,
}: {
    id: string;
    name: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
}) {
    const { t } = useTranslation();

    return (
        <>
            <Toggle
                id={id}
                checked={checked}
                onChange={onChange}
                label={t('activation.edit.verify_without_code')}
            />
            <input type="hidden" name={name} value={checked ? '1' : '0'} />
        </>
    );
}
