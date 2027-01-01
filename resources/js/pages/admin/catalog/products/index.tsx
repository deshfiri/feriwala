import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ImageOff, Plus, BookMarked, Trash2, X } from '@/components/icons';
import ProductBulkController from '@/actions/App/Http/Controllers/Admin/ProductBulkController';
import ProductController from '@/actions/App/Http/Controllers/Admin/ProductController';
import AlertError from '@/components/alert-error';
import DataTable from '@/components/data-table/data-table';
import FormField from '@/components/forms/form-field';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { create, edit } from '@/routes/admin/catalog/products';
import { index as trashIndex } from '@/routes/admin/catalog/products/trash';
import type {
    CatalogAbilities,
    CatalogOption,
    Column,
    Paginator,
    ProductBulkOptions,
    ProductListFilters,
    ProductRow,
    SalesChannelName,
} from '@/types';
import TrashReasonDialog from './trash-reason-dialog';
import ReasonTextarea from '@/components/forms/reason-textarea';

type Props = {
    products: Paginator<ProductRow>;
    filters: ProductListFilters;
    filter_options: { categories: CatalogOption[]; brands: CatalogOption[] };
    can: CatalogAbilities;
    bulk: ProductBulkOptions;
};

/**
 * One bulk action, as the select encodes it: `transition:active`,
 * `channel:wholesale:1`, `feature:0`.
 */
type BulkChoice =
    | { action: 'transition'; status: string; requiresReason: boolean }
    | { action: 'channel'; channel: SalesChannelName; enable: boolean }
    | { action: 'feature'; enable: boolean }
    | { action: 'category' }
    | { action: 'brand' };

const CHANNELS: SalesChannelName[] = ['partner_selling', 'wholesale'];

const selectClass =
    'border-input bg-background focus-visible:ring-ring h-8 rounded-md border px-2 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * The central catalogue (§11).
 *
 * Server-paginated, searched, filtered and sorted in the database (§39): a
 * catalogue grows to thousands of products, and a browser can only filter what
 * it was sent. The wholesale price is the server's own rendering — the page
 * formats no money.
 *
 * Bulk actions offer only what this person's permissions reach, and every
 * product is still checked by the server for its own move. What the server
 * refused is listed by product with its reason, rather than summarised away.
 */
export default function AdminProducts({
    products,
    filters,
    filter_options,
    can,
    bulk,
}: Props) {
    const { t } = useTranslation();
    const { search, setFilter, clearAll } = useTableQuery({
        only: ['products', 'filters'],
    });

    const [selected, setSelected] = useState<Set<string | number>>(
        () => new Set(),
    );
    const [choice, setChoice] = useState('');
    const [confirming, setConfirming] = useState(false);

    const offersBulk =
        bulk.transitions.length > 0 ||
        bulk.enable_channels ||
        bulk.disable_channels ||
        bulk.feature ||
        bulk.assign;

    const filtered =
        search !== '' || Object.values(filters).some((value) => value !== null);

    const columns: Column<ProductRow>[] = [
        {
            key: 'name',
            header: t('catalog.products.columns.product'),
            sortable: true,
            cell: (row) => (
                <div className="flex min-w-0 items-center gap-3">
                    <ListingImage row={row} />
                    <div className="min-w-48 space-y-0.5">
                        {/* A long name takes a second line rather than
                            pushing the columns after it off the table. */}
                        <Link
                            href={edit(row.id)}
                            className="line-clamp-2 max-w-72 font-medium hover:underline 2xl:max-w-md"
                        >
                            {row.name}
                        </Link>
                        <div className="flex flex-wrap items-center gap-1.5">
                            <span className="text-muted-foreground font-mono text-xs">
                                {row.sku}
                            </span>
                            {row.is_featured && (
                                <StatusPill
                                    tone="info"
                                    label={t('catalog.products.featured')}
                                />
                            )}
                        </div>
                    </div>
                </div>
            ),
        },
        {
            key: 'category',
            header: t('catalog.products.columns.category'),
            priority: 'secondary',
            cell: (row) => row.category,
        },
        {
            key: 'brand',
            header: t('catalog.products.columns.brand'),
            priority: 'secondary',
            cell: (row) => row.brand ?? '—',
        },
        {
            key: 'stock',
            header: t('catalog.products.columns.stock'),
            cell: (row) => <StockState row={row} />,
        },
        {
            key: 'wholesale_price',
            header: t('catalog.products.columns.wholesale_price'),
            align: 'end',
            sortable: true,
            cell: (row) => <MoneyAmount amount={row.wholesale_price} />,
        },
        {
            key: 'status',
            header: t('catalog.products.columns.status'),
            cell: (row) => (
                <ProductStatusPill status={row.status} tone={row.status_tone} />
            ),
        },
        {
            key: 'actions',
            header: '',
            align: 'end',
            alwaysVisible: true,
            // Only a product that can be deleted has anything here.
            pinned: false,
            cell: (row) => <RowLinks row={row} can={can} />,
        },
    ];

    const parsed = parseChoice(choice, bulk);

    const describe = (value: BulkChoice): string => {
        switch (value.action) {
            case 'transition':
                return t(`catalog.products.transitions.${value.status}`);
            case 'channel':
                return t(
                    value.enable
                        ? 'catalog.products.bulk.enable_channel'
                        : 'catalog.products.bulk.disable_channel',
                    { channel: t(`catalog.channels.${value.channel}`) },
                );
            case 'feature':
                return t(
                    value.enable
                        ? 'catalog.products.bulk.feature'
                        : 'catalog.products.bulk.unfeature',
                );
            case 'category':
                return t('catalog.products.bulk.assign_category');
            case 'brand':
                return t('catalog.products.bulk.assign_brand');
        }
    };

    return (
        <>
            <Head title={t('catalog.products.title')} />

            <PageContainer>
                <PageHeader
                    title={t('catalog.products.title')}
                    actions={
                        <>
                            {can.delete && (
                                <>
                                    {/* On a phone an icon, so adding a product
                                        has the width. */}
                                    <Button
                                        variant="outline"
                                        size="icon"
                                        asChild
                                        className="size-10 h-10! w-10! sm:hidden"
                                    >
                                        <Link
                                            href={trashIndex()}
                                            aria-label={t(
                                                'catalog.products.trash.open',
                                            )}
                                        >
                                            <Trash2 aria-hidden="true" />
                                        </Link>
                                    </Button>
                                    <Button
                                        variant="outline"
                                        asChild
                                        className="max-sm:hidden"
                                    >
                                        <Link href={trashIndex()}>
                                            <Trash2
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            {t('catalog.products.trash.open')}
                                        </Link>
                                    </Button>
                                </>
                            )}
                            {can.create && (
                                <Button asChild>
                                    <Link href={create()}>
                                        <Plus
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        {t('catalog.products.create')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <DataTable
                    columns={columns}
                    paginator={products}
                    rowKey={(row) => row.id}
                    caption={t('catalog.products.caption')}
                    searchPlaceholder={t('common.search.products')}
                    searchHelp={t('catalog.products.search')}
                    onlyReload={['products', 'filters']}
                    selection={
                        offersBulk
                            ? { selected, onChange: setSelected }
                            : undefined
                    }
                    bulkActions={
                        offersBulk
                            ? (rows) => (
                                  <>
                                      <select
                                          aria-label={t(
                                              'catalog.products.bulk.label',
                                          )}
                                          value={choice}
                                          onChange={(event) =>
                                              setChoice(event.target.value)
                                          }
                                          className={selectClass}
                                      >
                                          <option value="">
                                              {t(
                                                  'catalog.products.bulk.choose',
                                              )}
                                          </option>
                                          <BulkOptions bulk={bulk} />
                                      </select>
                                      <Button
                                          size="sm"
                                          disabled={
                                              parsed === null ||
                                              rows.size > bulk.max
                                          }
                                          onClick={() => setConfirming(true)}
                                      >
                                          {t('catalog.products.bulk.apply')}
                                      </Button>
                                      <Button
                                          size="sm"
                                          variant="ghost"
                                          onClick={() => setSelected(new Set())}
                                      >
                                          {t('catalog.products.bulk.clear')}
                                      </Button>
                                  </>
                              )
                            : undefined
                    }
                    filters={
                        <>
                            <select
                                aria-label={t(
                                    'catalog.products.filters.status',
                                )}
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
                                    {t('catalog.products.filters.all_statuses')}
                                </option>
                                {LIFECYCLE.map((status) => (
                                    <option key={status} value={status}>
                                        {t(`catalog.products.status.${status}`)}
                                    </option>
                                ))}
                            </select>

                            <select
                                aria-label={t(
                                    'catalog.products.filters.category',
                                )}
                                value={filters.category ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'category',
                                        event.target.value || undefined,
                                    )
                                }
                                className={`${selectClass} max-w-48`}
                            >
                                <option value="">
                                    {t(
                                        'catalog.products.filters.all_categories',
                                    )}
                                </option>
                                {filter_options.categories.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>

                            <select
                                aria-label={t('catalog.products.filters.brand')}
                                value={filters.brand ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'brand',
                                        event.target.value || undefined,
                                    )
                                }
                                className={`${selectClass} max-w-40`}
                            >
                                <option value="">
                                    {t('catalog.products.filters.all_brands')}
                                </option>
                                {filter_options.brands.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>

                            <select
                                aria-label={t(
                                    'catalog.products.filters.channel',
                                )}
                                value={filters.channel ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'channel',
                                        event.target.value || undefined,
                                    )
                                }
                                className={selectClass}
                            >
                                <option value="">
                                    {t('catalog.products.filters.all_channels')}
                                </option>
                                {CHANNELS.flatMap((channel) => [
                                    `${channel}_enabled`,
                                    `${channel}_disabled`,
                                ]).map((status) => (
                                    <option key={status} value={status}>
                                        {t(`catalog.products.status.${status}`)}
                                    </option>
                                ))}
                            </select>

                            <select
                                aria-label={t(
                                    'catalog.products.filters.featured',
                                )}
                                value={filters.featured ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'featured',
                                        event.target.value || undefined,
                                    )
                                }
                                className={selectClass}
                            >
                                <option value="">
                                    {t('catalog.products.filters.featured_any')}
                                </option>
                                <option value="yes">
                                    {t('catalog.products.filters.featured_yes')}
                                </option>
                                <option value="no">
                                    {t('catalog.products.filters.featured_no')}
                                </option>
                            </select>

                            {filtered && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={clearAll}
                                >
                                    <X className="size-4" aria-hidden="true" />
                                    {t('catalog.products.filters.clear')}
                                </Button>
                            )}
                        </>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-3">
                                <div className="flex min-w-0 items-start gap-3">
                                    <ListingImage row={row} />
                                    <div className="min-w-0 space-y-0.5">
                                        <Link
                                            href={edit(row.id)}
                                            className="block truncate font-medium hover:underline"
                                        >
                                            {row.name}
                                        </Link>
                                        <p className="text-muted-foreground font-mono text-xs">
                                            {row.sku}
                                        </p>
                                        <p className="text-muted-foreground text-xs">
                                            {row.category}
                                            {row.brand ? ` · ${row.brand}` : ''}
                                        </p>
                                    </div>
                                </div>
                                <div className="flex shrink-0 flex-col items-end gap-1">
                                    <MoneyAmount amount={row.wholesale_price} />
                                    <ProductStatusPill
                                        status={row.status}
                                        tone={row.status_tone}
                                    />
                                    {row.is_featured && (
                                        <StatusPill
                                            tone="info"
                                            label={t(
                                                'catalog.products.featured',
                                            )}
                                        />
                                    )}
                                </div>
                            </div>
                            <div className="flex items-center justify-between gap-2">
                                <StockState row={row} />
                                <div className="flex items-center">
                                    {offersBulk && (
                                        <label className="flex size-9 items-center justify-center">
                                            <input
                                                type="checkbox"
                                                checked={selected.has(row.id)}
                                                onChange={() => {
                                                    const next = new Set(
                                                        selected,
                                                    );

                                                    if (next.has(row.id)) {
                                                        next.delete(row.id);
                                                    } else {
                                                        next.add(row.id);
                                                    }

                                                    setSelected(next);
                                                }}
                                                className="size-4"
                                            />
                                            <span className="sr-only">
                                                {row.name}
                                            </span>
                                        </label>
                                    )}
                                    <RowLinks row={row} can={can} />
                                </div>
                            </div>
                        </div>
                    )}
                    viewStorageKey="admin-products"
                    // Five to a row on a desktop screen, fewer as it narrows.
                    tileGridClassName="grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5"
                    renderTile={(row) => <ProductTile row={row} can={can} />}
                    emptyState={
                        <EmptyState
                            icon={BookMarked}
                            title={t(
                                filtered
                                    ? 'catalog.products.no_matches'
                                    : 'catalog.products.empty',
                            )}
                        />
                    }
                />
            </PageContainer>

            {confirming && parsed && (
                <BulkConfirmDialog
                    choice={parsed}
                    options={filter_options}
                    label={describe(parsed)}
                    ids={Array.from(selected).map(String)}
                    max={bulk.max}
                    onClose={() => setConfirming(false)}
                    onDone={() => {
                        setSelected(new Set());
                        setChoice('');
                        setConfirming(false);
                    }}
                />
            )}
        </>
    );
}

const LIFECYCLE = [
    'draft',
    'pending_review',
    'active',
    'inactive',
    'out_of_stock',
    'discontinued',
    'archived',
];

function parseChoice(
    value: string,
    bulk: ProductBulkOptions,
): BulkChoice | null {
    const [action, first, second] = value.split(':');

    if (action === 'transition') {
        const target = bulk.transitions.find((item) => item.value === first);

        return target
            ? {
                  action,
                  status: target.value,
                  requiresReason: target.requires_reason,
              }
            : null;
    }

    if (action === 'channel' && CHANNELS.includes(first as SalesChannelName)) {
        return {
            action,
            channel: first as SalesChannelName,
            enable: second === '1',
        };
    }

    if (action === 'feature') {
        return { action, enable: first === '1' };
    }

    if ((action === 'category' || action === 'brand') && bulk.assign) {
        return { action };
    }

    return null;
}

function BulkOptions({ bulk }: { bulk: ProductBulkOptions }) {
    const { t } = useTranslation();

    return (
        <>
            {bulk.transitions.length > 0 && (
                <optgroup label={t('catalog.products.bulk.lifecycle')}>
                    {bulk.transitions.map((target) => (
                        <option
                            key={target.value}
                            value={`transition:${target.value}`}
                        >
                            {t(`catalog.products.transitions.${target.value}`)}
                        </option>
                    ))}
                </optgroup>
            )}

            {(bulk.enable_channels || bulk.disable_channels) && (
                <optgroup label={t('catalog.products.bulk.channels')}>
                    {CHANNELS.flatMap((channel) => [
                        bulk.enable_channels && (
                            <option
                                key={`${channel}-on`}
                                value={`channel:${channel}:1`}
                            >
                                {t('catalog.products.bulk.enable_channel', {
                                    channel: t(`catalog.channels.${channel}`),
                                })}
                            </option>
                        ),
                        bulk.disable_channels && (
                            <option
                                key={`${channel}-off`}
                                value={`channel:${channel}:0`}
                            >
                                {t('catalog.products.bulk.disable_channel', {
                                    channel: t(`catalog.channels.${channel}`),
                                })}
                            </option>
                        ),
                    ])}
                </optgroup>
            )}

            {bulk.assign && (
                <optgroup label={t('catalog.products.bulk.placement')}>
                    <option value="category">
                        {t('catalog.products.bulk.assign_category')}
                    </option>
                    <option value="brand">
                        {t('catalog.products.bulk.assign_brand')}
                    </option>
                </optgroup>
            )}

            {bulk.feature && (
                <optgroup label={t('catalog.products.bulk.featuring')}>
                    <option value="feature:1">
                        {t('catalog.products.bulk.feature')}
                    </option>
                    <option value="feature:0">
                        {t('catalog.products.bulk.unfeature')}
                    </option>
                </optgroup>
            )}
        </>
    );
}

/**
 * Confirms a bulk action and sends it.
 *
 * The server answers with one notification: how many changed, and each product
 * that was left alone with the reason.
 */
function BulkConfirmDialog({
    choice,
    options,
    label,
    ids,
    max,
    onClose,
    onDone,
}: {
    choice: BulkChoice;
    /** Where products may be filed; switched-off ones are labelled, not hidden. */
    options: { categories: CatalogOption[]; brands: CatalogOption[] };
    label: string;
    ids: string[];
    max: number;
    onClose: () => void;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const [reason, setReason] = useState('');
    const [target, setTarget] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    const submit = () => {
        router.post(
            ProductBulkController.url(),
            {
                products: ids,
                action: choice.action,
                ...(choice.action === 'transition'
                    ? { status: choice.status, reason: reason || null }
                    : {}),
                ...(choice.action === 'channel'
                    ? { channel: choice.channel, enable: choice.enable }
                    : {}),
                ...(choice.action === 'feature'
                    ? { enable: choice.enable }
                    : {}),
                ...(choice.action === 'category' ? { category: target } : {}),
                // A blank brand is "no brand", sent as null so it is present.
                ...(choice.action === 'brand'
                    ? { brand: target === '' ? null : target }
                    : {}),
            },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (failed) => setErrors(failed),
                onSuccess: onDone,
            },
        );
    };

    const reasonRequired =
        choice.action === 'transition' && choice.requiresReason;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('catalog.products.bulk.confirm_title', {
                            count: ids.length,
                        })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('catalog.products.bulk.confirm_help')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <p className="text-sm font-medium">
                        {t('catalog.products.bulk.confirm_action', {
                            action: label,
                        })}
                    </p>

                    {choice.action === 'transition' && (
                        <FormField
                            label={t('catalog.products.bulk.reason')}
                            required={reasonRequired}
                            error={errors.reason}
                        >
                            {(field) => (
                                <ReasonTextarea
                                    context="product"
                                    {...field}
                                    rows={3}
                                    maxLength={2000}
                                    required={reasonRequired}
                                    value={reason}
                                    onChange={(event) =>
                                        setReason(event.target.value)
                                    }
                                    className="border-input bg-background focus-visible:ring-ring w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                />
                            )}
                        </FormField>
                    )}

                    {(choice.action === 'category' ||
                        choice.action === 'brand') && (
                        <FormField
                            label={t(
                                choice.action === 'category'
                                    ? 'catalog.products.bulk.target_category'
                                    : 'catalog.products.bulk.target_brand',
                            )}
                            required={choice.action === 'category'}
                            error={errors[choice.action]}
                        >
                            {(field) => (
                                <select
                                    {...field}
                                    value={target}
                                    onChange={(event) =>
                                        setTarget(event.target.value)
                                    }
                                    className="border-input bg-background focus-visible:ring-ring h-9 w-full rounded-md border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none"
                                >
                                    <option value="">
                                        {t(
                                            choice.action === 'category'
                                                ? 'catalog.products.bulk.choose_target'
                                                : 'catalog.products.bulk.no_brand',
                                        )}
                                    </option>
                                    {(choice.action === 'category'
                                        ? options.categories
                                        : options.brands
                                    ).map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.is_available
                                                ? option.label
                                                : t(
                                                      'catalog.products.bulk.switched_off',
                                                      { name: option.label },
                                                  )}
                                        </option>
                                    ))}
                                </select>
                            )}
                        </FormField>
                    )}

                    {Object.keys(errors).filter((key) => key !== 'reason')
                        .length > 0 && (
                        <AlertError
                            errors={Object.entries(errors)
                                .filter(([key]) => key !== 'reason')
                                .map(([, message]) => message)}
                        />
                    )}

                    <p className="text-muted-foreground text-xs">
                        {t('catalog.products.bulk.limit', { max })}
                    </p>
                </div>

                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.actions.cancel')}
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={
                            processing ||
                            (reasonRequired && reason.trim() === '') ||
                            (choice.action === 'category' && target === '')
                        }
                    >
                        {t('catalog.products.bulk.apply')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * The listing image, or a placeholder that says there is none in words.
 */
function ListingImage({ row }: { row: ProductRow }) {
    const { t } = useTranslation();

    return row.image_url ? (
        <img
            src={row.image_url}
            alt=""
            className="bg-muted size-10 shrink-0 rounded-md border object-cover"
        />
    ) : (
        <span
            className="bg-muted text-muted-foreground flex size-10 shrink-0 items-center justify-center rounded-md border"
            title={t('catalog.products.no_image')}
        >
            <ImageOff className="size-4" aria-hidden="true" />
            <span className="sr-only">{t('catalog.products.no_image')}</span>
        </span>
    );
}

/**
 * Whether the product can be ordered from central stock right now.
 *
 * The word carries the meaning, never the colour alone (§33.9): "In stock" or
 * "Out of stock", with the quantity beside it when there is some. The figure is
 * the server's own — the same one a website is told.
 */
function StockState({ row }: { row: ProductRow }) {
    const { t } = useTranslation();

    return (
        <div className="flex items-center gap-2">
            <StatusPill
                tone={row.in_stock ? 'success' : 'danger'}
                label={t(
                    row.in_stock
                        ? 'catalog.products.stock.in_stock'
                        : 'catalog.products.stock.out_of_stock',
                )}
            />
            {row.in_stock && (
                <span className="text-muted-foreground text-xs tabular-nums">
                    {row.stock_quantity}
                </span>
            )}
        </div>
    );
}

/**
 * A product in the tile view. On a phone it is the Partner's product card: the
 * labels on the photo, the price under a hairline, and the way in as a button
 * across its foot.
 */
function ProductTile({ row, can }: { row: ProductRow; can: CatalogAbilities }) {
    const { t } = useTranslation();
    const phonePill = 'px-1.5 py-0 text-2xs';

    return (
        <>
            <Link
                href={edit(row.id)}
                className="bg-muted relative block aspect-square overflow-hidden rounded-t-xl"
            >
                {row.image_url ? (
                    <img
                        src={row.image_url}
                        alt=""
                        className="size-full object-cover"
                    />
                ) : (
                    <span className="text-muted-foreground flex size-full flex-col items-center justify-center gap-1 text-xs">
                        <ImageOff className="size-6" aria-hidden="true" />
                        {t('catalog.products.no_image')}
                    </span>
                )}
                {/* The selection box has the other corner at the top. */}
                <span className="absolute inset-1.5 flex flex-col justify-between sm:hidden">
                    <span className="flex flex-col items-end gap-1">
                        <ProductStatusPill
                            status={row.status}
                            tone={row.status_tone}
                            className={phonePill}
                        />
                        {row.is_featured && (
                            <StatusPill
                                tone="info"
                                label={t('catalog.products.featured')}
                                className={phonePill}
                            />
                        )}
                    </span>
                    <StatusPill
                        tone={row.in_stock ? 'success' : 'danger'}
                        label={t(
                            row.in_stock
                                ? 'catalog.products.stock.in_stock'
                                : 'catalog.products.stock.out_of_stock',
                        )}
                        className={phonePill}
                    />
                </span>
            </Link>
            <div className="flex flex-1 flex-col gap-2 p-2.5 sm:p-3">
                <div className="flex min-w-0 flex-col gap-0.5">
                    <Link
                        href={edit(row.id)}
                        className="line-clamp-2 font-medium hover:underline max-sm:min-h-9 max-sm:text-sm max-sm:leading-[1.125rem]"
                    >
                        {row.name}
                    </Link>
                    <p className="text-muted-foreground font-mono text-xs max-sm:order-first max-sm:truncate max-sm:text-[11px]">
                        {row.sku}
                    </p>
                    <p className="text-muted-foreground truncate text-xs max-sm:text-[11px]">
                        {row.category}
                        {row.brand ? ` · ${row.brand}` : ''}
                    </p>
                </div>

                <dl className="space-y-0.5 border-t pt-1.5 sm:hidden">
                    <div className="flex flex-wrap items-baseline justify-between gap-x-1.5">
                        <dt className="text-muted-foreground text-2xs">
                            {t('catalog.channels.wholesale')}
                        </dt>
                        <dd>
                            <MoneyAmount
                                amount={row.wholesale_price}
                                className="text-sm font-semibold"
                            />
                        </dd>
                    </div>
                    <div className="flex items-baseline justify-between gap-x-1.5">
                        <dt className="text-muted-foreground text-2xs">
                            {t('catalog.products.columns.stock')}
                        </dt>
                        <dd className="text-xs font-semibold tabular-nums">
                            {row.stock_quantity}
                        </dd>
                    </div>
                </dl>

                <div className="flex flex-wrap items-center gap-1.5 max-sm:hidden">
                    <ProductStatusPill
                        status={row.status}
                        tone={row.status_tone}
                    />
                    {row.is_featured && (
                        <StatusPill
                            tone="info"
                            label={t('catalog.products.featured')}
                        />
                    )}
                </div>
                <div className="max-sm:hidden">
                    <StockState row={row} />
                </div>
                <div className="mt-auto flex items-center justify-between gap-2 pt-1 max-sm:gap-1">
                    <MoneyAmount
                        amount={row.wholesale_price}
                        className="max-sm:hidden"
                    />
                    <Button
                        asChild
                        size="sm"
                        className="min-w-0 flex-1 sm:hidden"
                    >
                        <Link href={edit(row.id)}>
                            {t('partner_products.actions.view')}
                        </Link>
                    </Button>
                    <RowLinks row={row} can={can} />
                </div>
            </div>
        </>
    );
}

/**
 * Trash for any status. Media and variations are managed inside the editor, so
 * the list no longer carries a shortcut or a count for either.
 */
function RowLinks({ row, can }: { row: ProductRow; can: CatalogAbilities }) {
    const { t } = useTranslation();
    const [trashOpen, setTrashOpen] = useState(false);

    return (
        <div className="flex flex-wrap items-center justify-end gap-1 empty:hidden">
            {can.delete && row.is_deletable && (
                <>
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setTrashOpen(true)}
                    >
                        <Trash2 className="size-4" aria-hidden="true" />
                        <span className="sr-only">
                            {t('common.actions.delete')}
                        </span>
                    </Button>
                    <TrashReasonDialog
                        open={trashOpen}
                        onOpenChange={setTrashOpen}
                        productName={row.name}
                        url={ProductController.destroy.url(row.id)}
                    />
                </>
            )}
        </div>
    );
}

/**
 * A product's status, always in words (§33.9).
 */
export function ProductStatusPill({
    status,
    tone,
    className,
}: {
    status: string;
    tone: StatusTone;
    className?: string;
}) {
    const { t } = useTranslation();

    return (
        <StatusPill
            tone={tone}
            label={t(`catalog.products.status.${status}`)}
            className={className}
        />
    );
}
