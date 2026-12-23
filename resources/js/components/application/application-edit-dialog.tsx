import { Form } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import ApplicationEditController from '@/actions/App/Http/Controllers/Admin/ApplicationEditController';
import AreaPicker, {
    type AddressPlace,
} from '@/components/address-book/area-picker';
import CountryPicker from '@/components/forms/country-picker';
import type { CountryOption } from '@/components/forms/country-list';
import NativeSelect from '@/components/forms/native-select';
import ReasonTextarea from '@/components/forms/reason-textarea';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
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
import { areas, districts } from '@/routes/locations';

export type EditPart = 'personal' | 'business' | 'domain';

/** The application as Banij's edit opens it (D117), with its choices. */
export type ApplicationEditForm = {
    personal: { legal_name: string; country: string; nationality: string };
    business: {
        name: string;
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
};

const districtsUrl = districts.url();
const areasUrl = (district: string) => areas.url({ query: { district } });

/**
 * Banij correcting one part of a partner's application for them (D117). The
 * fields are filled with what is stored now; Save sends them through the
 * partner's own save, to the same records, with the reason on record.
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
    const [nationality, setNationality] = useState(form.personal.nationality);
    const action = ApplicationEditController[part].form(accountId);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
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
                                        />
                                    </Field>
                                    <Field
                                        id="edit-nationality"
                                        label={t(
                                            'onboarding.review.nationality',
                                        )}
                                        error={errors.nationality}
                                    >
                                        <CountryPicker
                                            id="edit-nationality"
                                            name="nationality"
                                            value={nationality}
                                            options={form.nationalities}
                                            label={t(
                                                'onboarding.review.nationality',
                                            )}
                                            onChange={setNationality}
                                        />
                                    </Field>
                                    <Field
                                        id="edit-country"
                                        label={t('onboarding.review.country')}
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
                                        />
                                    </Field>
                                    <input
                                        type="hidden"
                                        name="has_address"
                                        value="1"
                                    />
                                    <AreaPicker
                                        idPrefix="edit-business"
                                        initial={
                                            form.business.address?.location
                                        }
                                        districtsUrl={districtsUrl}
                                        areasUrl={areasUrl}
                                        error={errors.area_id}
                                        postcode={
                                            form.business.address?.postcode
                                        }
                                        postcodeName="postcode"
                                        postcodeError={errors.postcode}
                                    />
                                    <Field
                                        id="edit-detailed-address"
                                        label={t(
                                            'onboarding.details.detailed_address',
                                        )}
                                        error={errors.detailed_address}
                                    >
                                        <Input
                                            id="edit-detailed-address"
                                            name="detailed_address"
                                            required
                                            defaultValue={
                                                form.business.address
                                                    ?.detailed_address ?? ''
                                            }
                                        />
                                    </Field>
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
