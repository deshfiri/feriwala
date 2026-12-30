import { MessageSquare } from '@/components/icons';
import EditCard, { EditForm } from '@/components/edit-card';
import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import SmsController from '@/actions/App/Http/Controllers/Admin/SmsController';
import InputError from '@/components/input-error';
import MailSettingsCard from '@/components/messaging/mail-settings-card';
import type {
    MailDelivery,
    MailSettingsSummary,
} from '@/components/messaging/mail-settings-card';
import SmsPriceCard from '@/components/messaging/sms-price-card';
import type { Money } from '@/lib/money';
import DataTable from '@/components/data-table/data-table';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import ToggleSwitch from '@/components/toggle-switch';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/hooks/use-confirm';
import NativeSelect from '@/components/forms/native-select';
import EmptyState from '@/components/states/empty-state';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Column, Paginator } from '@/types';
import { updateStorefrontVerification } from '@/actions/App/Http/Controllers/Admin/SmsController';

type ProviderRow = {
    name: string;
    is_implemented: boolean;
    is_active: boolean;
    is_configured: boolean;
    required_configuration: string[];
    missing_configuration: string[];
};

type MessageRow = {
    id: string;
    event: string;
    recipient: string;
    status: string;
    status_label: string;
    status_tone: 'success' | 'warning' | 'danger' | 'info' | 'neutral';
    segments: number;
    attempts: number;
    provider: string | null;
    error: string | null;
    at: string | null;
};

export type SmsEventRow = {
    event: string;
    title: string;
    description: string;
    /** A code someone must type in: switching it off blocks their flow. */
    one_time_code: boolean;
    enabled: boolean;
    sent: number;
};

type Props = {
    settings: {
        enabled: boolean;
        provider: string;
        can_send: boolean;
        storefront_verification_required: boolean;
    };
    providers: ProviderRow[];
    /** Ten at a time, newest first. */
    messages: Paginator<MessageRow>;
    message_filters: { status: string | null };
    message_statuses: { value: string; label: string }[];
    events: SmsEventRow[];
    /** What one website SMS (per part) costs its owner (D42). */
    website_sms_price?: Money;
    /** Banij's own SMTP server (D42); never the password. */
    mail?: MailSettingsSummary;
    /** The storefronts' SMTP server, for what shops send their shoppers. */
    storefront_mail?: MailSettingsSummary;
    /** Whether each server's mail actually reaches anybody right now. */
    mail_delivery?: { platform: MailDelivery; storefront: MailDelivery };
    can: { manage: boolean };
};

/**
 * SMS settings (§30).
 *
 * The global switch and the provider are one form, because they are one
 * question: can a message go out right now, and through whom. Every provider
 * §30.1 names is listed including the unbuilt ones — an absence explains
 * nothing, a row saying "not built yet" explains everything.
 */
export default function AdminSms({
    settings,
    providers,
    messages,
    message_filters: messageFilters,
    message_statuses: messageStatuses,
    events,
    website_sms_price: websiteSmsPrice,
    mail,
    storefront_mail,
    mail_delivery,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const { setFilter: setMessageFilter } = useTableQuery({
        only: ['messages', 'message_filters'],
    });
    const [pending, setPending] = useState<string | null>(null);
    const [failure, setFailure] = useState<{
        event: string;
        message: string;
    } | null>(null);

    /** An event's own name for the history list, falling back to its key. */
    const eventTitle = (event: string) =>
        events.find((row) => row.event === event)?.title ?? event;

    const toggleEvent = async (row: SmsEventRow, enabled: boolean) => {
        /*
         * Every switch-off is asked first. A one-time code says why in words:
         * switching it off stops people verifying their mobile or confirming
         * a cash order.
         */
        if (
            !enabled &&
            !(await confirm({
                description: row.one_time_code
                    ? t('sms.event_switch.confirm_code_off', {
                          event: row.title,
                      })
                    : undefined,
            }))
        ) {
            return;
        }

        setFailure(null);

        router.put(
            SmsController.toggleEvent.url(),
            { event: row.event, enabled },
            {
                preserveScroll: true,
                onStart: () => setPending(row.event),
                onFinish: () => setPending(null),
                onError: (errors) =>
                    setFailure({
                        event: row.event,
                        message: errors.event ?? errors.enabled ?? '',
                    }),
            },
        );
    };

    // §30.2's delivery status, failed-SMS log and history: one row a message.
    // Recipients are masked: a screen full of numbers leaks them (§42).
    const messageColumns: Column<MessageRow>[] = [
        {
            key: 'event',
            header: t('sms.history.event'),
            cell: (message) => (
                <div className="min-w-0">
                    <div className="font-medium">
                        {eventTitle(message.event)}
                    </div>
                    <div className="text-muted-foreground text-xs">
                        {message.recipient}
                    </div>
                    {message.error !== null && (
                        <div className="text-danger text-xs">
                            {message.error}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'at',
            header: t('sms.history.sent_at'),
            priority: 'secondary',
            cell: (message) => (
                <span className="text-muted-foreground text-sm whitespace-nowrap">
                    {message.at === null
                        ? '—'
                        : new Date(message.at).toLocaleString(locale, {
                              dateStyle: 'medium',
                              timeStyle: 'short',
                          })}
                </span>
            ),
        },
        {
            key: 'details',
            header: t('sms.history.details'),
            priority: 'secondary',
            cell: (message) => (
                <span className="text-muted-foreground text-sm">
                    {t('sms.history.segments', { count: message.segments })}
                    {message.attempts > 0 &&
                        ` · ${t('sms.history.attempts', { count: message.attempts })}`}
                    {message.provider !== null && ` · ${message.provider}`}
                </span>
            ),
        },
        {
            key: 'status',
            header: t('sms.history.status'),
            align: 'end',
            alwaysVisible: true,
            cell: (message) => (
                <StatusPill
                    tone={message.status_tone}
                    label={message.status_label}
                />
            ),
        },
    ];

    return (
        <>
            <Head title={t('sms.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('sms.title')}
                    description={t('sms.description')}
                />

                {websiteSmsPrice && (
                    <SmsPriceCard
                        price={websiteSmsPrice}
                        canManage={can.manage}
                        form={SmsController.updateWebsitePrice.form()}
                    />
                )}

                {mail && (
                    <MailSettingsCard
                        mail={mail}
                        delivery={mail_delivery?.platform}
                        canManage={can.manage}
                        saveForm={SmsController.updateMail.form()}
                        testForm={SmsController.testMail.form()}
                    />
                )}

                {storefront_mail && (
                    <MailSettingsCard
                        server="storefront"
                        mail={storefront_mail}
                        delivery={mail_delivery?.storefront}
                        canManage={can.manage}
                        saveForm={SmsController.updateMail.form()}
                        testForm={SmsController.testMail.form()}
                    />
                )}

                <EditCard
                    canEdit={can.manage}
                    summary={[
                        {
                            label: t('sms.switch.enabled'),
                            value: settings.enabled,
                        },
                        {
                            label: t('sms.providers.choose'),
                            value: settings.provider,
                        },
                        settings.enabled &&
                            !settings.can_send && {
                                label: t('sms.switch.title'),
                                value: t('sms.switch.unavailable_notice'),
                                wide: true,
                            },
                    ]}
                    title={t('sms.switch.title')}
                    description={t('sms.switch.description')}
                >
                    {!settings.enabled && (
                        <p className="text-muted-foreground mb-4 text-sm">
                            {t('sms.switch.disabled_notice')}
                        </p>
                    )}

                    {settings.enabled && !settings.can_send && (
                        <p className="text-danger mb-4 text-sm font-medium">
                            {t('sms.switch.unavailable_notice')}
                        </p>
                    )}

                    {can.manage ? (
                        <EditForm
                            {...SmsController.update.form()}
                            options={{ preserveScroll: true }}
                            className="space-y-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="flex items-center gap-3">
                                        {/* A hidden false ahead of the checkbox:
                                            an unchecked box sends nothing, and
                                            "nothing" is not "off". */}
                                        <input
                                            type="hidden"
                                            name="enabled"
                                            value="0"
                                        />
                                        <input
                                            id="sms-enabled"
                                            type="checkbox"
                                            name="enabled"
                                            value="1"
                                            defaultChecked={settings.enabled}
                                            className="accent-brand size-4"
                                        />
                                        <Label htmlFor="sms-enabled">
                                            {t('sms.switch.enabled')}
                                        </Label>
                                    </div>

                                    <div className="grid max-w-sm gap-2">
                                        <Label htmlFor="sms-provider">
                                            {t('sms.providers.choose')}
                                        </Label>
                                        <select
                                            id="sms-provider"
                                            name="provider"
                                            defaultValue={settings.provider}
                                            className="border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                        >
                                            {providers
                                                .filter(
                                                    (provider) =>
                                                        provider.is_implemented,
                                                )
                                                .map((provider) => (
                                                    <option
                                                        key={provider.name}
                                                        value={provider.name}
                                                    >
                                                        {provider.name}
                                                    </option>
                                                ))}
                                        </select>
                                        <InputError message={errors.provider} />
                                    </div>

                                    <Button type="submit" disabled={processing}>
                                        {t('sms.providers.submit')}
                                    </Button>
                                </>
                            )}
                        </EditForm>
                    ) : (
                        <p className="text-sm">
                            {settings.enabled
                                ? t('sms.switch.enabled')
                                : t('sms.switch.disabled_notice')}
                        </p>
                    )}
                </EditCard>

                <EditCard
                    canEdit={can.manage}
                    summary={[
                        {
                            label: t('sms.storefront_verification.label'),
                            value: settings.storefront_verification_required,
                            wide: true,
                        },
                    ]}
                    title={t('sms.storefront_verification.title')}
                    description={t('sms.storefront_verification.description')}
                >
                    <EditForm
                        action={updateStorefrontVerification.url()}
                        method="put"
                        options={{ preserveScroll: true }}
                        className="space-y-3"
                    >
                        {({ processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="required"
                                    value="0"
                                />
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="required"
                                        value="1"
                                        defaultChecked={
                                            settings.storefront_verification_required
                                        }
                                        disabled={!can.manage}
                                    />
                                    {t('sms.storefront_verification.label')}
                                </label>
                                {can.manage && (
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={processing}
                                    >
                                        {t('sms.storefront_verification.save')}
                                    </Button>
                                )}
                            </>
                        )}
                    </EditForm>
                </EditCard>

                {providers
                    .filter(
                        (provider) =>
                            provider.is_implemented &&
                            provider.required_configuration.length > 0,
                    )
                    .map((provider) => (
                        <EditCard
                            key={provider.name}
                            title={provider.name}
                            canEdit={
                                can.manage &&
                                provider.required_configuration.length > 0
                            }
                            badge={
                                <StatusPill
                                    tone={
                                        provider.is_active
                                            ? 'success'
                                            : !provider.is_implemented
                                              ? 'neutral'
                                              : provider.is_configured
                                                ? 'info'
                                                : 'warning'
                                    }
                                    label={t(
                                        provider.is_active
                                            ? 'sms.providers.active'
                                            : !provider.is_implemented
                                              ? 'sms.providers.not_implemented'
                                              : provider.is_configured
                                                ? 'sms.providers.available'
                                                : 'sms.providers.not_configured',
                                    )}
                                />
                            }
                            summary={provider.required_configuration.map(
                                (key) => ({
                                    label: t(`sms.credentials.fields.${key}`),
                                    value: provider.missing_configuration.includes(
                                        key,
                                    )
                                        ? null
                                        : t('common.saved.set'),
                                }),
                            )}
                            after={
                                provider.is_configured &&
                                provider.name !== 'log' &&
                                can.manage && (
                                    <div className="flex flex-wrap items-end gap-3 border-t pt-3">
                                        <Form
                                            {...SmsController.checkBalance.form()}
                                            options={{
                                                preserveScroll: true,
                                            }}
                                        >
                                            {({ processing }) => (
                                                <>
                                                    <input
                                                        type="hidden"
                                                        name="provider"
                                                        value={provider.name}
                                                    />
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={processing}
                                                    >
                                                        {t('sms.balance.check')}
                                                    </Button>
                                                </>
                                            )}
                                        </Form>

                                        <Form
                                            {...SmsController.sendTest.form()}
                                            options={{
                                                preserveScroll: true,
                                            }}
                                            className="flex flex-wrap items-end gap-2"
                                        >
                                            {({ errors, processing }) => (
                                                <>
                                                    <input
                                                        type="hidden"
                                                        name="provider"
                                                        value={provider.name}
                                                    />
                                                    <div className="grid gap-1.5">
                                                        <Label
                                                            htmlFor={`${provider.name}-test-recipient`}
                                                        >
                                                            {t(
                                                                'sms.test.recipient',
                                                            )}
                                                        </Label>
                                                        <input
                                                            id={`${provider.name}-test-recipient`}
                                                            name="recipient"
                                                            type="tel"
                                                            required
                                                            maxLength={20}
                                                            className="border-input bg-background focus-visible:ring-ring w-48 rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                                        />
                                                        <InputError
                                                            message={
                                                                errors.recipient
                                                            }
                                                        />
                                                    </div>
                                                    <Button
                                                        type="submit"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={processing}
                                                    >
                                                        {t('sms.test.submit')}
                                                    </Button>
                                                </>
                                            )}
                                        </Form>
                                    </div>
                                )
                            }
                        >
                            <EditForm
                                {...SmsController.updateCredentials.form()}
                                options={{ preserveScroll: true }}
                                resetOnSuccess
                                className="space-y-3"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="provider"
                                            value={provider.name}
                                        />

                                        <div className="grid gap-3 sm:grid-cols-2">
                                            {provider.required_configuration.map(
                                                (key) => (
                                                    <div
                                                        key={key}
                                                        className="grid gap-1.5"
                                                    >
                                                        <Label
                                                            htmlFor={`${provider.name}-${key}`}
                                                        >
                                                            {t(
                                                                `sms.credentials.fields.${key}`,
                                                            )}
                                                        </Label>
                                                        {/*
                                                                    type=password and no autofill: the
                                                                    stored value is never sent here, so
                                                                    there is nothing for a browser to
                                                                    helpfully put back.
                                                                */}
                                                        <input
                                                            id={`${provider.name}-${key}`}
                                                            name={`credentials[${key}]`}
                                                            type="password"
                                                            autoComplete="new-password"
                                                            placeholder={t(
                                                                provider.missing_configuration.includes(
                                                                    key,
                                                                )
                                                                    ? 'sms.credentials.missing'
                                                                    : 'sms.credentials.set',
                                                            )}
                                                            className="border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                                        />
                                                    </div>
                                                ),
                                            )}
                                        </div>

                                        <p className="text-muted-foreground text-xs">
                                            {t('sms.credentials.blank_help')}
                                        </p>

                                        <InputError message={errors.provider} />

                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            {t('sms.credentials.submit')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>
                    ))}

                {/*
                    §30's per-event switch. Each switch posts to the server,
                    which reads it at delivery — so turning an event off also
                    stops its messages already queued. One-time codes are
                    listed but locked on: silencing one would lock people out.
                */}
                <SectionCard
                    title={t('sms.event_switch.title')}
                    description={t('sms.event_switch.description')}
                    contentClassName="p-0"
                >
                    {(!settings.enabled || !can.manage) && (
                        <p className="text-muted-foreground border-b px-5 py-3 text-sm">
                            {!settings.enabled
                                ? t('sms.event_switch.global_off')
                                : t('sms.event_switch.read_only')}
                        </p>
                    )}

                    <ul className="divide-border divide-y text-sm">
                        {events.map((row) => (
                            <li
                                key={row.event}
                                data-test={`sms-event-${row.event}`}
                                className="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3"
                            >
                                <div className="min-w-0 flex-1 space-y-0.5">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <p className="font-medium">
                                            {row.title}
                                        </p>
                                        <span className="text-muted-foreground text-xs">
                                            {t('sms.event_switch.sent', {
                                                count: row.sent,
                                            })}
                                        </span>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        {row.description}
                                    </p>
                                    {row.one_time_code && (
                                        <p className="text-warning text-xs font-medium">
                                            {t('sms.event_switch.code_warning')}
                                        </p>
                                    )}
                                    {failure?.event === row.event && (
                                        <InputError message={failure.message} />
                                    )}
                                </div>

                                <ToggleSwitch
                                    checked={row.enabled}
                                    onCheckedChange={(enabled) =>
                                        void toggleEvent(row, enabled)
                                    }
                                    label={t('sms.event_switch.toggle', {
                                        event: row.title,
                                    })}
                                    disabled={!can.manage}
                                    busy={pending === row.event}
                                />
                            </li>
                        ))}
                    </ul>
                </SectionCard>

                {/*
                    §30.2's delivery status, failed-SMS log and history in one
                    list. Recipients are masked: the row holds the number in
                    full so a message can be chased, but a screen full of phone
                    numbers is a screen that leaks them over a shoulder (§42).
                */}
                <SectionCard
                    title={t('sms.history.title')}
                    description={t('sms.history.description')}
                    contentClassName="px-0 py-0"
                >
                    <DataTable
                        columns={messageColumns}
                        paginator={messages}
                        rowKey={(row) => row.id}
                        caption={t('sms.history.title')}
                        searchPlaceholder={t('common.search.messages')}
                        searchHelp={t('sms.history.search')}
                        onlyReload={['messages', 'message_filters']}
                        activeFilters={messageFilters.status ? 1 : 0}
                        filters={
                            <NativeSelect
                                size="sm"
                                aria-label={t('sms.history.status')}
                                value={messageFilters.status ?? ''}
                                onChange={(event) =>
                                    setMessageFilter(
                                        'status',
                                        event.target.value || undefined,
                                    )
                                }
                            >
                                <option value="">
                                    {t('sms.history.all_statuses')}
                                </option>
                                {messageStatuses.map((status) => (
                                    <option
                                        key={status.value}
                                        value={status.value}
                                    >
                                        {status.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        }
                        emptyState={
                            <EmptyState
                                icon={MessageSquare}
                                title={t(
                                    messageFilters.status || messages.total > 0
                                        ? 'sms.history.no_matches'
                                        : 'sms.history.empty',
                                )}
                            />
                        }
                    />
                </SectionCard>
            </PageContainer>
        </>
    );
}
