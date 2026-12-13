import { useState } from 'react';
import EditCard, { EditForm } from '@/components/edit-card';
import ChoiceGroup from '@/components/forms/choice-group';
import SubmitButton from '@/components/forms/submit-button';
import InputError from '@/components/input-error';
import MoneyInput from '@/components/money-input';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

type Mode = 'percent' | 'fixed';

export type ReturnChargeSettings = {
    /** A share of the delivery charge, or one amount for every return. */
    mode: Mode;
    /** The share, in percent, as an exact decimal string ("50.00"). */
    percent: string;
    /** The amount for every return, when the mode is fixed. */
    amount: Money | null;
    max: string;
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * The return charge (D55, amended 2026-12-14): what a parcel coming back from
 * the courier costs — a share of the order's delivery charge, or one fixed
 * amount for every return. 50% of the delivery charge unless changed here.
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
    const [mode, setMode] = useState<Mode>(rate.mode);
    const [amount, setAmount] = useState(rate.amount?.amount ?? '');

    return (
        <EditCard
            canEdit={canManage}
            title={t('delivery_outcome.rate.title')}
            description={t('delivery_outcome.rate.description')}
            summary={[
                {
                    label: t('delivery_outcome.rate.charge'),
                    value:
                        rate.mode === 'fixed' && rate.amount
                            ? t('delivery_outcome.rate.fixed_summary', {
                                  amount: rate.amount.formatted,
                              })
                            : t('delivery_outcome.rate.percent_summary', {
                                  percent: rate.percent,
                              }),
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
                        <input type="hidden" name="mode" value={mode} />

                        <ChoiceGroup<Mode>
                            name="return_charge_mode"
                            label={t('delivery_outcome.rate.mode')}
                            value={mode}
                            onChange={setMode}
                            className="max-w-md"
                            choices={[
                                {
                                    value: 'percent',
                                    label: t(
                                        'delivery_outcome.rate.percent_choice',
                                    ),
                                },
                                {
                                    value: 'fixed',
                                    label: t(
                                        'delivery_outcome.rate.fixed_choice',
                                    ),
                                },
                            ]}
                        />
                        <InputError message={errors.mode} />

                        {mode === 'percent' ? (
                            <div className="grid max-w-48 gap-1.5">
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
                                    aria-invalid={
                                        errors.percent ? true : undefined
                                    }
                                />
                                <InputError message={errors.percent} />
                            </div>
                        ) : (
                            <MoneyInput
                                id="return-charge-amount"
                                name="amount"
                                label={t('delivery_outcome.rate.amount')}
                                value={amount}
                                onChange={setAmount}
                                required
                                error={errors.amount}
                                className="max-w-48"
                            />
                        )}

                        <SubmitButton processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
