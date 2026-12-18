import EditCard, { EditForm } from '@/components/edit-card';
import { Form, Head, Link } from '@inertiajs/react';
import { useRef, type MouseEvent } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageHeader from '@/components/page-header';
import PagedList from '@/components/paged-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import WebsiteImageCard from '@/components/website-image-card';
import WebsiteWorkspace from '@/components/website-workspace';
import WebsiteConnectionCard, {
    type WebsiteConnectionState,
} from '@/components/website-connection-card';
import type { WebsiteFigures } from '@/components/website-home';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import WebsiteController from '@/actions/App/Http/Controllers/Admin/WebsiteController';
import {
    websiteChargeTone,
    websiteServiceTone,
    websiteStatusTone,
} from '@/lib/website';
import { index as adminOrders } from '@/routes/admin/orders';
import { index } from '@/routes/admin/websites';
import { show as integration } from '@/routes/admin/websites/integration';
import { useAdminSection } from '@/lib/website-sections';
import { index as websiteProducts } from '@/routes/admin/websites/products';
import { edit as websiteSettings } from '@/routes/admin/websites/settings';
import type { StatusTone } from '@/lib/status';
import type { WebsiteDetail, WebsiteDomainRow } from '@/types/website';
import ReasonTextarea from '@/components/forms/reason-textarea';
import type { CredentialRow } from '@/components/website-credential-list';
import type { WebhookRow } from '@/components/website-webhook-summary';
import ConnectStore from './connect-store';
import DomainEditForm from './domain-edit-form';
import HostingEditForm from './hosting-edit-form';
import StorefrontWebhook from './storefront-webhook';
import WebsiteDetailsForm from './website-details-form';
import StorefrontCredentials, {
    type CredentialPresetOption,
    type CredentialScopeOption,
    type StorefrontConnection,
} from './storefront-credentials';

type Props = {
    website: WebsiteDetail;
    /** How its store's connection stands (D83). */
    connection: WebsiteConnectionState;
    /** How the shop is doing, in a few numbers; on the overview only. */
    figures: WebsiteFigures | null;
    can: {
        administer: boolean;
        manage_integration?: boolean;
        /** Whether the viewer may open the platform's order list. */
        view_orders?: boolean;
    };
    transitions: { value: string; label: string }[];
    credentials?: CredentialRow[];
    webhook?: WebhookRow | null;
    credential_scopes?: CredentialScopeOption[];
    credential_presets?: CredentialPresetOption[];
    storefront_connection?: StorefrontConnection | null;
    image_limits: { max_bytes: number; accepted: string[] };
};

/** Moves that take a storefront offline or end it: each is asked about first. */
const NEGATIVE_WEBSITE_STATUSES = [
    'temporarily_disabled',
    'package_expired',
    'suspended',
    'maintenance',
    'closed',
];

const controlClass =
    'border-input bg-background focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * One partner storefront, for the staff who administer it (§16.3, §16.4), in
 * four parts inside the same menu as the partner's own pages (2026-12-18): how
 * it is doing and connected, its domain and hosting, its store's address and
 * token, and its status and history.
 *
 * Only the moves the status map allows from where it stands are offered, so the
 * screen cannot put up a button the action would refuse. Every move needs a
 * reason: a storefront going dark is something its owner will ask about.
 */
export default function AdminWebsiteShow({
    website,
    connection,
    figures,
    can,
    transitions,
    credentials = [],
    webhook = null,
    credential_scopes: credentialScopes = [],
    credential_presets: credentialPresets = [],
    storefront_connection: storefrontConnection = null,
    image_limits: imageLimits,
}: Props) {
    const { t, locale } = useTranslation();
    const section = useAdminSection();
    // A closed website is finished with: the server refuses edits to it, so the
    // screen does not offer them.
    const editable = can.administer && website.status !== 'closed';

    const date = (value: string | null) =>
        value ? new Date(value).toLocaleDateString(locale) : '—';

    const confirm = useConfirm();
    const statusMoveConfirmed = useRef(false);

    /**
     * Asks "Are you sure?" only when the chosen move takes the storefront down
     * — suspended, disabled, expired, in maintenance or closed. A routine move
     * submits straight away, as before.
     */
    const confirmStatusMove = (event: MouseEvent<HTMLButtonElement>) => {
        if (statusMoveConfirmed.current) {
            statusMoveConfirmed.current = false;

            return;
        }

        const button = event.currentTarget;
        const select = button.form?.elements.namedItem('status');

        if (
            !(select instanceof HTMLSelectElement) ||
            !NEGATIVE_WEBSITE_STATUSES.includes(select.value)
        ) {
            return;
        }

        event.preventDefault();

        void confirm({
            description: (
                <>
                    {t('common.confirm.description')}{' '}
                    <span className="text-foreground font-medium">
                        {website.name} →{' '}
                        {select.selectedOptions[0]?.text ?? select.value}
                    </span>
                </>
            ),
            confirmLabel: t('website.admin.move_submit'),
        }).then((yes) => {
            if (yes) {
                statusMoveConfirmed.current = true;
                button.click();
            }
        });
    };

    return (
        <>
            <Head title={website.name} />

            <WebsiteWorkspace
                website={website}
                scope="admin"
                current={section}
                canManage={can.administer}
            >
                <PageHeader
                    title={t(`website.menu.${section}`)}
                    description={t(
                        section === 'overview'
                            ? 'website.pages.overview_admin'
                            : section === 'billing'
                              ? 'website.pages.billing_admin'
                              : `website.pages.${section}`,
                    )}
                />

                {section === 'overview' && (
                    <>
                        <div className="flex flex-wrap items-center gap-2">
                            {website.account && (
                                <span className="text-muted-foreground text-sm">
                                    {t('website.admin.account')}:{' '}
                                    {website.account.name}
                                </span>
                            )}
                        </div>

                        <WebsiteConnectionCard
                            connection={connection}
                            lastHeardAt={
                                website.connection.last_heard_at ?? null
                            }
                            lastDeliveryAt={
                                website.connection.last_delivery_at ?? null
                            }
                            href={
                                can.administer
                                    ? integration.url(website.id)
                                    : undefined
                            }
                        />

                        {figures && (
                            <dl className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                                {(
                                    [
                                        'products',
                                        'orders',
                                        'open_orders',
                                        'coupons',
                                    ] as const
                                ).map((key) => (
                                    <div
                                        key={key}
                                        className="bg-card rounded-xl border p-4"
                                    >
                                        <dt className="text-muted-foreground text-xs">
                                            {t(`website.home.figures.${key}`)}
                                        </dt>
                                        <dd className="tabular mt-1 text-2xl font-semibold">
                                            {figures[key].toLocaleString(
                                                locale,
                                            )}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        )}
                        {/* Everything the partner can change about their own shop,
                    changeable here on their behalf. Paying a charge is not
                    among them: that is the partner's wallet. */}
                        {can.administer && (
                            <SectionCard
                                title={t('website.admin.manage_title')}
                                description={t('website.admin.manage_hint')}
                            >
                                <div
                                    className="flex flex-wrap gap-2"
                                    data-test="manage-storefront"
                                >
                                    <Button size="sm" variant="outline" asChild>
                                        <Link
                                            href={websiteSettings(website.id)}
                                        >
                                            {t('website.admin.manage_settings')}
                                        </Link>
                                    </Button>
                                    <Button size="sm" variant="outline" asChild>
                                        <Link
                                            href={websiteProducts(website.id)}
                                        >
                                            {t('website.admin.manage_products')}
                                        </Link>
                                    </Button>
                                    {can.view_orders && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            asChild
                                        >
                                            <Link
                                                href={adminOrders({
                                                    query: {
                                                        website: website.id,
                                                        source: 'website',
                                                    },
                                                })}
                                            >
                                                {t(
                                                    'website.admin.manage_orders',
                                                )}
                                            </Link>
                                        </Button>
                                    )}
                                </div>
                            </SectionCard>
                        )}

                        {can.administer &&
                            (['logo', 'banner'] as const).map((asset) => (
                                <WebsiteImageCard
                                    key={asset}
                                    asset={asset}
                                    websiteName={website.name}
                                    url={
                                        asset === 'logo'
                                            ? website.logo_url
                                            : website.banner_url
                                    }
                                    limits={imageLimits}
                                    uploadForm={WebsiteController.updateImage.form(
                                        {
                                            website: website.id,
                                            asset,
                                        },
                                    )}
                                    removeForm={WebsiteController.destroyImage.form(
                                        {
                                            website: website.id,
                                            asset,
                                        },
                                    )}
                                />
                            ))}
                    </>
                )}

                {section === 'billing' && (
                    <>
                        <SectionCard title={t('website.show.charges')}>
                            {website.charges.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('website.show.charges_empty')}
                                </p>
                            ) : (
                                <PagedList
                                    items={website.charges}
                                    pageKey="charges_page"
                                    bleed
                                >
                                    {(rows) => (
                                        <ul className="divide-border divide-y">
                                            {rows.map((charge) => (
                                                <li
                                                    key={charge.id}
                                                    className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                                >
                                                    <div className="space-y-1">
                                                        <div className="text-sm font-medium">
                                                            {charge.type_label}
                                                        </div>
                                                        <StatusPill
                                                            tone={websiteChargeTone(
                                                                charge.status,
                                                            )}
                                                            label={
                                                                charge.status_label
                                                            }
                                                        />
                                                    </div>
                                                    <MoneyAmount
                                                        amount={charge.amount}
                                                        direction="debit"
                                                    />
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </PagedList>
                            )}
                        </SectionCard>

                        {editable && <WebsiteDetailsForm website={website} />}
                        <EditCard
                            adding
                            canEdit={can.administer}
                            title={t('website.show.domains')}
                            description={t('website.admin.domain_hint')}
                            after={
                                <>
                                    {website.requested_address && (
                                        <p className="text-muted-foreground mb-3 text-sm">
                                            {t(
                                                'website.admin.requested_address',
                                            )}
                                            :{' '}
                                            <span className="text-foreground font-mono">
                                                {website.requested_address}
                                            </span>
                                        </p>
                                    )}
                                    <ul className="divide-border divide-y">
                                        {website.domains.map((domain) => (
                                            <li
                                                key={domain.id}
                                                className="space-y-1 py-3 first:pt-0"
                                            >
                                                <div className="font-mono text-sm">
                                                    {domain.domain}
                                                </div>
                                                <StatusPill
                                                    tone={websiteServiceTone(
                                                        domain.status,
                                                    )}
                                                    label={domain.status_label}
                                                />
                                                <div className="text-muted-foreground text-xs">
                                                    {t('website.show.expires', {
                                                        date: date(
                                                            domain.expires_at,
                                                        ),
                                                    })}
                                                    {domain.registrar
                                                        ? ` · ${domain.registrar}`
                                                        : ''}
                                                </div>
                                                {domain.routing_status && (
                                                    <DomainRouting
                                                        websiteId={website.id}
                                                        domain={domain}
                                                        canAdminister={
                                                            can.administer
                                                        }
                                                    />
                                                )}
                                                {editable && (
                                                    <DomainEditForm
                                                        websiteId={website.id}
                                                        domain={domain}
                                                        isPrimary={
                                                            website.domain ===
                                                            domain.domain
                                                        }
                                                    />
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                </>
                            }
                        >
                            <EditForm
                                {...WebsiteController.storeDomain.form(
                                    website.id,
                                )}
                                options={{ preserveScroll: true }}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <FormField
                                            label={t(
                                                'website.admin.domain_name',
                                            )}
                                            error={errors.domain}
                                            required
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="domain"
                                                    maxLength={253}
                                                    required
                                                />
                                            )}
                                        </FormField>

                                        <FormField
                                            label={t(
                                                'website.admin.domain_registrar',
                                            )}
                                            error={errors.registrar}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="registrar"
                                                    maxLength={120}
                                                />
                                            )}
                                        </FormField>

                                        <FormField
                                            label={t(
                                                'website.admin.term_months',
                                            )}
                                            error={errors.term_months}
                                            required
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="term_months"
                                                    type="number"
                                                    min={1}
                                                    max={120}
                                                    defaultValue={12}
                                                    required
                                                />
                                            )}
                                        </FormField>

                                        <label className="flex items-center gap-2 text-sm">
                                            <input
                                                type="checkbox"
                                                name="make_primary"
                                                value="1"
                                                defaultChecked
                                            />
                                            {t('website.admin.domain_primary')}
                                        </label>

                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('website.admin.domain_submit')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>

                        <EditCard
                            adding
                            canEdit={can.administer}
                            title={t('website.show.hostings')}
                            after={
                                <>
                                    <ul className="divide-border divide-y">
                                        {website.hostings.map((hosting) => (
                                            <li
                                                key={hosting.id}
                                                className="space-y-1 py-3 first:pt-0"
                                            >
                                                <div className="text-sm">
                                                    {hosting.plan}
                                                </div>
                                                <StatusPill
                                                    tone={websiteServiceTone(
                                                        hosting.status,
                                                    )}
                                                    label={hosting.status_label}
                                                />
                                                <div className="text-muted-foreground text-xs">
                                                    {t('website.show.expires', {
                                                        date: date(
                                                            hosting.expires_at,
                                                        ),
                                                    })}
                                                    {hosting.provider
                                                        ? ` · ${hosting.provider}`
                                                        : ''}
                                                </div>
                                                {editable && (
                                                    <HostingEditForm
                                                        websiteId={website.id}
                                                        hosting={hosting}
                                                    />
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                </>
                            }
                        >
                            <EditForm
                                {...WebsiteController.storeHosting.form(
                                    website.id,
                                )}
                                options={{ preserveScroll: true }}
                                className="space-y-4"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <FormField
                                            label={t(
                                                'website.admin.hosting_plan',
                                            )}
                                            error={errors.plan}
                                            required
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="plan"
                                                    maxLength={120}
                                                    required
                                                />
                                            )}
                                        </FormField>

                                        <FormField
                                            label={t(
                                                'website.admin.hosting_provider',
                                            )}
                                            error={errors.provider}
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="provider"
                                                    maxLength={120}
                                                />
                                            )}
                                        </FormField>

                                        <FormField
                                            label={t(
                                                'website.admin.term_months',
                                            )}
                                            error={errors.term_months}
                                            required
                                        >
                                            {(field) => (
                                                <Input
                                                    {...field}
                                                    name="term_months"
                                                    type="number"
                                                    min={1}
                                                    max={120}
                                                    defaultValue={12}
                                                    required
                                                />
                                            )}
                                        </FormField>

                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {processing && <Spinner />}
                                            {t('website.admin.hosting_submit')}
                                        </Button>
                                    </>
                                )}
                            </EditForm>
                        </EditCard>
                    </>
                )}

                {section === 'setup' && (
                    <>
                        {!can.manage_integration && (
                            <Notice tone="info">
                                {t('website.connection.setup_denied')}
                            </Notice>
                        )}

                        {can.manage_integration && storefrontConnection && (
                            <ConnectStore
                                websiteId={website.id}
                                address={website.host}
                                credentials={credentials}
                                webhook={webhook}
                            />
                        )}

                        {can.manage_integration && storefrontConnection && (
                            <details className="group rounded-xl border">
                                <summary className="cursor-pointer px-5 py-3 text-sm font-medium">
                                    {t('website.connect.advanced')}
                                    <span className="text-muted-foreground ml-2 font-normal">
                                        {t('website.connect.advanced_hint')}
                                    </span>
                                </summary>
                                <div className="space-y-6 p-5 pt-2">
                                    <StorefrontCredentials
                                        websiteId={website.id}
                                        credentials={credentials}
                                        scopes={credentialScopes}
                                        presets={credentialPresets}
                                        connection={storefrontConnection}
                                    />

                                    <StorefrontWebhook
                                        websiteId={website.id}
                                        webhook={webhook}
                                    />
                                </div>
                            </details>
                        )}
                    </>
                )}

                {section === 'history' && (
                    <>
                        {can.administer && (
                            <SectionCard
                                title={t('website.admin.move_title')}
                                description={t('website.admin.move_hint')}
                            >
                                {transitions.length === 0 ? (
                                    <p className="text-muted-foreground text-sm">
                                        {t('website.admin.no_moves')}
                                    </p>
                                ) : (
                                    <Form
                                        {...WebsiteController.updateStatus.form(
                                            website.id,
                                        )}
                                        options={{ preserveScroll: true }}
                                        className="space-y-4"
                                    >
                                        {({ processing, errors }) => (
                                            <>
                                                <div className="grid gap-2">
                                                    <Label htmlFor="website-status">
                                                        {t(
                                                            'website.admin.move_status',
                                                        )}
                                                    </Label>
                                                    <select
                                                        id="website-status"
                                                        name="status"
                                                        required
                                                        className={controlClass}
                                                    >
                                                        {transitions.map(
                                                            (option) => (
                                                                <option
                                                                    key={
                                                                        option.value
                                                                    }
                                                                    value={
                                                                        option.value
                                                                    }
                                                                >
                                                                    {
                                                                        option.label
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                    <InputError
                                                        message={errors.status}
                                                    />
                                                </div>

                                                <div className="grid gap-2">
                                                    <Label htmlFor="website-reason">
                                                        {t(
                                                            'website.admin.move_reason',
                                                        )}
                                                    </Label>
                                                    <ReasonTextarea
                                                        context="website_status"
                                                        id="website-reason"
                                                        name="reason"
                                                        rows={2}
                                                        required
                                                        minLength={10}
                                                        maxLength={500}
                                                        className={controlClass}
                                                    />
                                                    <InputError
                                                        message={errors.reason}
                                                    />
                                                </div>

                                                <div className="grid gap-2">
                                                    <Label htmlFor="website-internal-note">
                                                        {t(
                                                            'website.admin.move_internal_note',
                                                        )}
                                                    </Label>
                                                    <textarea
                                                        id="website-internal-note"
                                                        name="internal_note"
                                                        rows={2}
                                                        maxLength={1000}
                                                        className={controlClass}
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.internal_note
                                                        }
                                                    />
                                                </div>

                                                <div className="grid gap-2">
                                                    <Label htmlFor="website-public-note">
                                                        {t(
                                                            'website.admin.move_public_note',
                                                        )}
                                                    </Label>
                                                    <textarea
                                                        id="website-public-note"
                                                        name="public_note"
                                                        rows={2}
                                                        maxLength={1000}
                                                        className={controlClass}
                                                    />
                                                    <InputError
                                                        message={
                                                            errors.public_note
                                                        }
                                                    />
                                                </div>

                                                <Button
                                                    type="submit"
                                                    disabled={processing}
                                                    onClick={confirmStatusMove}
                                                >
                                                    {processing && <Spinner />}
                                                    {t(
                                                        'website.admin.move_submit',
                                                    )}
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                )}
                            </SectionCard>
                        )}

                        {can.administer &&
                            transitions.some(
                                (option) => option.value === 'closed',
                            ) && (
                                <SectionCard
                                    tone="destructive"
                                    title={t('website.admin.delete_title')}
                                    description={t('website.admin.delete_hint')}
                                >
                                    <Form
                                        {...WebsiteController.destroy.form(
                                            website.id,
                                        )}
                                        className="space-y-4"
                                    >
                                        {({ processing, errors }) => (
                                            <>
                                                <div className="grid gap-2">
                                                    <Label htmlFor="website-delete-reason">
                                                        {t(
                                                            'website.admin.delete_reason',
                                                        )}
                                                    </Label>
                                                    <ReasonTextarea
                                                        context="website_delete"
                                                        id="website-delete-reason"
                                                        name="reason"
                                                        rows={2}
                                                        required
                                                        minLength={10}
                                                        maxLength={500}
                                                    />
                                                    <InputError
                                                        message={errors.reason}
                                                    />
                                                </div>

                                                {/* Asked before the visit starts: the confirmation is the click. */}
                                                <ConfirmButton
                                                    type="submit"
                                                    variant="destructive"
                                                    disabled={processing}
                                                    confirm={{
                                                        description: t(
                                                            'website.admin.delete_confirm',
                                                        ),
                                                        confirmLabel: t(
                                                            'website.admin.delete_submit',
                                                        ),
                                                    }}
                                                >
                                                    {processing && <Spinner />}
                                                    {t(
                                                        'website.admin.delete_submit',
                                                    )}
                                                </ConfirmButton>
                                            </>
                                        )}
                                    </Form>
                                </SectionCard>
                            )}

                        <SectionCard title={t('website.show.history')}>
                            {website.history.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {t('website.show.no_history')}
                                </p>
                            ) : (
                                <PagedList
                                    items={[...website.history].reverse()}
                                    pageKey="history_page"
                                    bleed
                                >
                                    {(rows) => (
                                        <ol className="space-y-3">
                                            {rows.map((entry) => (
                                                <li
                                                    key={entry.id}
                                                    className="space-y-1"
                                                >
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <StatusPill
                                                            tone={websiteStatusTone(
                                                                entry.new_status,
                                                            )}
                                                            label={
                                                                entry.new_status_label
                                                            }
                                                        />
                                                        <span className="text-muted-foreground text-xs">
                                                            {new Date(
                                                                entry.changed_at,
                                                            ).toLocaleString(
                                                                locale,
                                                            )}
                                                            {entry.changed_by
                                                                ? ` · ${entry.changed_by}`
                                                                : ''}
                                                        </span>
                                                    </div>
                                                    {entry.reason && (
                                                        <p className="text-sm">
                                                            {entry.reason}
                                                        </p>
                                                    )}
                                                    {entry.internal_note && (
                                                        <p className="text-muted-foreground text-xs">
                                                            {
                                                                entry.internal_note
                                                            }
                                                        </p>
                                                    )}
                                                </li>
                                            ))}
                                        </ol>
                                    )}
                                </PagedList>
                            )}
                        </SectionCard>
                    </>
                )}
            </WebsiteWorkspace>
        </>
    );
}

const routingTones: Record<string, StatusTone> = {
    unverified: 'neutral',
    verified: 'info',
    active: 'success',
    suspended: 'warning',
};

/**
 * Whether the shared storefront may answer on a domain, and the controls that
 * move it (D30 §3): the DNS record to publish, a check that looks for it, and
 * activation or suspension. Only the moves legal from where it stands are
 * offered; the server refuses the rest regardless.
 */
function DomainRouting({
    websiteId,
    domain,
    canAdminister,
}: {
    websiteId: string;
    domain: WebsiteDomainRow;
    canAdminister: boolean;
}) {
    const { t, locale } = useTranslation();
    const status = domain.routing_status ?? 'unverified';
    const params = { website: websiteId, domain: domain.id };
    const when = (value: string | null | undefined) =>
        value ? new Date(value).toLocaleString(locale) : '—';

    return (
        <div
            className="bg-surface-subtle mt-2 space-y-2 rounded-lg border p-3 text-xs"
            data-test={`domain-routing-${domain.id}`}
        >
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">
                    {t('website.admin.routing_title')}
                </span>
                <StatusPill
                    tone={routingTones[status] ?? 'neutral'}
                    label={domain.routing_status_label ?? status}
                />
            </div>

            {domain.verification && status === 'unverified' && (
                <div className="space-y-1">
                    <p className="text-muted-foreground">
                        {t('website.admin.routing_record_hint')}
                    </p>
                    <div className="font-mono break-all">
                        TXT {domain.verification.record_name}
                    </div>
                    <div className="font-mono break-all">
                        {domain.verification.record_value}
                    </div>
                    {domain.verification.checked_at && (
                        <p className="text-muted-foreground">
                            {t('website.admin.routing_checked', {
                                date: when(domain.verification.checked_at),
                            })}
                            {domain.verification.error
                                ? ` · ${domain.verification.error}`
                                : ''}
                        </p>
                    )}
                </div>
            )}

            {domain.verified_at && (
                <p className="text-muted-foreground">
                    {t('website.admin.routing_verified', {
                        date: when(domain.verified_at),
                    })}
                </p>
            )}

            {canAdminister && (
                <div className="flex flex-wrap items-start gap-2">
                    <Form
                        {...WebsiteController.issueDomainVerification.form(
                            params,
                        )}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={processing}
                            >
                                {domain.verification
                                    ? t('website.admin.routing_reissue')
                                    : t('website.admin.routing_issue')}
                            </Button>
                        )}
                    </Form>

                    {status === 'unverified' && domain.verification && (
                        <Form
                            {...WebsiteController.checkDomainVerification.form(
                                params,
                            )}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                >
                                    {t('website.admin.routing_check')}
                                </Button>
                            )}
                        </Form>
                    )}

                    {(status === 'verified' || status === 'suspended') && (
                        <Form
                            {...WebsiteController.activateDomain.form(params)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing, errors }) => (
                                <>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={processing}
                                    >
                                        {t('website.admin.routing_activate')}
                                    </Button>
                                    <InputError message={errors.domain} />
                                </>
                            )}
                        </Form>
                    )}

                    {status === 'active' && (
                        <Form
                            {...WebsiteController.suspendDomain.form(params)}
                            options={{ preserveScroll: true }}
                            className="flex w-full flex-col gap-2"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <ReasonTextarea
                                        context="website_domain_suspend"
                                        name="reason"
                                        required
                                        minLength={10}
                                        maxLength={500}
                                        rows={2}
                                        aria-label={t(
                                            'website.admin.routing_suspend_reason',
                                        )}
                                    />
                                    <InputError message={errors.reason} />
                                    <ConfirmButton
                                        type="submit"
                                        size="sm"
                                        variant="destructive"
                                        disabled={processing}
                                        className="self-start"
                                        confirm={{
                                            description: (
                                                <>
                                                    {t(
                                                        'common.confirm.description',
                                                    )}{' '}
                                                    <span className="text-foreground font-medium break-all">
                                                        {domain.domain}
                                                    </span>
                                                </>
                                            ),
                                        }}
                                    >
                                        {t('website.admin.routing_suspend')}
                                    </ConfirmButton>
                                </>
                            )}
                        </Form>
                    )}
                </div>
            )}
        </div>
    );
}

AdminWebsiteShow.layout = {
    breadcrumbs: [
        {
            title: 'nav.partner_websites',
            href: index(),
        },
    ],
};
