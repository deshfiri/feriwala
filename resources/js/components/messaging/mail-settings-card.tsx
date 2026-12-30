import EditCard, { EditForm } from '@/components/edit-card';
import { Form } from '@inertiajs/react';
import FormField from '@/components/forms/form-field';
import InputError from '@/components/input-error';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';

/** Whether mail through a server actually reaches anybody right now. */
export type MailDelivery = {
    transport: string;
    delivers: boolean;
    from_settings: boolean;
};

export type MailSettingsSummary = {
    enabled: boolean;
    host: string;
    port: number;
    encryption: string;
    username: string;
    from_address: string;
    from_name: string;
    /** A password is saved; it is never sent back. */
    password_set: boolean;
};

type FormTarget = {
    action: string;
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * Banij's own SMTP server for every email (D42), beside the SMS settings,
 * with a test send. The password is write-only.
 */
export default function MailSettingsCard({
    mail,
    canManage,
    saveForm,
    testForm,
    server = 'platform',
    delivery,
}: {
    mail: MailSettingsSummary;
    canManage: boolean;
    saveForm: FormTarget;
    testForm: FormTarget;
    /** Which of the two servers this card sets: Banij's own, or storefronts'. */
    server?: 'platform' | 'storefront';
    delivery?: MailDelivery;
}) {
    const { t } = useTranslation();

    return (
        <EditCard
            canEdit={canManage}
            summary={[
                { label: t('messaging.mail.enabled'), value: mail.enabled },
                {
                    label: t('messaging.mail.host'),
                    value: mail.host ? `${mail.host}:${mail.port}` : null,
                },
                { label: t('messaging.mail.username'), value: mail.username },
                {
                    label: t('messaging.mail.password'),
                    value: mail.password_set ? t('common.saved.set') : null,
                },
                {
                    label: t('messaging.mail.from_address'),
                    value: mail.from_address,
                },
                { label: t('messaging.mail.from_name'), value: mail.from_name },
            ]}
            after={
                <>
                    {delivery && (
                        <Notice
                            tone={
                                !delivery.delivers
                                    ? 'warning'
                                    : delivery.from_settings
                                      ? 'success'
                                      : 'info'
                            }
                            className="mt-4"
                        >
                            {!delivery.delivers
                                ? t('messaging.mail.not_delivering', {
                                      transport: delivery.transport,
                                  })
                                : server === 'storefront' &&
                                    !delivery.from_settings
                                  ? t('messaging.mail.borrowing')
                                  : t('messaging.mail.delivering', {
                                        transport: delivery.transport,
                                    })}
                        </Notice>
                    )}
                    {canManage && (
                        <Form
                            {...testForm}
                            options={{ preserveScroll: true }}
                            className="mt-5 flex flex-wrap items-end gap-2 border-t pt-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="server"
                                        value={server}
                                    />
                                    <FormField
                                        label={t('messaging.mail.test_to')}
                                        error={errors.test_email}
                                        className="min-w-56 flex-1"
                                    >
                                        {(field) => (
                                            <Input
                                                {...field}
                                                name="test_email"
                                                type="email"
                                                required
                                                placeholder="email@example.com"
                                            />
                                        )}
                                    </FormField>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        {processing && <Spinner />}
                                        {t('messaging.mail.test')}
                                    </Button>
                                    <InputError message={errors.mail} />
                                </>
                            )}
                        </Form>
                    )}
                </>
            }
            title={t(
                server === 'storefront'
                    ? 'messaging.mail.storefront_title'
                    : 'messaging.mail.title',
            )}
            info={t(
                server === 'storefront'
                    ? 'messaging.mail.storefront_description'
                    : 'messaging.mail.description',
            )}
        >
            <EditForm
                {...saveForm}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ processing, errors }) => (
                    <>
                        <input type="hidden" name="server" value={server} />
                        <input type="hidden" name="enabled" value="0" />
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                name="enabled"
                                value="1"
                                defaultChecked={mail.enabled}
                                disabled={!canManage}
                            />
                            {t('messaging.mail.enabled')}
                        </label>
                        <div className="grid gap-3 sm:grid-cols-3">
                            <FormField
                                label={t('messaging.mail.host')}
                                error={errors.host}
                                className="sm:col-span-2"
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="host"
                                        defaultValue={mail.host}
                                        disabled={!canManage}
                                        placeholder="smtp.example.com"
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={t('messaging.mail.port')}
                                error={errors.port}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="port"
                                        type="number"
                                        min={1}
                                        max={65535}
                                        defaultValue={mail.port}
                                        disabled={!canManage}
                                        placeholder="587"
                                    />
                                )}
                            </FormField>
                        </div>
                        <FormField
                            label={t('messaging.mail.encryption')}
                            error={errors.encryption}
                        >
                            {(field) => (
                                <select
                                    {...field}
                                    name="encryption"
                                    defaultValue={mail.encryption}
                                    disabled={!canManage}
                                    className={controlClass}
                                >
                                    <option value="tls">
                                        {t('messaging.mail.encryption_tls')}
                                    </option>
                                    <option value="ssl">
                                        {t('messaging.mail.encryption_ssl')}
                                    </option>
                                    <option value="none">
                                        {t('messaging.mail.encryption_none')}
                                    </option>
                                </select>
                            )}
                        </FormField>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField
                                label={t('messaging.mail.username')}
                                error={errors.username}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="username"
                                        defaultValue={mail.username}
                                        disabled={!canManage}
                                        autoComplete="off"
                                        placeholder="email@example.com"
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={t('messaging.mail.password')}
                                error={errors.password}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="password"
                                        type="password"
                                        autoComplete="new-password"
                                        disabled={!canManage}
                                        placeholder={
                                            mail.password_set
                                                ? '••••••••'
                                                : t('placeholder.mail_password')
                                        }
                                    />
                                )}
                            </FormField>
                        </div>
                        {mail.password_set && (
                            <p className="text-muted-foreground text-xs">
                                {t('messaging.mail.password_saved')}
                            </p>
                        )}
                        <div className="grid gap-3 sm:grid-cols-2">
                            <FormField
                                label={t('messaging.mail.from_address')}
                                error={errors.from_address}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="from_address"
                                        type="email"
                                        defaultValue={mail.from_address}
                                        disabled={!canManage}
                                        placeholder="email@example.com"
                                    />
                                )}
                            </FormField>
                            <FormField
                                label={t('messaging.mail.from_name')}
                                error={errors.from_name}
                            >
                                {(field) => (
                                    <Input
                                        {...field}
                                        name="from_name"
                                        defaultValue={mail.from_name}
                                        disabled={!canManage}
                                        placeholder="Banij"
                                    />
                                )}
                            </FormField>
                        </div>
                        {canManage && (
                            <Button
                                type="submit"
                                size="sm"
                                disabled={processing}
                            >
                                {processing && <Spinner />}
                                {t('messaging.mail.save')}
                            </Button>
                        )}
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}
