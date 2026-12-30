import { Form } from '@inertiajs/react';
import PaymentGatewayController from '@/actions/App/Http/Controllers/Admin/PaymentGatewayController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

export type GatewayKeys = {
    name: string;
    is_sandbox: boolean | null;
    required_configuration?: string[];
    missing_configuration: string[];
    can_test_connection?: boolean;
};

/**
 * One gateway's keys and mode (live or test), and Test connection.
 *
 * **No saved key is ever on this page.** Each box says whether one is saved;
 * an empty box keeps it. The value only ever travels inbound (§42).
 */
export default function GatewayKeysForm({
    gateway,
    modes,
    onSaved,
}: {
    gateway: GatewayKeys;
    modes: string[];
    onSaved?: () => void;
}) {
    const { t } = useTranslation();
    const required = gateway.required_configuration ?? [];

    return (
        <div className="space-y-4">
            <Form
                {...PaymentGatewayController.update.form()}
                options={{ preserveScroll: true }}
                resetOnSuccess
                onSuccess={() => onSaved?.()}
                className="space-y-4"
            >
                {({ errors, processing }) => (
                    <>
                        <input
                            type="hidden"
                            name="gateway"
                            value={gateway.name}
                        />

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid content-start gap-2">
                                <Label htmlFor={`${gateway.name}-mode`}>
                                    {t('gateways.mode.label')}
                                </Label>
                                <select
                                    id={`${gateway.name}-mode`}
                                    name="mode"
                                    required
                                    defaultValue={
                                        gateway.is_sandbox === false
                                            ? 'live'
                                            : 'sandbox'
                                    }
                                    className="border-input bg-background focus-visible:ring-ring h-9 w-full rounded-md border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                >
                                    {modes.map((mode) => (
                                        <option key={mode} value={mode}>
                                            {t(`gateways.mode.${mode}`)}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={errors.mode} />
                            </div>

                            {required.map((key) => (
                                <div key={key} className="grid gap-2">
                                    <Label htmlFor={`${gateway.name}-${key}`}>
                                        {t(`gateways.fields.${key}`)}
                                    </Label>
                                    {/* No autofill: the saved value is never sent here. */}
                                    <Input
                                        id={`${gateway.name}-${key}`}
                                        name={`credentials[${key}]`}
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder={t(
                                            gateway.missing_configuration.includes(
                                                key,
                                            )
                                                ? 'gateways.credentials.missing'
                                                : 'gateways.credentials.set',
                                        )}
                                    />
                                </div>
                            ))}
                        </div>

                        <p className="text-muted-foreground text-xs">
                            {t('gateways.credentials.blank_help')}
                        </p>

                        <InputError message={errors.gateway} />

                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                type="submit"
                                size="sm"
                                disabled={processing}
                                className="w-full sm:w-auto"
                            >
                                {t('gateways.credentials.submit')}
                            </Button>
                        </div>
                    </>
                )}
            </Form>

            {gateway.can_test_connection && (
                <Form
                    {...PaymentGatewayController.testConnection.form()}
                    options={{ preserveScroll: true }}
                >
                    {({ errors, processing }) => (
                        <>
                            <input
                                type="hidden"
                                name="gateway"
                                value={gateway.name}
                            />
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={processing}
                                className="w-full sm:w-auto"
                            >
                                {t('gateways.connection.test')}
                            </Button>
                            <InputError message={errors.connection} />
                        </>
                    )}
                </Form>
            )}
        </div>
    );
}
