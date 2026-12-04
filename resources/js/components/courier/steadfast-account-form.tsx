import { Form } from '@inertiajs/react';
import SteadfastSettingsController from '@/actions/App/Http/Controllers/Admin/SteadfastSettingsController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/hooks/use-translation';

export type SteadfastDetails = {
    enabled: boolean;
    configured: boolean;
    missing: string[];
    has_api_key: boolean;
    has_secret_key: boolean;
    has_webhook_token: boolean;
    base_url: string | null;
    default_base_url: string;
    last_test_at: string | null;
    last_test_ok: boolean;
    callback_url: string;
    /** When Steadfast last sent an update with the right token. */
    webhook_seen_at: string | null;
};

const inputClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Steadfast's keys and its on/off switch. No saved key is ever sent here: an
 * empty box keeps what is saved.
 */
export default function SteadfastAccountForm({
    settings,
    onSaved,
}: {
    settings: SteadfastDetails;
    onSaved: () => void;
}) {
    const { t } = useTranslation();

    return (
        <Form
            {...SteadfastSettingsController.update.form()}
            options={{ preserveScroll: true }}
            onSuccess={onSaved}
            resetOnSuccess={['api_key', 'secret_key']}
            className="space-y-4"
        >
            {({ errors, processing }) => (
                <>
                    <div className="flex items-center gap-3">
                        <input type="hidden" name="enabled" value="0" />
                        <input
                            id="steadfast-enabled"
                            type="checkbox"
                            name="enabled"
                            value="1"
                            defaultChecked={settings.enabled}
                            className="accent-brand size-4"
                        />
                        <Label htmlFor="steadfast-enabled">
                            {t('steadfast.ui.enabled')}
                        </Label>
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="steadfast-base-url">
                            {t('steadfast.ui.base_url')}
                        </Label>
                        <input
                            id="steadfast-base-url"
                            name="base_url"
                            type="url"
                            defaultValue={settings.base_url ?? ''}
                            placeholder={settings.default_base_url}
                            className={inputClass}
                        />
                        <p className="text-muted-foreground text-xs">
                            {t('steadfast.ui.base_url_help')}
                        </p>
                        <InputError message={errors.base_url} />
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        {(
                            [
                                ['api_key', settings.has_api_key],
                                ['secret_key', settings.has_secret_key],
                            ] as const
                        ).map(([field, isSet]) => (
                            <div key={field} className="grid gap-1.5">
                                <Label htmlFor={`steadfast-${field}`}>
                                    {t(`steadfast.ui.${field}`)}
                                </Label>
                                {/* type=password, no autofill: the saved
                                value is never sent here, so there is
                                nothing for a browser to put back. */}
                                <input
                                    id={`steadfast-${field}`}
                                    name={field}
                                    type="password"
                                    autoComplete="new-password"
                                    placeholder={t(
                                        isSet
                                            ? 'steadfast.ui.key_set'
                                            : 'steadfast.ui.key_missing',
                                    )}
                                    className={inputClass}
                                />
                                <InputError message={errors[field]} />
                            </div>
                        ))}
                    </div>

                    <p className="text-muted-foreground text-xs">
                        {t('steadfast.ui.blank_help')}
                    </p>

                    {settings.missing.length > 0 && (
                        <p className="text-sm font-medium">
                            {t('steadfast.ui.missing', {
                                fields: settings.missing
                                    .map((field) => t(`steadfast.ui.${field}`))
                                    .join(', '),
                            })}
                        </p>
                    )}

                    <Button type="submit" disabled={processing}>
                        {t('steadfast.ui.save')}
                    </Button>
                </>
            )}
        </Form>
    );
}
