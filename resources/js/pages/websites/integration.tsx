import {
    Activity,
    CircleAlert,
    Inbox,
    Link2,
    RefreshCw,
    Send,
} from '@/components/icons';
import { RestrictedPage } from '@/components/restrictions/restricted-state';
import type { RestrictedPageProp } from '@/lib/restrictions';
import type { ComponentProps } from 'react';
import { Form, Head, router, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import TablePagination from '@/components/data-table/table-pagination';
import InputError from '@/components/input-error';
import FoldCard from '@/components/fold-card';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import SectionTabs, { SectionTabPanel } from '@/components/section-tabs';
import StatCard, { type StatCardTone } from '@/components/stat-card';
import WebsiteStatCards from '@/components/website-stat-cards';
import WebsiteWebhookSummary, {
    type WebhookRow,
} from '@/components/website-webhook-summary';
import WebsiteCredentialList, {
    type CredentialRow,
} from '@/components/website-credential-list';
import StatusPill from '@/components/status-pill';
import { type StoreVersion } from '@/components/store-version-card';
import WebsiteStatusHistory from '@/components/website-status-history';
import WebsiteStatusMenu, {
    type StatusMove,
} from '@/components/website-status-menu';
import WebsiteWorkspace from '@/components/website-workspace';
import { timeAgo } from '@/components/learning/format';
import ConnectStore from '@/pages/admin/websites/connect-store';
import DomainRouting from '@/pages/admin/websites/domain-routing';
import StorefrontCredentials, {
    type CredentialPresetOption,
    type CredentialScopeOption,
    type StorefrontConnection,
} from '@/pages/admin/websites/storefront-credentials';
import StorefrontWebhook from '@/pages/admin/websites/storefront-webhook';
import WebsiteDetailsForm from '@/pages/admin/websites/website-details-form';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import AdminWebsiteIntegrationController from '@/actions/App/Http/Controllers/Admin/WebsiteIntegrationController';
import { type WebsiteConnectionState } from '@/components/website-connection-card';
import { index as adminWebsitesIndex } from '@/routes/admin/websites';
import type { Paginator } from '@/types';
import type { WebsiteDetail } from '@/types/website';

export type { CredentialRow };

export type ApiCallRow = {
    request_id: string;
    method: string;
    path: string;
    status: number;
    error_code: string | null;
    duration_ms: number;
    created_at: string;
};

export type { WebhookRow };

export type DeliveryRow = {
    event_id: string;
    event_type: string;
    state: string;
    attempt: number;
    response_status: number | null;
    last_error: string | null;
    next_retry_at: string | null;
    delivered_at: string | null;
    created_at: string;
};

export type FailureRow = {
    id: string;
    event_id: string | null;
    event_type: string | null;
    error: string;
    attempts: number;
    retry_count: number;
    failed_at: string;
};

type Props = {
    /** Kept for the route's own record: only staff open this page (2026-12-21). */
    scope?: 'partner' | 'admin';
    website: WebsiteDetail;
    /** How the connection stands, in one word and a sentence. */
    connection?: WebsiteConnectionState;
    can?: {
        manage_integration: boolean;
        administer?: boolean;
        edit_details?: boolean;
    };
    /** Where staff may move the website from here, and whether it may go. */
    transitions?: StatusMove[];
    can_delete?: boolean;
    /** Null for staff who may not manage the store's keys: not shown to them. */
    credentials: CredentialRow[] | null;
    recent_calls: ApiCallRow[];
    api_base: string;
    webhook?: WebhookRow | null;
    deliveries?: DeliveryRow[];
    /** Unresolved failures, ten at a time, newest first. */
    failures?: Paginator<FailureRow>;
    store_version?: StoreVersion | null;
    /** Staff who may manage them: the store's keys, webhook and setup. */
    store_keys?: {
        credentials: CredentialRow[];
        webhook: WebhookRow | null;
        scopes: CredentialScopeOption[];
        presets: CredentialPresetOption[];
        connection: StorefrontConnection;
    } | null;
};

const NO_FAILURES: Paginator<FailureRow> = {
    data: [],
    current_page: 1,
    last_page: 1,
    per_page: 10,
    from: null,
    to: null,
    total: 0,
};

/** Another page of failures, the rest of the screen left as it is. */
function showFailuresPage(page: number) {
    const query = new URLSearchParams(window.location.search);

    if (page > 1) {
        query.set('failures_page', String(page));
    } else {
        query.delete('failures_page');
    }

    router.get(window.location.pathname, Object.fromEntries(query), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['failures'],
    });
}

const deliveryTones: Record<string, 'success' | 'warning' | 'danger' | 'info'> =
    {
        delivered: 'success',
        pending: 'info',
        retrying: 'warning',
        failed: 'danger',
    };

const connectionCardTones: Record<string, StatCardTone> = {
    action_required: 'danger',
    reconnecting: 'warning',
    degraded: 'warning',
    synchronizing: 'info',
    connected: 'success',
};

/** Connected states need no sentence under the figures. */
const CALM = ['connected', 'synchronizing', 'not_connected'];

/**
 * A partner storefront's link to the Banij hub, for staff (D83, D88): how it
 * stands at a glance, its status and the moves from it, setting the store up, its keys and webhook, its address,
 * and what was sent, failed or called, in one card of tabs. Partners do not
 * open this page any more (owner, 2026-12-21): they see only whether the store
 * is linked and live, on its status page.
 *
 * No credential secret ever reaches this screen: keys are shown by their id and
 * last four characters (D32 §2).
 */
function WebsiteIntegrationPage({
    connection,
    can,
    website,
    credentials,
    recent_calls: recentCalls,
    api_base: apiBase,
    webhook = null,
    deliveries = [],
    failures = NO_FAILURES,
    store_keys: storeKeys = null,
    transitions = [],
    can_delete: canDelete = false,
}: Props) {
    const { t, locale } = useTranslation();
    const [tab, setTab] = useState(failures.total > 0 ? 'failed' : 'sent');
    const when = (value: string | null) =>
        value
            ? new Date(value).toLocaleString(locale)
            : t('website.integration.never');
    const ago = (value: string | null | undefined) =>
        value ? timeAgo(value, locale) : t('website.integration.never');
    const api = AdminWebsiteIntegrationController;

    setLayoutProps({
        breadcrumbs: [
            { title: 'nav.partner_websites', href: adminWebsitesIndex() },
        ],
    });

    return (
        <>
            <Head title={t('website.menu.integration')} />

            <WebsiteWorkspace
                website={website}
                scope="admin"
                current="integration"
            >
                <PageHeader
                    title={t('website.menu.integration')}
                    actions={
                        <div className="flex flex-wrap gap-2">
                            <Form
                                {...api.testWebhook.form(website.id)}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing }) => (
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                        disabled={processing}
                                        data-test="send-webhook-test"
                                    >
                                        {processing ? (
                                            <Spinner />
                                        ) : (
                                            <Send aria-hidden="true" />
                                        )}
                                        {t('website.connection.test.send')}
                                    </Button>
                                )}
                            </Form>
                            {webhook && (
                                <Form
                                    {...api.syncNow.form(website.id)}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                                data-test="sync-now"
                                            >
                                                {processing ? (
                                                    <Spinner />
                                                ) : (
                                                    <RefreshCw aria-hidden="true" />
                                                )}
                                                {t(
                                                    'website.integration.sync_now',
                                                )}
                                            </Button>
                                            <InputError message={errors.sync} />
                                        </>
                                    )}
                                </Form>
                            )}
                            {can?.administer && (
                                <WebsiteStatusMenu
                                    websiteId={website.id}
                                    websiteName={website.name}
                                    status={website.status}
                                    statusLabel={website.status_label}
                                    maintenanceMessage={
                                        website.lifecycle.maintenance_message
                                    }
                                    moves={transitions}
                                    canDelete={canDelete}
                                />
                            )}
                        </div>
                    }
                />

                {connection && (
                    <section
                        aria-label={t('website.connection.title')}
                        data-test="website-connection"
                        className="space-y-4"
                    >
                        <WebsiteStatCards>
                            <StatCard
                                label={t('website.connection.title')}
                                value={connection.label}
                                icon={Link2}
                                tone={
                                    connectionCardTones[connection.status] ??
                                    'neutral'
                                }
                            />
                            <StatCard
                                label={t('website.connection.last_heard')}
                                value={ago(website.connection.last_heard_at)}
                                icon={Activity}
                                tone="info"
                            />
                            <StatCard
                                label={t('website.connection.last_delivery')}
                                value={ago(website.connection.last_delivery_at)}
                                icon={Inbox}
                                tone="brand"
                            />
                            <StatCard
                                label={t('website.integration.failures_title')}
                                value={String(failures.total)}
                                icon={CircleAlert}
                                tone={failures.total > 0 ? 'danger' : 'success'}
                            />
                        </WebsiteStatCards>

                        {!CALM.includes(connection.status) && (
                            <Notice
                                tone={
                                    connection.status === 'action_required'
                                        ? 'danger'
                                        : 'warning'
                                }
                            >
                                <p>{connection.reason}</p>
                                {connection.detail && (
                                    <p className="mt-1 font-mono text-xs break-all">
                                        {connection.detail}
                                    </p>
                                )}
                            </Notice>
                        )}
                    </section>
                )}

                {/* Setting the store up, then its keys and webhook. */}
                {storeKeys && (
                    <>
                        <ConnectStore
                            websiteId={website.id}
                            address={website.host}
                            credentials={storeKeys.credentials}
                            webhook={storeKeys.webhook}
                        />
                        <FoldCard title={t('website.connect.keys_title')}>
                            <div className="space-y-6">
                                <WebsiteWebhookSummary webhook={webhook} />
                                <StorefrontCredentials
                                    websiteId={website.id}
                                    credentials={storeKeys.credentials}
                                    scopes={storeKeys.scopes}
                                    presets={storeKeys.presets}
                                    connection={storeKeys.connection}
                                />
                                <StorefrontWebhook
                                    websiteId={website.id}
                                    webhook={storeKeys.webhook}
                                />
                            </div>
                        </FoldCard>
                    </>
                )}

                {/* Staff who may only look see the keys and webhook, never change them. */}
                {!storeKeys && (
                    <FoldCard title={t('website.connect.keys_title')}>
                        <div className="space-y-6">
                            <WebsiteWebhookSummary webhook={webhook} />
                            {credentials !== null && (
                                <div className="space-y-3">
                                    <p className="text-muted-foreground font-mono text-xs break-all">
                                        {apiBase}
                                    </p>
                                    <WebsiteCredentialList
                                        credentials={credentials}
                                        emptyHelp={t(
                                            'website.integration.no_credentials_owner',
                                        )}
                                    />
                                </div>
                            )}
                        </div>
                    </FoldCard>
                )}

                {/* The store's address and whether Banij may answer on it. */}
                {can?.administer && (
                    <>
                        {can.edit_details && (
                            <WebsiteDetailsForm website={website} />
                        )}
                        {website.domains.some(
                            (domain) => domain.routing_status,
                        ) && (
                            <FoldCard
                                open
                                title={t('website.admin.routing_title')}
                            >
                                <ul className="divide-y">
                                    {website.domains
                                        .filter(
                                            (domain) => domain.routing_status,
                                        )
                                        .map((domain) => (
                                            <li
                                                key={domain.id}
                                                className="space-y-2 py-3 first:pt-0 last:pb-0"
                                            >
                                                <div className="font-mono text-sm">
                                                    {domain.domain}
                                                </div>
                                                <DomainRouting
                                                    websiteId={website.id}
                                                    domain={domain}
                                                    canAdminister
                                                />
                                            </li>
                                        ))}
                                </ul>
                            </FoldCard>
                        )}
                    </>
                )}

                {/* What was sent, what failed and what the store asked: one card. */}
                <SectionCard title={t('website.integration.activity')}>
                    <SectionTabs
                        className="mb-4"
                        active={tab}
                        onChange={setTab}
                        items={[
                            {
                                key: 'failed',
                                label: t('website.integration.tabs.failed', {
                                    count: String(failures.total),
                                }),
                                hasError: failures.total > 0,
                            },
                            {
                                key: 'sent',
                                label: t('website.integration.tabs.sent'),
                            },
                            {
                                key: 'calls',
                                label: t('website.integration.tabs.calls'),
                            },
                            {
                                key: 'history',
                                label: t('website.integration.tabs.history'),
                            },
                        ]}
                    />

                    <SectionTabPanel
                        tab={tab}
                        active={tab}
                        className="space-y-0 max-sm:space-y-0"
                    >
                        {tab === 'failed' &&
                            (failures.total === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('website.integration.no_failures')}
                                </p>
                            ) : (
                                <>
                                    <ul className="divide-border divide-y">
                                        {failures.data.map((failure) => (
                                            <li
                                                key={failure.id}
                                                className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                            >
                                                <div className="min-w-0 space-y-1">
                                                    <div className="font-mono text-sm">
                                                        {failure.event_type}
                                                    </div>
                                                    <div className="text-sm break-all">
                                                        {failure.error}
                                                    </div>
                                                    <div className="text-muted-foreground text-xs">
                                                        {t(
                                                            'website.integration.failed_after',
                                                            {
                                                                attempts:
                                                                    String(
                                                                        failure.attempts,
                                                                    ),
                                                                date: when(
                                                                    failure.failed_at,
                                                                ),
                                                            },
                                                        )}
                                                    </div>
                                                </div>

                                                {failure.event_id && (
                                                    <Form
                                                        {...api.retryDelivery.form(
                                                            {
                                                                website:
                                                                    website.id,
                                                                delivery:
                                                                    failure.event_id,
                                                            },
                                                        )}
                                                        options={{
                                                            preserveScroll: true,
                                                        }}
                                                    >
                                                        {({
                                                            processing,
                                                            errors,
                                                        }) => (
                                                            <div className="space-y-1">
                                                                <Button
                                                                    type="submit"
                                                                    size="sm"
                                                                    variant="outline"
                                                                    disabled={
                                                                        processing
                                                                    }
                                                                >
                                                                    {processing && (
                                                                        <Spinner />
                                                                    )}
                                                                    {t(
                                                                        'website.integration.retry',
                                                                    )}
                                                                </Button>
                                                                <InputError
                                                                    message={
                                                                        errors.delivery
                                                                    }
                                                                />
                                                            </div>
                                                        )}
                                                    </Form>
                                                )}
                                            </li>
                                        ))}
                                    </ul>

                                    <TablePagination
                                        paginator={failures}
                                        onPageChange={showFailuresPage}
                                        className="-mx-4 mt-4 -mb-4 sm:-mx-5 sm:mt-5 sm:-mb-5"
                                    />
                                </>
                            ))}

                        {tab === 'sent' &&
                            (deliveries.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('website.integration.no_deliveries')}
                                </p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-sm">
                                        <thead className="text-muted-foreground">
                                            <tr>
                                                <th className="py-2 pr-3 font-medium">
                                                    {t(
                                                        'website.integration.when',
                                                    )}
                                                </th>
                                                <th className="py-2 pr-3 font-medium">
                                                    {t(
                                                        'website.integration.event',
                                                    )}
                                                </th>
                                                <th className="py-2 pr-3 font-medium">
                                                    {t(
                                                        'website.integration.status',
                                                    )}
                                                </th>
                                                <th className="py-2 font-medium">
                                                    {t(
                                                        'website.integration.attempts',
                                                    )}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-border divide-y">
                                            {deliveries.map((delivery) => (
                                                <tr key={delivery.event_id}>
                                                    <td className="py-2 pr-3 whitespace-nowrap">
                                                        {when(
                                                            delivery.created_at,
                                                        )}
                                                    </td>
                                                    <td className="py-2 pr-3 font-mono text-xs">
                                                        {delivery.event_type}
                                                    </td>
                                                    <td className="py-2 pr-3">
                                                        <StatusPill
                                                            tone={
                                                                deliveryTones[
                                                                    delivery
                                                                        .state
                                                                ] ?? 'neutral'
                                                            }
                                                            label={t(
                                                                `website.integration.delivery_states.${delivery.state}`,
                                                            )}
                                                        />
                                                        {delivery.next_retry_at && (
                                                            <div className="text-muted-foreground mt-1 text-xs">
                                                                {t(
                                                                    'website.integration.next_retry',
                                                                    {
                                                                        date: when(
                                                                            delivery.next_retry_at,
                                                                        ),
                                                                    },
                                                                )}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="py-2 tabular-nums">
                                                        {delivery.attempt}
                                                        {delivery.response_status
                                                            ? ` · ${delivery.response_status}`
                                                            : ''}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ))}

                        {tab === 'calls' &&
                            (recentCalls.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('website.integration.no_calls')}
                                </p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-sm">
                                        <thead className="text-muted-foreground">
                                            <tr>
                                                <th className="py-2 pr-3 font-medium">
                                                    {t(
                                                        'website.integration.when',
                                                    )}
                                                </th>
                                                <th className="py-2 pr-3 font-medium">
                                                    {t(
                                                        'website.integration.call',
                                                    )}
                                                </th>
                                                <th className="py-2 pr-3 font-medium">
                                                    {t(
                                                        'website.integration.status',
                                                    )}
                                                </th>
                                                <th className="py-2 font-medium">
                                                    {t(
                                                        'website.integration.request_id',
                                                    )}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-border divide-y">
                                            {recentCalls.map((call) => (
                                                <tr key={call.request_id}>
                                                    <td className="py-2 pr-3 whitespace-nowrap">
                                                        {when(call.created_at)}
                                                    </td>
                                                    <td className="py-2 pr-3 font-mono text-xs">
                                                        {call.method}{' '}
                                                        {call.path}
                                                    </td>
                                                    <td className="py-2 pr-3">
                                                        <StatusPill
                                                            tone={
                                                                call.status <
                                                                400
                                                                    ? 'success'
                                                                    : call.status <
                                                                        500
                                                                      ? 'warning'
                                                                      : 'danger'
                                                            }
                                                            label={`${call.status}${call.error_code ? ` · ${call.error_code}` : ''}`}
                                                        />
                                                    </td>
                                                    <td className="py-2 font-mono text-xs">
                                                        {call.request_id}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ))}

                        {tab === 'history' && (
                            <WebsiteStatusHistory history={website.history} />
                        )}
                    </SectionTabPanel>
                </SectionCard>
            </WebsiteWorkspace>
        </>
    );
}

/**
 * Restricted by staff (D137), the page holds only the locked state, under its
 * own heading; none of its data was sent.
 */
export default function WebsiteIntegration(
    props: ComponentProps<typeof WebsiteIntegrationPage> & {
        restricted?: RestrictedPageProp;
    },
) {
    const { t } = useTranslation();

    if (props.restricted) {
        return (
            <RestrictedPage
                title={t('website.menu.integration')}
                restriction={props.restricted}
            />
        );
    }

    return <WebsiteIntegrationPage {...props} />;
}

WebsiteIntegration.layout = {
    breadcrumbs: [
        {
            title: 'nav.partner_websites',
            href: adminWebsitesIndex(),
        },
    ],
};
