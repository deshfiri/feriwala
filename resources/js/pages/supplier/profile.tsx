import BanijAddressFields, {
    type PlaceForm,
} from '@/components/address-book/banij-address-fields';
import EditCard, { EditForm, EditFormActions } from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import type { StatusTone } from '@/lib/status';
import StatusPill from '@/components/status-pill';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import VendorSettingsFrame from '@/layouts/settings/vendor-settings-frame';
import { areas, districts } from '@/routes/supplier/locations';
import { update } from '@/routes/supplier/profile';

const districtsUrl = districts.url();
// Stable on purpose: the picker refetches whenever this changes.
const areasUrl = (district: string) => areas.url({ query: { district } });

export default function SupplierProfile({
    profile,
}: {
    profile: {
        reference: string;
        business_name: string;
        contact_person_name: string;
        business_address: string;
        business_place: PlaceForm | null;
        email: string;
        mobile: string;
        trade_licence_number: string | null;
        tax_identification_number: string | null;
        locale: string;
        status: { label: string; tone: StatusTone };
        member_since: string | null;
    };
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            <Head title={t('supplier.profile.title')} />

            <VendorSettingsFrame>
                <h1 className="sr-only">{t('supplier.profile.title')}</h1>

                {/* Laid out like every Banij detail page: four figures,
                    then the details with their Edit (Settings, 2026-12-27). */}

                <EditCard
                    badge={
                        <StatusPill
                            tone={profile.status.tone}
                            label={profile.status.label}
                        />
                    }
                    summary={[
                        {
                            label: t('supplier.fields.business_name'),
                            value: profile.business_name,
                        },
                        {
                            label: t('supplier.admin.suppliers.reference'),
                            value: profile.reference,
                        },
                        {
                            label: t('supplier.fields.email'),
                            value: (
                                <span className="inline-flex flex-wrap items-center gap-2">
                                    {profile.email}
                                    <StatusPill
                                        tone="success"
                                        label={t(
                                            'common.settings.profile.email_verified',
                                        )}
                                    />
                                </span>
                            ),
                        },
                        {
                            label: t('supplier.fields.mobile'),
                            value: (
                                <span className="inline-flex flex-wrap items-center gap-2">
                                    {profile.mobile}
                                    <StatusPill
                                        tone="success"
                                        label={t(
                                            'common.settings.profile.email_verified',
                                        )}
                                    />
                                </span>
                            ),
                        },
                        {
                            label: t('supplier.fields.contact_person_name'),
                            value: profile.contact_person_name,
                        },
                        {
                            label: t('supplier.fields.language'),
                            value: profile.locale === 'bn' ? 'বাংলা' : 'English',
                        },
                        {
                            label: t('supplier.fields.trade_licence_number'),
                            value: profile.trade_licence_number,
                        },
                        {
                            label: t(
                                'supplier.fields.tax_identification_number',
                            ),
                            value: profile.tax_identification_number,
                        },
                        {
                            label: t(
                                'common.settings.profile.figures.member_since',
                            ),
                            value: profile.member_since
                                ? new Date(
                                      profile.member_since,
                                  ).toLocaleDateString(locale, {
                                      month: 'long',
                                      year: 'numeric',
                                  })
                                : null,
                        },
                        {
                            label: t('supplier.fields.business_address'),
                            value: profile.business_address,
                            wide: true,
                        },
                    ]}
                    title={t('supplier.profile.details_title')}
                >
                    <EditForm
                        {...update.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormField
                                    label={t(
                                        'supplier.fields.contact_person_name',
                                    )}
                                    error={errors.contact_person_name}
                                    required
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="contact_person_name"
                                            defaultValue={
                                                profile.contact_person_name
                                            }
                                            required
                                            placeholder={t(
                                                'placeholder.person',
                                            )}
                                        />
                                    )}
                                </FormField>
                                {/* The Banij address format (D128); an
                                    older text address stays until replaced. */}
                                <BanijAddressFields
                                    name="business_address"
                                    label={t(
                                        'supplier.fields.business_address',
                                    )}
                                    initial={profile.business_place}
                                    oldText={profile.business_address}
                                    errors={errors}
                                    required
                                    districtsUrl={districtsUrl}
                                    areasUrl={areasUrl}
                                />
                                <FormField
                                    label={t('supplier.fields.language')}
                                    error={errors.locale}
                                    required
                                >
                                    {(field) => (
                                        <NativeSelect
                                            {...field}
                                            name="locale"
                                            defaultValue={profile.locale}
                                        >
                                            <option value="en">English</option>
                                            <option value="bn">বাংলা</option>
                                        </NativeSelect>
                                    )}
                                </FormField>
                                <EditFormActions
                                    processing={processing}
                                    saveLabel={t('supplier.profile.save')}
                                />
                            </>
                        )}
                    </EditForm>
                </EditCard>
            </VendorSettingsFrame>
        </>
    );
}
