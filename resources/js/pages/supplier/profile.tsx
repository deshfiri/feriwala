import BanijAddressFields, {
    type PlaceForm,
} from '@/components/address-book/banij-address-fields';
import EditCard, { EditForm } from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SubmitButton from '@/components/forms/submit-button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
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
    };
}) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('supplier.profile.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('supplier.profile.title')}
                    description={t('supplier.profile.description')}
                />

                <SectionCard
                    title={profile.business_name}
                    description={profile.reference}
                >
                    <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                        {[
                            [t('supplier.fields.email'), profile.email],
                            [t('supplier.fields.mobile'), profile.mobile],
                            [
                                t('supplier.fields.trade_licence_number'),
                                profile.trade_licence_number,
                            ],
                            [
                                t('supplier.fields.tax_identification_number'),
                                profile.tax_identification_number,
                            ],
                        ].map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-muted-foreground text-xs">
                                    {label}
                                </dt>
                                <dd className="font-medium break-words">
                                    {value ?? '—'}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </SectionCard>

                <EditCard
                    summary={[
                        {
                            label: t('supplier.fields.contact_person_name'),
                            value: profile.contact_person_name,
                        },
                        {
                            label: t('supplier.fields.language'),
                            value: profile.locale === 'bn' ? 'বাংলা' : 'English',
                        },
                        {
                            label: t('supplier.fields.business_address'),
                            value: profile.business_address,
                            wide: true,
                        },
                    ]}
                    title={t('supplier.profile.title')}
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
                                <SubmitButton processing={processing}>
                                    {t('supplier.profile.save')}
                                </SubmitButton>
                            </>
                        )}
                    </EditForm>
                </EditCard>
            </PageContainer>
        </>
    );
}
