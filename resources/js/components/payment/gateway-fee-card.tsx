import EditCard, { EditForm } from '@/components/edit-card';
import InputError from '@/components/input-error';
import SubmitButton from '@/components/forms/submit-button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';

export type GatewayFeeSettings = {
    /** The rate, in percent, as the server writes it ("3", "2.5"). */
    percent: string;
    /** Whether a Partner pays the fee on a top-up (true) or Banij does. */
    topup_partner_pays: boolean;
    max: string;
    /** Worked examples at the current rate, from the server. */
    examples: {
        topup: { amount: Money; fee: Money; partner_pays: Money };
    };
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

/**
 * The payment gateway fee (D54): its rate, and who covers it on Banij
 * balance top-ups. Who covers it on a storefront's online orders is each
 * Partner's own choice, in their storefront's settings.
 */
export default function GatewayFeeCard({
    fee,
    canManage,
    form,
}: {
    fee: GatewayFeeSettings;
    canManage: boolean;
    form: FormTarget;
}) {
    const { t } = useTranslation();
    const topup = fee.examples.topup;
    const example = {
        percent: fee.percent,
        amount: topup.amount.formatted,
        fee: topup.fee.formatted,
        total: topup.partner_pays.formatted,
    };

    return (
        <EditCard
            canEdit={canManage}
            title={t('payments.gateway_fee.title')}
            info={t('payments.gateway_fee.description')}
            summary={[
                {
                    label: t('payments.gateway_fee.percent'),
                    value: `${fee.percent}%`,
                },
                {
                    label: t('payments.gateway_fee.topup'),
                    value: t(
                        fee.topup_partner_pays
                            ? 'payments.gateway_fee.topup_partner'
                            : 'payments.gateway_fee.topup_banij',
                    ),
                    wide: true,
                },
                {
                    label: t('payments.gateway_fee.storefront'),
                    value: t('payments.gateway_fee.storefront_note'),
                    wide: true,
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
                            <Label htmlFor="gateway-fee-percent">
                                {t('payments.gateway_fee.percent')}
                            </Label>
                            <Input
                                id="gateway-fee-percent"
                                name="percent"
                                type="number"
                                inputMode="decimal"
                                min={0}
                                max={fee.max}
                                step="0.01"
                                defaultValue={fee.percent}
                                required
                                aria-invalid={errors.percent ? true : undefined}
                                placeholder="2.5"
                            />
                            <InputError message={errors.percent} />
                        </div>

                        <fieldset className="space-y-2">
                            <legend className="mb-1 text-sm font-medium">
                                {t('payments.gateway_fee.topup')}
                            </legend>
                            {(['1', '0'] as const).map((value) => (
                                <label
                                    key={value}
                                    className="flex cursor-pointer items-start gap-2 rounded-lg border px-3 py-2.5 text-sm"
                                >
                                    <input
                                        type="radio"
                                        name="topup_partner_pays"
                                        value={value}
                                        defaultChecked={
                                            (value === '1') ===
                                            fee.topup_partner_pays
                                        }
                                        className="mt-0.5"
                                    />
                                    <span>
                                        <span className="block font-medium">
                                            {t(
                                                value === '1'
                                                    ? 'payments.gateway_fee.topup_partner'
                                                    : 'payments.gateway_fee.topup_banij',
                                            )}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {t(
                                                value === '1'
                                                    ? 'payments.gateway_fee.topup_partner_help'
                                                    : 'payments.gateway_fee.topup_banij_help',
                                                example,
                                            )}
                                        </span>
                                    </span>
                                </label>
                            ))}
                            <InputError message={errors.topup_partner_pays} />
                        </fieldset>

                        <SubmitButton processing={processing}>
                            {t('common.actions.save')}
                        </SubmitButton>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
