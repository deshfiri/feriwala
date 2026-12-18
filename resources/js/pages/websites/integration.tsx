import { Form, Head, router, setLayoutProps } from '@inertiajs/react';
import TablePagination from '@/components/data-table/table-pagination';
import InputError from '@/components/input-error';
import FoldCard from '@/components/fold-card';
import PageHeader from '@/components/page-header';
import WebsiteWebhookSummary, {
    type WebhookRow,
} from '@/components/website-webhook-summary';
import WebsiteCredentialList, {
    type CredentialRow,
} from '@/components/website-credential-list';
import StatusPill from '@/components/status-pill';
import StoreVersionCard, {
    type StoreVersion,
} from '@/components/store-version-card';
import WebsiteWorkspace from '@/components/website-workspace';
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
import WebsiteIntegrationController from '@/actions/App/Http/Controllers/Erp/WebsiteIntegrationController';
import WebsiteConnectionCard, {
    type WebsiteConnectionState,
} from '@/components/website-connection-card';
import { websiteHealthTone } from '@/lib/website';
import { index as adminWebsitesIndex } from '@/routes/admin/websites';
import { go as manageWebsiteGo } from '@/routes/websites';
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
    /** Which side's routes it is on: staff see the same page (D83). */
    scope?: 'partner' | 'admin';
    website: WebsiteDetail;
    /** Staff only: how the connection stands, in one word and a sentence. */
    connection?: WebsiteConnectionState;
    can?: {
        manage_integration: boolean;
        administer?: boolean;
        edit_details?: boolean;
    };
    /** Null for staff who may not manage the store's keys: not shown to them. */
    credentials: CredentialRow[] | null;
    recent_calls: ApiCallRow[];
    api_base: string;
    webhook?: WebhookRow | null;
    deliveries?: DeliveryRow[];
    /** Unresolved failures, ten at a time, newest first. */
    failures?: Paginator<FailureRow>;
    /** The storefront version it runs, and the newest it may take (D51). */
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

/**
 * Connecting a storefront to the ERP (§17.3, contract §3, P5-17, P5-27, P5-28).
 *
 * The storefront's API credentials are shown, never managed, here: Banij
 * administration issues, rotates and revokes them and configures the storefront
 * by hand (D32 §2), so no credential secret ever reaches this screen.
 *
 * The webhook is shown the same way: its address and the last four characters
 * of its signing secret. Setting, rotating and switching it off are Banij
 * administration's (Option P1). Retrying a failed delivery and synchronising
 * stay here.
 */
export default function WebsiteIntegration({
    scope = 'partner',
    connection,
    can,
    website,
    credentials,
    recent_calls: recentCalls,
    api_base: apiBase,
    webhook = null,
    deliveries = [],
    failures = NO_FAILURES,
    store_version: storeVersion = null,
    store_keys: storeKeys = null,
}: Props) {
    const { t, locale } = useTranslation();
    const when = (value: string | null) =>
        value
            ? new Date(value).toLocaleString(locale)
            : t('website.integration.never');
    const admin = scope === 'admin';
    const api = admin
        ? AdminWebsiteIntegrationController
        : WebsiteIntegrationController;

    if (admin) {
        setLayoutProps({
            breadcrumbs: [
                { title: 'nav.partner_websites', href: adminWebsitesIndex() },
            ],
        });
    }

    return (
        <>
            <Head title={t('website.menu.integration')} />

            <WebsiteWorkspace
                website={website}
                scope={scope}
                current="integration"
            >
                <PageHeader
                    title={t('website.menu.integration')}
                    description={t(
                        admin
                            ? 'website.connection.page'
                            : 'website.pages.integration',
                    )}
                />

                {admin && (
                    <Form
                        {...AdminWebsiteIntegrationController.testWebhook.form(
                            website.id,
                        )}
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
                                {processing && <Spinner />}
                                {t('website.connection.test.send')}
                            </Button>
                        )}
                    </Form>
                )}

                {admin && connection && (
                    <WebsiteConnectionCard
                        connection={connection}
                        lastHeardAt={website.connection.last_heard_at ?? null}
                        lastDeliveryAt={
                            website.connection.last_delivery_at ?? null
                        }
                    />
                )}

                <div
                    hidden={admin}
                    className="bg-card flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl border p-4 sm:p-5"
                >
                    <StatusPill
                        tone={websiteHealthTone(website.connection.health)}
                        label={website.connection.health_label}
                    />
                    <span className="text-muted-foreground text-sm">
                        {t('website.integration.connected_at')}:{' '}
                        {when(website.connection.api_connected_at)}
                    </span>
                </div>

                {/* The partner's storefront version, with the link (owner, 2026-12-19). */}
                {!admin && storeVersion && (
                    <StoreVersionCard
                        website={website.id}
                        store={storeVersion}
                        canManage
                    />
                )}

                {/* Staff: setting the store up, its keys and webhook, here
                    on the one page (owner, 2026-12-19). */}
                {admin && storeKeys && (
                    <>
                        <ConnectStore
                            websiteId={website.id}
                            address={website.host}
                            credentials={storeKeys.credentials}
                            webhook={storeKeys.webhook}
                        />
                        <FoldCard
                            title={t('website.connect.advanced')}
                            description={t('website.connect.advanced_hint')}
                        >
                            <div className="space-y-6">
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

                {/* Staff: the store's address and whether Banij may answer on it. */}
                {admin && can?.administer && (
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

                {credentials !== null && !storeKeys && (
                    <FoldCard
                        title={t('website.integration.credentials')}
                        description={t(
                            admin
                                ? 'website.connection.credentials_hint'
                                : 'website.integration.managed_by_admin',
                        )}
                    >
                        <p className="text-muted-foreground mb-3 font-mono text-xs break-all">
                            {apiBase}
                        </p>
                        <WebsiteCredentialList
                            credentials={credentials}
                            emptyHelp={t(
                                'website.integration.no_credentials_owner',
                            )}
                        />
                    </FoldCard>
                )}

                <FoldCard
                    open={webhook !== null}
                    title={t('website.integration.webhook_title')}
                    description={t('website.integration.webhook_hint')}
                >
                    <div className="space-y-4">
                        <WebsiteWebhookSummary webhook={webhook} />

                        <p className="text-muted-foreground text-xs">
                            {t(
                                admin
                                    ? 'website.connection.webhook_hint'
                                    : 'website.integration.webhook_managed_by_admin',
                            )}
                        </p>

                        {webhook && (
                            <Form
                                {...api.syncNow.form(website.id)}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing, errors }) => (
                                    <div className="space-y-1">
                                        <Button
                                            type="submit"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('website.integration.sync_now')}
                                        </Button>
                                        <InputError message={errors.sync} />
                                    </div>
                                )}
                            </Form>
                        )}
                    </div>
                </FoldCard>

                <FoldCard
                    open={failures.total > 0}
                    title={t('website.integration.failures_title')}
                    description={t('website.integration.failures_hint')}
                >
                    {failures.total === 0 ? (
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
                                        <div className="min-w-0 space-y-1 text-xs">
                                            <div className="font-mono text-sm">
                                                {failure.event_type}
                                            </div>
                                            <div className="text-muted-foreground break-all">
                                                {failure.error}
                                            </div>
                                            <div className="text-muted-foreground">
                                                {t(
                                                    'website.integration.failed_after',
                                                    {
                                                        attempts: String(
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
                                                {...api.retryDelivery.form({
                                                    website: website.id,
                                                    delivery: failure.event_id,
                                                })}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                            >
                                                {({ processing, errors }) => (
                                                    <div className="space-y-1">
                                                        <Button
                                                            type="submit"
                                                            size="sm"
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
                    )}
                </FoldCard>

                <FoldCard title={t('website.integration.deliveries_title')}>
                    {deliveries.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('website.integration.no_deliveries')}
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="text-muted-foreground">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">
                                            {t('website.integration.when')}
                                        </th>
                                        <th className="py-2 pr-3 font-medium">
                                            {t('website.integration.event')}
                                        </th>
                                        <th className="py-2 pr-3 font-medium">
                                            {t('website.integration.status')}
                                        </th>
                                        <th className="py-2 font-medium">
                                            {t('website.integration.attempts')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-border divide-y">
                                    {deliveries.map((delivery) => (
                                        <tr key={delivery.event_id}>
                                            <td className="py-2 pr-3 whitespace-nowrap">
                                                {when(delivery.created_at)}
                                            </td>
                                            <td className="py-2 pr-3 font-mono">
                                                {delivery.event_type}
                                            </td>
                                            <td className="py-2 pr-3">
                                                <StatusPill
                                                    tone={
                                                        deliveryTones[
                                                            delivery.state
                                                        ] ?? 'neutral'
                                                    }
                                                    label={t(
                                                        `website.integration.delivery_states.${delivery.state}`,
                                                    )}
                                                />
                                                {delivery.next_retry_at && (
                                                    <div className="text-muted-foreground mt-1">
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
                                            <td className="py-2">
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
                    )}
                </FoldCard>

                <FoldCard
                    title={t('website.integration.recent_calls')}
                    description={t('website.integration.recent_calls_hint')}
                >
                    {recentCalls.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('website.integration.no_calls')}
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs">
                                <thead className="text-muted-foreground">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">
                                            {t('website.integration.when')}
                                        </th>
                                        <th className="py-2 pr-3 font-medium">
                                            {t('website.integration.call')}
                                        </th>
                                        <th className="py-2 pr-3 font-medium">
                                            {t('website.integration.status')}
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
                                            <td className="py-2 pr-3 font-mono">
                                                {call.method} {call.path}
                                            </td>
                                            <td className="py-2 pr-3">
                                                <StatusPill
                                                    tone={
                                                        call.status < 400
                                                            ? 'success'
                                                            : call.status < 500
                                                              ? 'warning'
                                                              : 'danger'
                                                    }
                                                    label={`${call.status}${call.error_code ? ` · ${call.error_code}` : ''}`}
                                                />
                                            </td>
                                            <td className="py-2 font-mono">
                                                {call.request_id}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </FoldCard>
            </WebsiteWorkspace>
        </>
    );
}

WebsiteIntegration.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
