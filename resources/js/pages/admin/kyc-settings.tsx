import { Head } from '@inertiajs/react';
import KycSettingsController from '@/actions/App/Http/Controllers/Admin/KycSettingsController';
import EditCard, { EditForm } from '@/components/edit-card';
import SubmitButton from '@/components/forms/submit-button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

type Props = {
    settings: {
        asks_again: boolean;
        documents: string[];
        newly_required: boolean;
    };
    documents: { value: string; label: string }[];
    can: { manage: boolean };
};

/**
 * Settings → KYC: whether a passport, driving licence or trade licence is
 * asked for again once it reaches its expiry date, and which of them (D111);
 * whether a document made required is asked of accounts verified without it
 * (D114). Shown as text; Edit opens the form (owner, 2026-12-15).
 */
export default function KycSettings({ settings, documents, can }: Props) {
    const { t } = useTranslation();
    const chosen = documents
        .filter((document) => settings.documents.includes(document.value))
        .map((document) => document.label);

    return (
        <>
            <Head title={t('kyc.expiry.page_title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('kyc.expiry.page_title')}
                    description={t('kyc.expiry.page_description')}
                />

                <EditCard
                    title={t('kyc.expiry.title')}
                    description={t('kyc.expiry.description')}
                    canEdit={can.manage}
                    summary={[
                        {
                            label: t('kyc.expiry.asks_again'),
                            value: settings.asks_again,
                            wide: true,
                        },
                        {
                            label: t('kyc.expiry.documents'),
                            value: settings.asks_again
                                ? chosen.join(', ') || t('kyc.expiry.none')
                                : t('kyc.expiry.off'),
                            wide: true,
                        },
                    ]}
                >
                    <EditForm
                        {...KycSettingsController.update.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-5"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="flex items-center gap-3">
                                    {/* A hidden false ahead of the box: an
                                        unticked box sends nothing, and
                                        "nothing" is not "off". */}
                                    <input
                                        type="hidden"
                                        name="asks_again"
                                        value="0"
                                    />
                                    <input
                                        id="kyc-expiry-asks-again"
                                        type="checkbox"
                                        name="asks_again"
                                        value="1"
                                        defaultChecked={settings.asks_again}
                                        className="accent-brand size-4"
                                    />
                                    <Label htmlFor="kyc-expiry-asks-again">
                                        {t('kyc.expiry.asks_again')}
                                    </Label>
                                </div>

                                <fieldset className="space-y-2.5">
                                    <legend className="mb-2 text-sm font-medium">
                                        {t('kyc.expiry.documents')}
                                    </legend>
                                    {/* Nothing ticked still sends the list, empty. */}
                                    <input
                                        type="hidden"
                                        name="documents"
                                        value=""
                                    />
                                    {documents.map((document) => (
                                        <div
                                            key={document.value}
                                            className="flex items-center gap-3"
                                        >
                                            <input
                                                id={`kyc-expiry-${document.value}`}
                                                type="checkbox"
                                                name="documents[]"
                                                value={document.value}
                                                defaultChecked={settings.documents.includes(
                                                    document.value,
                                                )}
                                                className="accent-brand size-4"
                                            />
                                            <Label
                                                htmlFor={`kyc-expiry-${document.value}`}
                                                className="font-normal"
                                            >
                                                {document.label}
                                            </Label>
                                        </div>
                                    ))}
                                    {errors.documents && (
                                        <p className="text-danger text-sm font-medium">
                                            {errors.documents}
                                        </p>
                                    )}
                                </fieldset>

                                <SubmitButton processing={processing}>
                                    {t('common.actions.save')}
                                </SubmitButton>
                            </>
                        )}
                    </EditForm>
                </EditCard>

                <EditCard
                    title={t('kyc.reverify.title')}
                    description={t('kyc.reverify.description')}
                    canEdit={can.manage}
                    summary={[
                        {
                            label: t('kyc.reverify.asks'),
                            value: settings.newly_required,
                            wide: true,
                        },
                    ]}
                >
                    <EditForm
                        {...KycSettingsController.updateNewlyRequired.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-5"
                    >
                        {({ processing }) => (
                            <>
                                <div className="flex items-center gap-3">
                                    {/* Unticked sends nothing: the hidden
                                        false says "off". */}
                                    <input
                                        type="hidden"
                                        name="newly_required"
                                        value="0"
                                    />
                                    <input
                                        id="kyc-newly-required"
                                        type="checkbox"
                                        name="newly_required"
                                        value="1"
                                        defaultChecked={settings.newly_required}
                                        className="accent-brand size-4"
                                    />
                                    <Label htmlFor="kyc-newly-required">
                                        {t('kyc.reverify.asks')}
                                    </Label>
                                </div>

                                <SubmitButton processing={processing}>
                                    {t('common.actions.save')}
                                </SubmitButton>
                            </>
                        )}
                    </EditForm>
                </EditCard>
            </PageContainer>
        </>
    );
}
