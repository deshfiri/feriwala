import { BookMarked, Plus, Trash2 } from '@/components/icons';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Form, Head, Link, router, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import PageHeader from '@/components/page-header';
import ProductLabelPill from '@/components/product-label-pill';
import type { ProductLabel } from '@/components/product-label-pill';
import ProductLabelsDialog from '@/components/product-labels-dialog';
import StatusPill from '@/components/status-pill';
import WebsiteWorkspace from '@/components/website-workspace';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import WebsiteProductPicker from '@/components/website-product-picker';
import WebsiteSelectionDialog from '@/components/website-selection-dialog';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import AdminWebsiteHomeController from '@/actions/App/Http/Controllers/Admin/WebsiteHomeController';
import AdminWebsiteProductController from '@/actions/App/Http/Controllers/Admin/WebsiteProductController';
import WebsiteHomeController from '@/actions/App/Http/Controllers/Erp/WebsiteHomeController';
import WebsiteProductController from '@/actions/App/Http/Controllers/Erp/WebsiteProductController';
import { index as adminWebsitesIndex } from '@/routes/admin/websites';
import { index as partnerSellingCatalogue } from '@/routes/catalog';
import { go as manageWebsiteGo } from '@/routes/websites';
import type { Column, Paginator } from '@/types';
import type { WebsiteSelection, WebsiteSummary } from '@/types/website';

type Props = {
    /**
     * Whose screen this is. Platform staff editing a partner's storefront get
     * the same page on the admin routes, with a panel for adding products in
     * place of the partner's own catalogue pages.
     */
    scope?: 'partner' | 'admin';
    website: WebsiteSummary;
    selections: Paginator<WebsiteSelection>;
    filters: {
        search: string | null;
        status: string | null;
        category: string | null;
    };
    statuses: { value: string; label: string }[];
    /** The shop's product labels (D52). */
    labels?: ProductLabel[];
    publishing: {
        limit: number | null;
        used: number;
        remaining: number | null;
    };
};

const selectClass =
    'border-input bg-background focus-visible:ring-ring h-9 rounded-lg border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none';

const tones: Record<string, 'success' | 'warning' | 'neutral'> = {
    published: 'success',
    selected: 'warning',
    unpublished: 'neutral',
};

const syncTones: Record<string, 'success' | 'warning' | 'danger'> = {
    synced: 'success',
    pending: 'warning',
    failed: 'danger',
};

/**
 * What one storefront sells (§15, §15.1, P5-2–P5-7).
 *
 * Products are **chosen** from the Banij catalogue, never written here
 * (§12, §16.3). Each row shows what the shop charges, where the storefront's
 * copy stands, and — from the server — the bounds the partner may price
 * within; every figure is checked again when it is saved.
 */
export default function WebsiteProducts({
    scope = 'partner',
    website,
    selections,
    filters,
    statuses,
    labels = [],
    publishing,
}: Props) {
    const { t, locale } = useTranslation();
    const admin = scope === 'admin';
    const api = admin
        ? AdminWebsiteProductController
        : WebsiteProductController;

    if (admin) {
        setLayoutProps({
            breadcrumbs: [
                { title: 'nav.partner_websites', href: adminWebsitesIndex() },
            ],
        });
    }

    const { setFilter } = useTableQuery({ only: ['selections', 'filters'] });
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<string | null>(null);
    // Looked up by id on every render, so a row that has gone from the page
    // (another page, a filter) takes its dialog with it.
    const editingRow = selections.data.find((row) => row.id === editing);
    const [labelling, setLabelling] = useState<string | null>(null);
    const labellingRow = selections.data.find((row) => row.id === labelling);
    const homeActions = admin
        ? AdminWebsiteHomeController
        : WebsiteHomeController;

    const allowance =
        publishing.limit === null
            ? t('website.products.published_unlimited', {
                  used: String(publishing.used),
              })
            : t('website.products.published_of', {
                  used: String(publishing.used),
                  limit: String(publishing.limit),
              });

    const priceMain = (row: WebsiteSelection) =>
        row.price ? (
            <MoneyAmount amount={row.price} />
        ) : (
            <span className="text-warning-foreground text-xs font-medium">
                {t('website.products.no_price')}
            </span>
        );

    // The promotion and the price bounds under the price.
    const priceExtras = (row: WebsiteSelection) => (
        <>
            {row.promotional_price && (
                <div className="text-muted-foreground text-xs">
                    {t('website.products.promotion')}:{' '}
                    {row.promotional_price.formatted}
                    {!row.promotion_applies &&
                        ` (${
                            row.promotion_ends_at &&
                            new Date(row.promotion_ends_at) <= new Date()
                                ? t('website.products.promotion_ended')
                                : t('website.products.promotion_scheduled')
                        })`}
                </div>
            )}

            {(row.promotion_starts_at || row.promotion_ends_at) && (
                <div className="text-muted-foreground text-xs">
                    {row.promotion_starts_at
                        ? new Date(row.promotion_starts_at).toLocaleString(
                              locale,
                          )
                        : '…'}{' '}
                    –{' '}
                    {row.promotion_ends_at
                        ? new Date(row.promotion_ends_at).toLocaleString(locale)
                        : '…'}
                </div>
            )}

            {row.terms.minimum && (
                <div className="text-muted-foreground text-xs">
                    {t('website.products.bounds', {
                        minimum: row.terms.minimum.formatted,
                        maximum: row.terms.maximum?.formatted ?? '—',
                    })}
                </div>
            )}
        </>
    );

    const priceCell = (row: WebsiteSelection) => (
        <div className="space-y-1">
            {priceMain(row)}
            {priceExtras(row)}
        </div>
    );

    // The same actions in the table and in the phone's card layout: without
    // them in the card, a phone could neither publish nor edit.
    const rowActions = (row: WebsiteSelection) => (
        <div className="flex flex-wrap items-center gap-1 min-[1400px]:min-w-44">
            <Form
                {...api.updatePublication.form({
                    website: website.id,
                    selection: row.id,
                })}
                options={{ preserveScroll: true }}
                transform={(data) => ({
                    ...data,
                    published: row.status === 'published' ? 0 : 1,
                })}
            >
                {({ processing, errors }) => (
                    <div className="space-y-1">
                        {row.status === 'published' ? (
                            <ConfirmButton
                                type="submit"
                                size="sm"
                                variant="outline"
                                disabled={processing}
                                confirm={{
                                    confirmLabel: t(
                                        'website.products.unpublish',
                                    ),
                                }}
                            >
                                {processing && <Spinner />}
                                {t('website.products.unpublish')}
                            </ConfirmButton>
                        ) : (
                            <Button
                                type="submit"
                                size="sm"
                                variant="default"
                                disabled={processing}
                            >
                                {processing && <Spinner />}
                                {t('website.products.publish')}
                            </Button>
                        )}
                        <InputError message={errors.product ?? errors.price} />
                    </div>
                )}
            </Form>

            <Button
                size="sm"
                variant="ghost"
                onClick={() => setEditing(row.id)}
            >
                {t('website.products.edit')}
            </Button>
            <Button
                size="sm"
                variant="ghost"
                onClick={() => setLabelling(row.id)}
                data-test="product-labels"
            >
                {t('website_home.ui.assign.button')}
            </Button>
            {/* Off sale first, then gone: one on sale is unpublished before it
                can be deleted. */}
            {row.status !== 'published' && (
                <ConfirmButton
                    size="sm"
                    variant="ghost"
                    className="text-danger"
                    confirm={{
                        title: t('website.products.delete_title', {
                            name: row.product.name,
                        }),
                        description: t('website.products.delete_body'),
                        confirmLabel: t('common.actions.delete'),
                    }}
                    onClick={() =>
                        router.delete(
                            api.destroy.url({
                                website: website.id,
                                selection: row.id,
                            }),
                            { preserveScroll: true },
                        )
                    }
                    data-test="delete-product"
                >
                    <Trash2 aria-hidden="true" />
                    {t('common.actions.delete')}
                </ConfirmButton>
            )}
        </div>
    );

    const addButton = (
        <Button
            type="button"
            size="sm"
            onClick={() => setAdding(true)}
            data-test="add-product"
        >
            <Plus aria-hidden="true" />
            {t('website.products.picker_title')}
        </Button>
    );

    const columns: Column<WebsiteSelection>[] = [
        {
            key: 'product',
            header: t('website.products.columns.product'),
            cell: (row) => (
                // A long name wraps rather than pushing the actions out of sight.
                <div className="max-w-64 min-w-36 whitespace-normal">
                    <div className="text-sm font-medium wrap-break-word">
                        {row.product.name}
                    </div>
                    <div className="text-muted-foreground truncate font-mono text-xs">
                        {row.product.sku}
                    </div>
                </div>
            ),
        },
        {
            key: 'status',
            header: t('website.products.columns.status'),
            cell: (row) => (
                <div className="space-y-1">
                    <div className="flex flex-wrap gap-1">
                        <StatusPill
                            tone={tones[row.status] ?? 'neutral'}
                            label={row.status_label}
                        />
                        <StatusPill
                            tone={syncTones[row.sync_status] ?? 'neutral'}
                            label={row.sync_label}
                        />
                    </div>
                    {row.last_synced_at && (
                        <div className="text-muted-foreground text-xs">
                            {new Date(row.last_synced_at).toLocaleString(
                                locale,
                            )}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'price',
            header: t('website.products.columns.price'),
            align: 'end',
            cell: priceCell,
        },
        {
            key: 'placement',
            header: t('website.products.columns.placement'),
            priority: 'secondary',
            cell: (row) => (
                <div className="text-muted-foreground space-y-1 text-xs">
                    <div>{row.category?.name}</div>
                    <div>
                        {t('website.products.order', {
                            order: String(row.display_order),
                        })}
                    </div>
                    {row.is_featured && (
                        <div className="text-foreground font-medium">
                            {t('website.products.featured')}
                        </div>
                    )}
                    {(row.labels ?? []).length > 0 && (
                        <div className="flex flex-wrap gap-1 pt-0.5">
                            {labels
                                .filter((label) =>
                                    row.labels?.includes(label.id),
                                )
                                .map((label) => (
                                    <ProductLabelPill
                                        key={label.id}
                                        name={label.name}
                                        background={label.background}
                                        color={label.color}
                                    />
                                ))}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'actions',
            header: t('website.products.columns.actions'),
            cell: rowActions,
        },
    ];

    return (
        <>
            <Head title={t('website.products.title')} />

            <WebsiteWorkspace
                website={website}
                scope={scope}
                current="products"
            >
                <PageHeader
                    title={t('website.products.title')}
                    description={allowance}
                    actions={
                        // The partner's own catalogue pages are theirs; staff
                        // add products from a panel.
                        admin ? (
                            addButton
                        ) : (
                            <Button size="sm" asChild>
                                <Link href={partnerSellingCatalogue()}>
                                    {t('website.products.choose')}
                                </Link>
                            </Button>
                        )
                    }
                />
                <RestrictionNotices
                    features={[
                        'product_management',
                        'product_publishing',
                        'partner_selling',
                    ]}
                />

                <DataTable
                    columns={columns}
                    paginator={selections}
                    rowKey={(row) => row.id}
                    caption={t('website.products.title')}
                    searchPlaceholder={t('common.search.products')}
                    searchHelp={t('website.products.search')}
                    onlyReload={['selections', 'filters']}
                    activeFilters={filters.status ? 1 : 0}
                    filters={
                        <select
                            aria-label={t('website.products.columns.status')}
                            value={filters.status ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'status',
                                    event.target.value || undefined,
                                )
                            }
                            className={selectClass}
                        >
                            <option value="">
                                {t('website.products.all_statuses')}
                            </option>
                            {statuses.map((status) => (
                                <option key={status.value} value={status.value}>
                                    {status.label}
                                </option>
                            ))}
                        </select>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            {/* The name with its price beside it, the state
                                under them, then the promotion, then the
                                actions. */}
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0 text-sm font-medium break-words">
                                    {row.product.name}
                                </div>
                                <div className="shrink-0 text-end">
                                    {priceMain(row)}
                                </div>
                            </div>
                            <StatusPill
                                tone={tones[row.status] ?? 'neutral'}
                                label={row.status_label}
                            />
                            <div className="space-y-1 empty:hidden">
                                {priceExtras(row)}
                            </div>
                            {rowActions(row)}
                        </div>
                    )}
                    emptyState={
                        <ListEmptyState
                            icon={BookMarked}
                            title={t('website.products.empty')}
                            description={t('website.products.empty_help')}
                            action={
                                admin ? (
                                    addButton
                                ) : (
                                    <Button asChild>
                                        <Link href={partnerSellingCatalogue()}>
                                            {t('website.products.choose')}
                                        </Link>
                                    </Button>
                                )
                            }
                        />
                    }
                />

                {admin && adding && (
                    <WebsiteProductPicker
                        searchUrl={AdminWebsiteProductController.available.url(
                            website.id,
                        )}
                        storeUrl={AdminWebsiteProductController.store.url(
                            website.id,
                        )}
                        onClose={() => setAdding(false)}
                    />
                )}

                {editingRow && (
                    <WebsiteSelectionDialog
                        // Keyed by the selection, so each opening starts from
                        // what is saved for that product alone.
                        key={editingRow.id}
                        scope={scope}
                        websiteId={website.id}
                        row={editingRow}
                        onClose={() => setEditing(null)}
                    />
                )}

                {labellingRow && (
                    <ProductLabelsDialog
                        key={labellingRow.id}
                        product={labellingRow.product.name}
                        labels={labels}
                        chosen={labellingRow.labels ?? []}
                        most={5}
                        saveUrl={homeActions.updateProductLabels.url({
                            website: website.id,
                            selection: labellingRow.id,
                        })}
                        onClose={() => setLabelling(null)}
                    />
                )}
            </WebsiteWorkspace>
        </>
    );
}

WebsiteProducts.layout = {
    breadcrumbs: [
        {
            title: 'nav.manage_websites',
            href: manageWebsiteGo('manage'),
        },
    ],
};
