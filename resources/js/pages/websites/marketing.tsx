import { RestrictedPage } from '@/components/restrictions/restricted-state';
import type { RestrictedPageProp } from '@/lib/restrictions';
import type { ComponentProps } from 'react';
import EditCard, { EditForm } from '@/components/edit-card';
import { Form, Head, setLayoutProps } from '@inertiajs/react';
import AdminWebsiteMarketingController from '@/actions/App/Http/Controllers/Admin/WebsiteMarketingController';
import WebsiteMarketingController from '@/actions/App/Http/Controllers/Erp/WebsiteMarketingController';
import InputError from '@/components/input-error';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { index as adminWebsitesIndex } from '@/routes/admin/websites';
import { go as manageWebsiteGo } from '@/routes/websites';
import type { WebsiteSummary } from '@/types/website';

type LogRow = {
    id: string;
    event: string;
    source: string;
    status: string;
    attempts: number;
    duplicates: number;
    error: string | null;
    response_status: number | null;
    is_test: boolean;
    created_at: string;
    sent_at: string | null;
};

export type PlatformCard = {
    platform: 'google' | 'meta' | 'tiktok';
    label: string;
    fields: string[];
    secret_fields: string[];
    choices: Record<string, string[]>;
    enabled: boolean;
    settings: Record<string, string>;
    secrets_set: Record<string, boolean>;
    status: string;
    status_checked_at: string | null;
    last_success_at: string | null;
    last_failure_at: string | null;
    last_error: string | null;
    /** Null until Banij has set the website's domain up (D125). */
    feed_url: string | null;
    feed_last_fetched_at: string | null;
    feed_item_count: number | null;
    offline_conversions_url: string | null;
    counts: {
        sent: number;
        pending: number;
        failed: number;
        duplicates: number;
    };
    log: LogRow[];
};

type Props = {
    scope?: 'partner' | 'admin';
    website: WebsiteSummary;
    options: {
        cod_purchase_trigger: string;
        consent_mode: string;
        report_milestones: boolean;
    };
    triggers: string[];
    platforms: PlatformCard[];
};

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

const tones: Record<string, StatusTone> = {
    connected: 'success',
    failing: 'danger',
    not_tested: 'warning',
    off: 'neutral',
};

const when = (value: string | null) =>
    value ? new Date(value).toLocaleString() : null;

/**
 * Marketing & Tracking Integrations: Google, Meta and TikTok for one storefront.
 *
 * Saved secrets are never sent to this page — only whether each is set — so a
 * secret box left empty keeps what is saved.
 */
function WebsiteMarketingPage({
    scope = 'partner',
    website,
    options,
    triggers,
    platforms,
}: Props) {
    const { t } = useTranslation();
    const admin = scope === 'admin';
    const api = admin
        ? AdminWebsiteMarketingController
        : WebsiteMarketingController;

    if (admin) {
        setLayoutProps({
            breadcrumbs: [
                { title: 'nav.partner_websites', href: adminWebsitesIndex() },
            ],
        });
    }

    return (
        <>
            <Head title={t('website.menu.marketing')} />

            <WebsiteWorkspace
                website={website}
                scope={scope}
                current="marketing"
            >
                <PageHeader title={t('website.menu.marketing')} />

                {platforms.map((card) => (
                    <PlatformSection
                        key={card.platform}
                        card={card}
                        websiteId={website.id}
                        api={api}
                    />
                ))}

                <EditCard
                    summary={[
                        {
                            label: t('tracking.options.cod_purchase_trigger'),
                            value: t(
                                `tracking.options.triggers.${options.cod_purchase_trigger}`,
                            ),
                            wide: true,
                        },
                        {
                            label: t('tracking.options.consent_mode'),
                            value: t(
                                `tracking.options.consent_modes.${options.consent_mode}`,
                            ),
                        },
                        {
                            label: t('tracking.options.report_milestones'),
                            value: options.report_milestones,
                        },
                    ]}
                    title={t('tracking.options.title')}
                >
                    <EditForm
                        {...api.options.form(website.id)}
                        options={{ preserveScroll: true }}
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <fieldset className="space-y-2">
                                    <legend className="text-sm font-medium">
                                        {t(
                                            'tracking.options.cod_purchase_trigger',
                                        )}
                                    </legend>
                                    {triggers.map((trigger) => (
                                        <label
                                            key={trigger}
                                            className="flex items-start gap-2 text-sm"
                                        >
                                            <input
                                                type="radio"
                                                name="cod_purchase_trigger"
                                                value={trigger}
                                                defaultChecked={
                                                    options.cod_purchase_trigger ===
                                                    trigger
                                                }
                                                className="accent-brand mt-1"
                                            />
                                            {t(
                                                `tracking.options.triggers.${trigger}`,
                                            )}
                                        </label>
                                    ))}
                                    <p className="text-muted-foreground text-xs">
                                        {t('tracking.options.online_note')}
                                    </p>
                                    <InputError
                                        message={errors.cod_purchase_trigger}
                                    />
                                </fieldset>

                                <div className="grid gap-2">
                                    <Label htmlFor="consent-mode">
                                        {t('tracking.options.consent_mode')}
                                    </Label>
                                    <select
                                        id="consent-mode"
                                        name="consent_mode"
                                        defaultValue={options.consent_mode}
                                        className={controlClass}
                                    >
                                        {['granted', 'ask'].map((mode) => (
                                            <option key={mode} value={mode}>
                                                {t(
                                                    `tracking.options.consent_modes.${mode}`,
                                                )}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <input
                                    type="hidden"
                                    name="report_milestones"
                                    value="0"
                                />
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        name="report_milestones"
                                        value="1"
                                        defaultChecked={
                                            options.report_milestones
                                        }
                                    />
                                    {t('tracking.options.report_milestones')}
                                </label>

                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    {t('tracking.options.save')}
                                </Button>
                            </>
                        )}
                    </EditForm>
                </EditCard>
            </WebsiteWorkspace>
        </>
    );
}

function PlatformSection({
    card,
    websiteId,
    api,
}: {
    card: PlatformCard;
    websiteId: string;
    api: typeof WebsiteMarketingController;
}) {
    const { t } = useTranslation();
    const target = { website: websiteId, platform: card.platform };
    const status = card.enabled ? card.status : 'off';

    return (
        <EditCard
            title={card.label}
            description={t(`website.pages.marketing_${card.platform}`)}
            badge={
                <StatusPill
                    tone={tones[status] ?? 'neutral'}
                    label={t(`tracking.status.${status}`)}
                />
            }
            summary={
                card.enabled
                    ? [
                          ...card.fields.map((field) => ({
                              label: t(`tracking.fields.${field}`),
                              value: card.settings[field],
                          })),
                          ...card.secret_fields.map((field) => ({
                              label: t(`tracking.fields.${field}`),
                              value: card.secrets_set[field]
                                  ? t('common.saved.set')
                                  : null,
                          })),
                      ]
                    : []
            }
            after={
                card.enabled && (
                    <>
                        <div className="flex flex-wrap gap-2 border-t pt-4">
                            {(['connection', 'event'] as const).map((kind) => (
                                <Form
                                    key={kind}
                                    {...api.test.form(target)}
                                    options={{ preserveScroll: true }}
                                    transform={(data) => ({ ...data, kind })}
                                >
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            size="sm"
                                            variant="outline"
                                            disabled={
                                                processing || !card.enabled
                                            }
                                        >
                                            {processing && <Spinner />}
                                            {kind === 'event'
                                                ? t(
                                                      'tracking.actions.test_event',
                                                  )
                                                : t(
                                                      'tracking.actions.test_connection',
                                                  )}
                                        </Button>
                                    )}
                                </Form>
                            ))}
                            {card.counts.failed > 0 && (
                                <Form
                                    {...api.retry.form(target)}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            size="sm"
                                            variant="outline"
                                            disabled={processing}
                                        >
                                            {t('tracking.actions.retry_failed')}
                                        </Button>
                                    )}
                                </Form>
                            )}
                        </div>
                        {card.last_error && (
                            <p className="text-danger mt-3 text-sm break-words">
                                {card.last_error}
                            </p>
                        )}
                        <details className="mt-4">
                            <summary className="cursor-pointer text-sm font-medium">
                                {t('tracking.labels.log')}
                            </summary>
                            <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-2">
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        {t('tracking.labels.last_success')}
                                    </dt>
                                    <dd>
                                        {when(card.last_success_at) ??
                                            t('tracking.labels.never')}
                                    </dd>
                                </div>
                                {card.last_error && (
                                    <div>
                                        <dt className="text-muted-foreground text-xs">
                                            {t('tracking.labels.last_error')}
                                        </dt>
                                        <dd className="text-danger break-words">
                                            {card.last_error}
                                        </dd>
                                    </div>
                                )}
                                <div className="sm:col-span-2">
                                    <dt className="text-muted-foreground text-xs">
                                        {t('tracking.labels.feed_url')}
                                    </dt>
                                    <dd className="font-mono text-xs break-all">
                                        {card.feed_url ??
                                            t('website.allocation.not_set_up')}
                                        {card.feed_last_fetched_at && (
                                            <span className="text-muted-foreground ml-2 font-sans">
                                                {t(
                                                    'tracking.labels.feed_fetched',
                                                )}
                                                :{' '}
                                                {when(
                                                    card.feed_last_fetched_at,
                                                )}{' '}
                                                ·{' '}
                                                {t(
                                                    'tracking.labels.feed_items',
                                                    {
                                                        count: String(
                                                            card.feed_item_count ??
                                                                0,
                                                        ),
                                                    },
                                                )}
                                            </span>
                                        )}
                                    </dd>
                                </div>
                                {card.offline_conversions_url && (
                                    <div className="sm:col-span-2">
                                        <dt className="text-muted-foreground text-xs">
                                            {t('tracking.labels.offline_url')}
                                        </dt>
                                        <dd className="font-mono text-xs break-all">
                                            {card.offline_conversions_url}
                                        </dd>
                                    </div>
                                )}
                                <div className="sm:col-span-2">
                                    <dt className="text-muted-foreground text-xs">
                                        {t('tracking.labels.week')}
                                    </dt>
                                    <dd className="flex flex-wrap gap-x-4">
                                        <span>
                                            {t('tracking.labels.sent')}:{' '}
                                            {card.counts.sent}
                                        </span>
                                        <span>
                                            {t('tracking.labels.pending')}:{' '}
                                            {card.counts.pending}
                                        </span>
                                        <span>
                                            {t('tracking.labels.failed')}:{' '}
                                            {card.counts.failed}
                                        </span>
                                        <span>
                                            {t('tracking.labels.duplicates')}:{' '}
                                            {card.counts.duplicates}
                                        </span>
                                    </dd>
                                </div>
                            </dl>
                            {card.log.length === 0 ? (
                                <p className="text-muted-foreground mt-2 text-sm">
                                    {t('tracking.labels.log_empty')}
                                </p>
                            ) : (
                                <div className="mt-2 overflow-x-auto">
                                    <table className="w-full text-left text-xs">
                                        <thead className="text-muted-foreground">
                                            <tr>
                                                <th className="py-1 pr-2">
                                                    {t('tracking.labels.event')}
                                                </th>
                                                <th className="py-1 pr-2">
                                                    {t(
                                                        'tracking.labels.source',
                                                    )}
                                                </th>
                                                <th className="py-1 pr-2">
                                                    {t('tracking.labels.when')}
                                                </th>
                                                <th className="py-1 pr-2">
                                                    {t(
                                                        'tracking.labels.result',
                                                    )}
                                                </th>
                                                <th />
                                            </tr>
                                        </thead>
                                        <tbody className="divide-border divide-y">
                                            {card.log.map((row) => (
                                                <tr key={row.id}>
                                                    <td className="py-1.5 pr-2 font-medium">
                                                        {row.event}
                                                        {row.duplicates > 0 &&
                                                            ` (+${row.duplicates})`}
                                                    </td>
                                                    <td className="py-1.5 pr-2">
                                                        {t(
                                                            `tracking.labels.sources.${row.source}`,
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 pr-2 whitespace-nowrap">
                                                        {when(row.created_at)}
                                                    </td>
                                                    <td className="py-1.5 pr-2">
                                                        {t(
                                                            `tracking.labels.statuses.${row.status}`,
                                                        )}
                                                        {row.error && (
                                                            <span className="text-danger block break-words">
                                                                {row.error}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="py-1.5">
                                                        {row.status ===
                                                            'failed' && (
                                                            <Form
                                                                {...api.retry.form(
                                                                    target,
                                                                )}
                                                                options={{
                                                                    preserveScroll: true,
                                                                }}
                                                                transform={(
                                                                    data,
                                                                ) => ({
                                                                    ...data,
                                                                    event: row.id,
                                                                })}
                                                            >
                                                                {({
                                                                    processing,
                                                                }) => (
                                                                    <Button
                                                                        type="submit"
                                                                        size="sm"
                                                                        variant="ghost"
                                                                        disabled={
                                                                            processing
                                                                        }
                                                                    >
                                                                        {t(
                                                                            'tracking.actions.retry',
                                                                        )}
                                                                    </Button>
                                                                )}
                                                            </Form>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </details>
                    </>
                )
            }
        >
            <EditForm
                {...api.update.form(target)}
                options={{ preserveScroll: true }}
                className="space-y-4"
            >
                {({ processing, errors }) => (
                    <>
                        <input type="hidden" name="is_enabled" value="0" />
                        <label className="flex items-center gap-2 text-sm font-medium">
                            <input
                                type="checkbox"
                                name="is_enabled"
                                value="1"
                                defaultChecked={card.enabled}
                            />
                            {t('tracking.fields.is_enabled')}
                        </label>
                        <InputError message={errors.is_enabled} />

                        <div className="grid items-start gap-4 sm:grid-cols-2">
                            {card.fields.map((field) => (
                                <div key={field} className="grid gap-1.5">
                                    <Label
                                        htmlFor={`${card.platform}-${field}`}
                                    >
                                        {t(`tracking.fields.${field}`)}
                                    </Label>
                                    <Input
                                        id={`${card.platform}-${field}`}
                                        name={field}
                                        maxLength={255}
                                        defaultValue={
                                            card.settings[field] ?? ''
                                        }
                                        autoComplete="off"
                                        spellCheck={false}
                                        placeholder={
                                            TAG_EXAMPLES[field] ??
                                            t('placeholder.paste')
                                        }
                                    />
                                    <FieldHint field={field} />
                                    <InputError message={errors[field]} />
                                </div>
                            ))}

                            {card.secret_fields.map((field) => (
                                <div key={field} className="grid gap-1.5">
                                    <Label
                                        htmlFor={`${card.platform}-${field}`}
                                    >
                                        {t(`tracking.fields.${field}`)}
                                    </Label>
                                    <Input
                                        id={`${card.platform}-${field}`}
                                        name={field}
                                        type="password"
                                        maxLength={600}
                                        autoComplete="new-password"
                                        placeholder={
                                            card.secrets_set[field]
                                                ? '••••••••'
                                                : t('placeholder.paste')
                                        }
                                    />
                                    {card.secrets_set[field] && (
                                        <label className="text-muted-foreground flex items-center gap-2 text-xs">
                                            {t('tracking.hints.secret_saved')}
                                            <input
                                                type="checkbox"
                                                name="clear[]"
                                                value={field}
                                            />
                                            {t('tracking.hints.secret_remove')}
                                        </label>
                                    )}
                                    <FieldHint field={field} />
                                    <InputError message={errors[field]} />
                                </div>
                            ))}

                            {Object.entries(card.choices).map(
                                ([field, values]) => (
                                    <div key={field} className="grid gap-1.5">
                                        <Label
                                            htmlFor={`${card.platform}-${field}`}
                                        >
                                            {t(`tracking.fields.${field}`)}
                                        </Label>
                                        <select
                                            id={`${card.platform}-${field}`}
                                            name={field}
                                            defaultValue={
                                                card.settings[field] ??
                                                values[0]
                                            }
                                            className={controlClass}
                                        >
                                            {values.map((value) => (
                                                <option
                                                    key={value}
                                                    value={value}
                                                >
                                                    {t(
                                                        `tracking.choices.${value}`,
                                                    )}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                ),
                            )}
                        </div>

                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            {t('tracking.actions.save')}
                        </Button>
                    </>
                )}
            </EditForm>
        </EditCard>
    );
}

/** What each tag's own code looks like, the same in every language. */
const TAG_EXAMPLES: Record<string, string> = {
    gtm_container_id: 'GTM-XXXXXXX',
    sgtm_url: 'https://track.yourshop.com',
    ga4_measurement_id: 'G-XXXXXXXXXX',
    ads_conversion_id: 'AW-XXXXXXXXX',
    test_event_code: 'TEST12345',
};

function FieldHint({ field }: { field: string }) {
    const { t } = useTranslation();
    const key = `tracking.hints.${field}`;
    const text = t(key);

    return text !== key ? (
        <p className="text-muted-foreground text-xs">{text}</p>
    ) : null;
}

/**
 * Restricted by staff (D137), the page holds only the locked state, under its
 * own heading; none of its data was sent.
 */
export default function WebsiteMarketing(
    props: ComponentProps<typeof WebsiteMarketingPage> & {
        restricted?: RestrictedPageProp;
    },
) {
    const { t } = useTranslation();

    if (props.restricted) {
        return (
            <RestrictedPage
                title={t('website.menu.marketing')}
                restriction={props.restricted}
            />
        );
    }

    return <WebsiteMarketingPage {...props} />;
}

WebsiteMarketing.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
