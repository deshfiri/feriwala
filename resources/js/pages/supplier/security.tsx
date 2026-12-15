import EditCard, { EditForm } from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import FormField from '@/components/forms/form-field';
import SubmitButton from '@/components/forms/submit-button';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import PageContainer from '@/components/page-container';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import PasswordInput from '@/components/password-input';
import { useTranslation } from '@/hooks/use-translation';
import { destroy, registrationOptions, store } from '@/routes/supplier/passkey';
import { update } from '@/routes/supplier/security/password';

export default function SupplierSecurity({
    must_change_password = false,
    canManagePasskeys,
    passkeys,
}: {
    must_change_password?: boolean;
} & Pick<ManagePasskeysProps, 'canManagePasskeys' | 'passkeys'>) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('supplier.security.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('supplier.security.title')}
                    description={t('supplier.security.description')}
                />

                {must_change_password && (
                    <Notice tone="warning" className="mb-4" role="alert">
                        {t('supplier.security.must_change')}
                    </Notice>
                )}

                <EditCard
                    summary={[
                        {
                            label: t('supplier.fields.password'),
                            value: '••••••••',
                        },
                    ]}
                    title={t('supplier.fields.password')}
                >
                    <EditForm
                        {...update.form()}
                        resetOnSuccess
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <FormField
                                    label={t(
                                        'supplier.fields.current_password',
                                    )}
                                    error={errors.current_password}
                                    required
                                >
                                    {(field) => (
                                        <PasswordInput
                                            {...field}
                                            name="current_password"
                                            autoComplete="current-password"
                                            required
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t('supplier.fields.password')}
                                    error={errors.password}
                                    required
                                >
                                    {(field) => (
                                        <PasswordInput
                                            {...field}
                                            name="password"
                                            autoComplete="new-password"
                                            required
                                        />
                                    )}
                                </FormField>
                                <FormField
                                    label={t(
                                        'supplier.fields.password_confirmation',
                                    )}
                                    required
                                >
                                    {(field) => (
                                        <PasswordInput
                                            {...field}
                                            name="password_confirmation"
                                            autoComplete="new-password"
                                            required
                                        />
                                    )}
                                </FormField>
                                <SubmitButton processing={processing}>
                                    {t('supplier.security.save')}
                                </SubmitButton>
                            </>
                        )}
                    </EditForm>
                </EditCard>

                <ManagePasskeys
                    canManagePasskeys={canManagePasskeys}
                    passkeys={passkeys}
                    routes={{
                        options: registrationOptions.url(),
                        submit: store.url(),
                        destroy: (id) => destroy.url(id),
                    }}
                />
            </PageContainer>
        </>
    );
}
