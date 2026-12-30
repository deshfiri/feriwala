import EditCard, { EditForm } from '@/components/edit-card';
import InputError from '@/components/input-error';
import SubmitButton from '@/components/forms/submit-button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

export type DeliveryAttemptSettings = {
    attempts: number;
    max: number;
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * How many times an order may be sent out before staff must refund or cancel
 * it instead (D56). 3 unless an administrator changes it here.
 */
export default function DeliveryAttemptLimitCard({
    limit,
    canManage,
    form,
}: {
    limit: DeliveryAttemptSettings;
    canManage: boolean;
    form: FormTarget;
}) {
    const { t } = useTranslation();

    return (
        <EditCard
            canEdit={canManage}
            title={t('undelivered.limit.title')}
            info={t('undelivered.limit.description')}
            summary={[
                {
                    label: t('undelivered.limit.attempts'),
                    value: String(limit.attempts),
                },
            ]}
        >
            <EditForm
                {...form}
                options={{ preserveScroll: true }}
                className="space-y-5"
            >
                {({ errors, processing }) => (
                    <>
                        <div className="grid max-w-48 gap-2">
                            <Label htmlFor="delivery-attempts">
                                {t('undelivered.limit.attempts')}
                            </Label>
                            <Input
                                id="delivery-attempts"
                                name="attempts"
                                type="number"
                                inputMode="numeric"
                                min={1}
                                max={limit.max}
                                step="1"
                                defaultValue={limit.attempts}
                                required
                                aria-invalid={
                                    errors.attempts ? true : undefined
                                }
                                placeholder="3"
                            />
                            <InputError message={errors.attempts} />
                        </div>

                        <SubmitButton processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
