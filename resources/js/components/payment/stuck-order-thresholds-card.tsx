import EditCard, { EditForm } from '@/components/edit-card';
import InputError from '@/components/input-error';
import SubmitButton from '@/components/forms/submit-button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

export type StuckOrderSettings = {
    /** Days per stage; 0 turns that stage's alert off. */
    days: Record<string, number>;
    max: number;
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * How many days an order may stand in one stage before it is flagged as stuck
 * (D58), one limit per stage an order is meant to move on from.
 */
export default function StuckOrderThresholdsCard({
    thresholds,
    canManage,
    form,
}: {
    thresholds: StuckOrderSettings;
    canManage: boolean;
    form: FormTarget;
}) {
    const { t } = useTranslation();
    const stages = Object.keys(thresholds.days);
    const days = (value: number) =>
        value === 0
            ? t('orders.stuck.settings.off')
            : value === 1
              ? t('orders.stuck.one_day')
              : t('orders.stuck.days', { count: value });

    return (
        <EditCard
            canEdit={canManage}
            title={t('orders.stuck.settings.title')}
            info={t('orders.stuck.settings.description')}
            summary={stages.map((stage) => ({
                label: t(`orders.stages.${stage}`),
                value: days(thresholds.days[stage]),
            }))}
        >
            <EditForm
                {...form}
                options={{ preserveScroll: true }}
                className="space-y-5"
            >
                {({ errors, processing }) => (
                    <>
                        <p className="text-muted-foreground text-sm">
                            {t('orders.stuck.settings.help')}
                        </p>
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            {stages.map((stage) => {
                                const error = errors[`days.${stage}`];

                                return (
                                    <div key={stage} className="grid gap-2">
                                        <Label htmlFor={`stuck-${stage}`}>
                                            {t(`orders.stages.${stage}`)}
                                        </Label>
                                        <Input
                                            id={`stuck-${stage}`}
                                            name={`days[${stage}]`}
                                            type="number"
                                            inputMode="numeric"
                                            min={0}
                                            max={thresholds.max}
                                            step="1"
                                            defaultValue={
                                                thresholds.days[stage]
                                            }
                                            required
                                            aria-invalid={
                                                error ? true : undefined
                                            }
                                            placeholder="3"
                                        />
                                        <InputError message={error} />
                                    </div>
                                );
                            })}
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
