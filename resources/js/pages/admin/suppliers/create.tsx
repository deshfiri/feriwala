import { Form, Head } from '@inertiajs/react';
import { useRef, useState } from 'react';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import ChoiceGroup from '@/components/forms/choice-group';
import FormField from '@/components/forms/form-field';
import PasswordGeneratorField from '@/components/forms/password-generator-field';
import ReasonTextarea from '@/components/forms/reason-textarea';
import SubmitButton from '@/components/forms/submit-button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import SupplierKycPreview from '@/components/suppliers/supplier-kyc-preview';
import type { SupplierKycTargeting } from '@/components/suppliers/supplier-kyc-preview';
import SupplierProfileFields from '@/components/suppliers/supplier-profile-fields';
import type { SupplierFormOptions } from '@/components/suppliers/supplier-profile-fields';
import type { PlaceForm } from '@/components/address-book/banij-address-fields';
import { useTranslation } from '@/hooks/use-translation';
import { index as suppliersIndex } from '@/routes/admin/suppliers';

type Props = SupplierFormOptions & {
    draft: {
        id: string;
        data: Record<string, string | null>;
        /** The Banij addresses it holds (D128). */
        places?: Record<string, PlaceForm | null>;
        updated_at: string;
        updated_by: string | null;
    } | null;
};

/**
 * Staff opening a Supplier account. Suppliers cannot register themselves:
 * this is the only way an account is created. The account starts pending
 * contact verification; nothing here verifies, passes KYC or activates it.
 *
 * What is typed can be kept as a draft and finished later. A draft never
 * holds a password.
 */
export default function CreateSupplier({
    dialling_codes,
    countries,
    business_types,
    draft,
}: Props) {
    const { t, locale } = useTranslation();
    const [mode, setMode] = useState<'set' | 'link'>('set');
    // What picks the Supplier's KYC batch, as typed so far.
    const [targeting, setTargeting] = useState<SupplierKycTargeting>({
        business_type: draft?.data.business_type ?? '',
        country_code: draft?.data.country_code ?? 'BD',
    });
    // Read when the form is sent; a ref, so the button that sent it decides.
    const asDraft = useRef(false);

    return (
        <>
            <Head title={t('supplier.onboarding.create_title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('supplier.onboarding.create_title')}
                    back={{
                        href: suppliersIndex(),
                        label: t('supplier.admin.suppliers.back'),
                    }}
                />

                {draft && (
                    <p className="text-muted-foreground mb-4 rounded-md border border-dashed px-3 py-2 text-sm">
                        {t('supplier.onboarding.draft_from', {
                            date: new Date(draft.updated_at).toLocaleString(
                                locale,
                            ),
                            name: draft.updated_by ?? '—',
                        })}
                    </p>
                )}

                <Form
                    {...ManagedSupplierController.store.form()}
                    className="space-y-6"
                    transform={(data) => ({
                        ...data,
                        save_as_draft: asDraft.current ? 1 : 0,
                        draft: draft?.id ?? '',
                        // A draft never keeps a password.
                        ...(asDraft.current
                            ? { password: '', password_confirmation: '' }
                            : {}),
                    })}
                >
                    {({ processing, errors }) => (
                        <>
                            <SectionCard
                                title={t(
                                    'supplier.onboarding.sections.details',
                                )}
                            >
                                <SupplierProfileFields
                                    options={{
                                        dialling_codes,
                                        countries,
                                        business_types,
                                    }}
                                    values={draft?.data ?? {}}
                                    places={draft?.places ?? null}
                                    errors={errors}
                                    onTargetingChange={setTargeting}
                                />
                            </SectionCard>

                            <SupplierKycPreview targeting={targeting} />

                            <SectionCard
                                title={t(
                                    'supplier.onboarding.sections.credentials',
                                )}
                                info={`${t('supplier.onboarding.login_with')} ${t('supplier.onboarding.starts_as')}`}
                            >
                                <div className="space-y-4">
                                    <ChoiceGroup
                                        name="password_mode"
                                        label={t(
                                            'managed_accounts.password_mode.title',
                                        )}
                                        value={mode}
                                        onChange={setMode}
                                        choices={(['set', 'link'] as const).map(
                                            (option) => ({
                                                value: option,
                                                label: t(
                                                    `supplier.onboarding.password_modes.${option}`,
                                                ),
                                            }),
                                        )}
                                    />

                                    {mode === 'set' && (
                                        <div className="space-y-3">
                                            <PasswordGeneratorField
                                                errors={errors}
                                            />
                                            <label className="flex items-center gap-2 text-sm">
                                                <input
                                                    type="hidden"
                                                    name="must_change_password"
                                                    value="0"
                                                />
                                                <input
                                                    type="checkbox"
                                                    name="must_change_password"
                                                    value="1"
                                                    defaultChecked
                                                />
                                                {t(
                                                    'supplier.onboarding.must_change_password',
                                                )}
                                            </label>
                                            <p className="text-muted-foreground text-xs">
                                                {t(
                                                    'supplier.onboarding.password_never_sent',
                                                )}
                                            </p>
                                        </div>
                                    )}
                                </div>
                            </SectionCard>

                            <SectionCard>
                                <div className="space-y-4">
                                    <FormField
                                        label={t(
                                            'managed_accounts.fields.reason',
                                        )}
                                        error={errors.reason}
                                        required
                                    >
                                        {(field) => (
                                            <ReasonTextarea
                                                context="supplier_create"
                                                {...field}
                                                name="reason"
                                                defaultValue={
                                                    draft?.data.reason ?? ''
                                                }
                                                required
                                            />
                                        )}
                                    </FormField>

                                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:flex-wrap sm:justify-end">
                                        <SubmitButton
                                            processing={processing}
                                            variant="outline"
                                            className="max-sm:w-full"
                                            formNoValidate
                                            onClick={() => {
                                                asDraft.current = true;
                                            }}
                                            data-test="save-supplier-draft"
                                        >
                                            {t(
                                                'supplier.onboarding.save_draft',
                                            )}
                                        </SubmitButton>
                                        <SubmitButton
                                            processing={processing}
                                            className="max-sm:w-full"
                                            onClick={() => {
                                                asDraft.current = false;
                                            }}
                                            data-test="create-supplier"
                                        >
                                            {t('supplier.onboarding.create')}
                                        </SubmitButton>
                                    </div>
                                </div>
                            </SectionCard>
                        </>
                    )}
                </Form>
            </PageContainer>
        </>
    );
}
