import EditCard, { EditForm } from '@/components/edit-card';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

export type StorefrontPaymentHub = {
    /** This installation may run the hub (the gateway approved centralized collection). */
    available: boolean;
    enabled: boolean;
    default_gateway: string | null;
    /** The chosen default is switched on and credentialled now. */
    default_ready: boolean;
    gateways: { name: string; label: string; ready: boolean }[];
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

type Props = {
    hub: StorefrontPaymentHub;
    canManage: boolean;
    form: FormTarget;
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * The storefront payment hub (D41): the one default gateway every partner
 * website's online payment goes through, and the switch that turns the hub
 * on. The server refuses a default that cannot take payments, and switching
 * on without one; this only shows the choice.
 */
export default function StorefrontPaymentHubCard({
    hub,
    canManage,
    form,
}: Props) {
    const { t } = useTranslation();
    const editable = canManage && hub.available;

    return (
        <EditCard
            canEdit={editable}
            summary={[
                {
                    label: t('payment_hub.default_gateway'),
                    value: hub.gateways.find(
                        (gateway) => gateway.name === hub.default_gateway,
                    )?.label,
                },
            ]}
            after={
                !hub.available ? (
                    <Notice tone="info">
                        {t('payment_hub.not_available')}
                    </Notice>
                ) : hub.enabled && !hub.default_ready ? (
                    <Notice tone="warning">
                        {t('payment_hub.default_missing')}
                    </Notice>
                ) : null
            }
            title={t('payment_hub.title')}
            description={t('payment_hub.description')}
            badge={
                <StatusPill
                    tone={hub.enabled ? 'success' : 'neutral'}
                    label={t(
                        hub.enabled
                            ? 'payment_hub.status_on'
                            : 'payment_hub.status_off',
                    )}
                />
            }
        >
            <EditForm
                {...form}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="payment-hub-default">
                                {t('payment_hub.default_gateway')}
                            </Label>
                            <select
                                id="payment-hub-default"
                                name="default_gateway"
                                defaultValue={hub.default_gateway ?? ''}
                                className={controlClass}
                            >
                                <option value="" disabled>
                                    {t('payment_hub.choose')}
                                </option>
                                {hub.gateways.map((gateway) => (
                                    <option
                                        key={gateway.name}
                                        value={gateway.name}
                                    >
                                        {gateway.ready
                                            ? gateway.label
                                            : `${gateway.label} (${t('payment_hub.not_ready')})`}
                                    </option>
                                ))}
                            </select>
                            <p className="text-muted-foreground text-xs">
                                {t('payment_hub.default_hint')}
                            </p>
                        </div>

                        <input type="hidden" name="enabled" value="0" />
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                name="enabled"
                                value="1"
                                defaultChecked={hub.enabled}
                            />
                            {t('payment_hub.enabled')}
                        </label>

                        <InputError message={errors.payment_hub} />

                        <Button
                            type="submit"
                            size="sm"
                            disabled={processing}
                            className="w-full sm:w-auto"
                        >
                            {processing && <Spinner />}
                            {t('payment_hub.save')}
                        </Button>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
