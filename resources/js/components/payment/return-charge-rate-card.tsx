import EditCard, { EditForm } from '@/components/edit-card';
import InputError from '@/components/input-error';
import SubmitButton from '@/components/forms/submit-button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

export type ReturnChargeSettings = {
    /** The rate, in percent, as an exact decimal string ("50.00"). */
    percent: string;
    max: string;
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * The return charge (D55): the share of an order's original delivery charge
 * a parcel coming back costs. 50% unless an administrator changes it here.
 */
export default function ReturnChargeRateCard({
    rate,
    canManage,
    form,
}: {
    rate: ReturnChargeSettings;
    canManage: boolean;
    form: FormTarget;
}) {
    const { t } = useTranslation();

    return (
        <EditCard
            canEdit={canManage}
            title={t('delivery_outcome.rate.title')}
            description={t('delivery_outcome.rate.description')}
            summary={[
                {
                    label: t('delivery_outcome.rate.percent'),
                    value: `${rate.percent}%`,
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
                            <Label htmlFor="return-charge-percent">
                                {t('delivery_outcome.rate.percent')}
                            </Label>
                            <Input
                                id="return-charge-percent"
                                name="percent"
                                type="number"
                                inputMode="decimal"
                                min={0}
                                max={rate.max}
                                step="0.01"
                                defaultValue={rate.percent}
                                required
                                aria-invalid={errors.percent ? true : undefined}
                            />
                            <InputError message={errors.percent} />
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
