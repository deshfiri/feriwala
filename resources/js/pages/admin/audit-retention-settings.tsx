import EditCard, { EditForm } from '@/components/edit-card';
import { Head } from '@inertiajs/react';
import AuditRetentionSettingsController from '@/actions/App/Http/Controllers/Admin/AuditRetentionSettingsController';
import InputError from '@/components/input-error';
import SubmitButton from '@/components/forms/submit-button';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

type Props = {
    settings: { days: number };
    maximum: number;
    can: { manage: boolean };
};

/**
 * How many days the activity log is kept (D26). Zero keeps it without limit.
 */
export default function AuditRetentionSettings({
    settings,
    maximum,
    can,
}: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('audit.retention.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('audit.retention.title')}
                    description={t('audit.retention.description')}
                />

                <EditCard
                    canEdit={can.manage}
                    summary={[
                        {
                            label: t('audit.retention.days'),
                            value:
                                settings.days === 0
                                    ? t('audit.retention_off')
                                    : t('audit.retention_note', {
                                          days: settings.days,
                                      }),
                            wide: true,
                        },
                    ]}
                    title={t('audit.retention.section')}
                    description={t('audit.retention.section_help')}
                >
                    {can.manage ? (
                        <EditForm
                            {...AuditRetentionSettingsController.update.form()}
                            options={{ preserveScroll: true }}
                            className="space-y-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid max-w-48 gap-2">
                                        <Label htmlFor="retention-days">
                                            {t('audit.retention.days')}
                                        </Label>
                                        <Input
                                            id="retention-days"
                                            name="days"
                                            type="number"
                                            inputMode="numeric"
                                            min={0}
                                            max={maximum}
                                            step={1}
                                            defaultValue={settings.days}
                                            required
                                            aria-invalid={
                                                errors.days ? true : undefined
                                            }
                                        />
                                        <InputError message={errors.days} />
                                    </div>

                                    <p className="text-warning text-sm">
                                        {t('audit.retention.warning')}
                                    </p>

                                    <SubmitButton processing={processing}>
                                        {t('common.actions.save')}
                                    </SubmitButton>
                                </>
                            )}
                        </EditForm>
                    ) : (
                        <div className="space-y-2 text-sm">
                            <p className="font-medium">
                                {settings.days === 0
                                    ? t('audit.retention_off')
                                    : t('audit.retention_note', {
                                          days: settings.days,
                                      })}
                            </p>
                            <p className="text-muted-foreground">
                                {t('audit.retention.read_only')}
                            </p>
                        </div>
                    )}
                </EditCard>
            </PageContainer>
        </>
    );
}
