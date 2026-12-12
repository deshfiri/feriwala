import { Head, Link, router } from '@inertiajs/react';
import { ImageOff, Package, Search } from 'lucide-react';
import { useId, useState } from 'react';
import TablePagination from '@/components/data-table/table-pagination';
import MoneyField from '@/components/forms/money-field';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import PermissionDeniedState from '@/components/states/permission-denied-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useConfirm } from '@/hooks/use-confirm';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Money } from '@/lib/money';
import { show as productShow } from '@/routes/catalog';
import { show as wholesaleShow } from '@/routes/catalog/wholesale';
import { update as setOnStorefront } from '@/routes/catalog/mine/websites';
import type {
    Paginator,
    PartnerOwnership,
    PartnerProductCard,
    SelectOption,
} from '@/types';

type Props = {
    facility_allowed: boolean;
    products: Paginator<PartnerProductCard>;
    filters: {
        search: string;
        category: string | null;
        brand: string | null;
        stock?: 'in_stock' | 'out_of_stock' | null;
        price_min?: string | null;
        price_max?: string | null;
        scope?: 'all' | 'mine';
    };
    can: { wholesale: boolean; filter_wholesale: boolean };
    options: { categories: SelectOption[]; brands: SelectOption[] };
};

const fieldClass =
    'border-input bg-background focus-visible:ring-ring h-9 w-full rounded-md border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none';

/**
 * The Partner's one Products workspace.
 *
 * Every product the account may use appears once, saying whether it can be
 * bought wholesale, sold through Partner Selling, or both. Eligibility, prices,
 * tiers and stock are the server's own answers; nothing here works out a price
 * or decides who may see a product.
 */
export default function PartnerProducts({
    facility_allowed,
    products,
    filters,
    can,
    options,
}: Props) {
    const { t } = useTranslation();
    const { search, setSearch, setFilter, goToPage } = useTableQuery({
        only: ['products', 'filters'],
    });
    const [priceMin, setPriceMin] = useState(filters.price_min ?? '');
    const [priceMax, setPriceMax] = useState(filters.price_max ?? '');

    const filtered =
        filters.search !== '' ||
        filters.category !== null ||
        filters.brand !== null ||
        Boolean(filters.stock) ||
        Boolean(filters.price_min) ||
        Boolean(filters.price_max);

    const applyPrice = (key: 'price_min' | 'price_max', value: string) =>
        setFilter(key, value.trim() === '' ? undefined : value.trim());

    if (!facility_allowed) {
        return (
            <>
                <Head title={t('partner_products.title')} />
                <PageContainer>
                    <PermissionDeniedState
                        title={t('partner_products.not_included_title')}
                        description={t('partner_products.not_included')}
                    />
                </PageContainer>
            </>
        );
    }

    const pageTitle =
        filters.scope === 'mine'
            ? t('partner_products.tabs.mine')
            : t('partner_products.title');

    return (
        <>
            <Head title={pageTitle} />

            <PageContainer>
                {/* All products and My Products are separate pages, each in the main menu. */}
                <PageHeader
                    title={pageTitle}
                    description={t('partner_products.description')}
                />

                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                    <div className="relative sm:col-span-2 xl:col-span-2">
                        <Search
                            className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2"
                            aria-hidden="true"
                        />
                        <Input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={t('catalog.browse.search')}
                            aria-label={t('catalog.browse.search')}
                            className="pl-8"
                        />
                    </div>

                    <select
                        aria-label={t('catalog.browse.category')}
                        value={filters.category ?? ''}
                        onChange={(event) =>
                            setFilter(
                                'category',
                                event.target.value || undefined,
                            )
                        }
                        className={fieldClass}
                    >
                        <option value="">
                            {t('catalog.browse.all_categories')}
                        </option>
                        {options.categories.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>

                    <select
                        aria-label={t('catalog.browse.brand')}
                        value={filters.brand ?? ''}
                        onChange={(event) =>
                            setFilter('brand', event.target.value || undefined)
                        }
                        className={fieldClass}
                    >
                        <option value="">
                            {t('catalog.browse.all_brands')}
                        </option>
                        {options.brands.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>

                    {can.filter_wholesale && (
                        <>
                            <select
                                aria-label={t('catalog.browse.stock')}
                                value={filters.stock ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'stock',
                                        event.target.value || undefined,
                                    )
                                }
                                className={fieldClass}
                            >
                                <option value="">
                                    {t('catalog.browse.all_stock')}
                                </option>
                                <option value="in_stock">
                                    {t('catalog.browse.in_stock')}
                                </option>
                                <option value="out_of_stock">
                                    {t('catalog.browse.out_of_stock')}
                                </option>
                            </select>

                            <div className="grid grid-cols-2 gap-2">
                                <input
                                    type="text"
                                    inputMode="decimal"
                                    value={priceMin}
                                    onChange={(event) =>
                                        setPriceMin(event.target.value)
                                    }
                                    onBlur={() =>
                                        applyPrice('price_min', priceMin)
                                    }
                                    onKeyDown={(event) =>
                                        event.key === 'Enter' &&
                                        applyPrice('price_min', priceMin)
                                    }
                                    placeholder={t('catalog.browse.price_min')}
                                    aria-label={t('catalog.browse.price_min')}
                                    className={fieldClass}
                                />
                                <input
                                    type="text"
                                    inputMode="decimal"
                                    value={priceMax}
                                    onChange={(event) =>
                                        setPriceMax(event.target.value)
                                    }
                                    onBlur={() =>
                                        applyPrice('price_max', priceMax)
                                    }
                                    onKeyDown={(event) =>
                                        event.key === 'Enter' &&
                                        applyPrice('price_max', priceMax)
                                    }
                                    placeholder={t('catalog.browse.price_max')}
                                    aria-label={t('catalog.browse.price_max')}
                                    className={fieldClass}
                                />
                            </div>
                        </>
                    )}
                </div>

                {products.data.length === 0 ? (
                    <EmptyState
                        icon={Package}
                        title={t(
                            filtered
                                ? 'catalog.browse.no_matches'
                                : filters.scope === 'mine'
                                  ? 'partner_products.mine_empty_title'
                                  : 'catalog.browse.empty',
                        )}
                        description={t(
                            filtered
                                ? 'catalog.browse.no_matches_help'
                                : filters.scope === 'mine'
                                  ? 'partner_products.mine_empty_help'
                                  : 'catalog.browse.empty_help',
                        )}
                    />
                ) : (
                    <div className="space-y-4">
                        <ul
                            className={
                                filters.scope === 'mine'
                                    ? 'grid gap-3'
                                    : 'grid grid-cols-2 gap-4 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5'
                            }
                            data-test="partner-products"
                        >
                            {products.data.map((product) => (
                                <li key={product.slug} className="flex">
                                    {filters.scope === 'mine' &&
                                    product.ownership ? (
                                        <MyProductRow
                                            product={product}
                                            ownership={product.ownership}
                                        />
                                    ) : (
                                        <ProductTile
                                            product={product}
                                            scope={filters.scope ?? 'all'}
                                        />
                                    )}
                                </li>
                            ))}
                        </ul>
                        <TablePagination
                            paginator={products}
                            onPageChange={goToPage}
                        />
                    </div>
                )}
            </PageContainer>
        </>
    );
}

/**
 * One storefront of a product the account bought: whether it is on sale there,
 * the price the Partner charges, and the range the administrator allows.
 *
 * The suggested price fills the field to begin with. The range is shown so it
 * can be read, never enforced here — the server checks every price against the
 * current minimum and maximum and says no, and its answer is shown as it is.
 */
function StorefrontRow({
    shop,
    slug,
}: {
    shop: PartnerOwnership['storefronts'][number];
    slug: string;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const live = shop.state === 'published';
    const terms = shop.terms;
    const saved = shop.price?.amount ?? terms?.suggested?.amount ?? '';
    const [price, setPrice] = useState(saved);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const priceId = useId();
    const canSetPrice = terms?.allows_user_pricing ?? true;
    const priceEdited = canSetPrice && live && price.trim() !== saved;

    const send = (published: boolean) => {
        setBusy(true);
        setError(null);

        router.put(
            setOnStorefront({ product: slug, website: shop.id }).url,
            published && canSetPrice ? { published, price } : { published },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(errors.website ?? errors.price ?? null),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <li className="space-y-2" data-test="ownership-storefront">
            <div className="flex items-center justify-between gap-2">
                <span className="min-w-0 space-y-0.5">
                    <span className="block truncate text-sm">{shop.name}</span>
                    <StatusPill
                        tone={
                            live
                                ? 'success'
                                : shop.state === 'selected'
                                  ? 'warning'
                                  : 'neutral'
                        }
                        label={t(
                            `partner_products.ownership.state.${shop.state}`,
                        )}
                    />
                </span>
                <Button
                    size="sm"
                    variant={live ? 'outline' : 'default'}
                    disabled={busy}
                    onClick={async () => {
                        if (
                            live &&
                            !(await confirm({
                                confirmLabel: t(
                                    'partner_products.ownership.unpublish',
                                ),
                            }))
                        ) {
                            return;
                        }

                        send(!live);
                    }}
                >
                    {t(
                        live
                            ? 'partner_products.ownership.unpublish'
                            : 'partner_products.ownership.publish',
                    )}
                </Button>
            </div>

            {canSetPrice ? (
                <div className="space-y-1">
                    <label
                        htmlFor={priceId}
                        className="text-muted-foreground text-xs font-medium"
                    >
                        {t('partner_products.ownership.your_price')}
                    </label>
                    <div className="flex items-center gap-2">
                        <div className="min-w-0 flex-1">
                            <MoneyField
                                id={priceId}
                                name="price"
                                value={price}
                                onChange={setPrice}
                                aria-describedby={`${priceId}-range`}
                                aria-invalid={error ? true : undefined}
                            />
                        </div>
                        {priceEdited && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => send(true)}
                            >
                                {t('partner_products.ownership.save_price')}
                            </Button>
                        )}
                    </div>
                    <p
                        id={`${priceId}-range`}
                        className="text-muted-foreground text-xs tabular-nums"
                    >
                        {terms?.minimum || terms?.maximum
                            ? t('partner_products.ownership.range', {
                                  min: terms?.minimum?.formatted ?? '—',
                                  max: terms?.maximum?.formatted ?? '—',
                              })
                            : t('partner_products.ownership.no_range')}
                        {terms?.suggested
                            ? ` · ${t('partner_products.ownership.suggested', {
                                  amount: terms.suggested.formatted,
                              })}`
                            : ''}
                    </p>
                </div>
            ) : (
                <p className="text-muted-foreground text-xs">
                    {t('partner_products.ownership.price_fixed')}
                </p>
            )}

            {error && (
                <p role="alert" className="text-danger text-xs font-medium">
                    {error}
                </p>
            )}
        </li>
    );
}

/**
 * What the account owns of a product it bought, and which of its storefronts sell
 * it. The figures are the server's; the buttons only ask the server to publish or
 * unpublish on one storefront — buying never puts a product on sale by itself.
 */
function OwnershipPanel({
    ownership,
    slug,
}: {
    ownership: PartnerOwnership;
    slug: string;
}) {
    const { t } = useTranslation();
    const totals = ownership.totals;

    return (
        <div className="space-y-3 border-t pt-3" data-test="ownership-panel">
            <dl className="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                {(
                    [
                        ['purchased', totals.purchased],
                        ['available', totals.available],
                        ['reserved', totals.reserved],
                        ['sold', totals.sold],
                        ['unavailable', totals.unavailable],
                    ] as const
                ).map(([key, value]) => (
                    <div key={key} className="flex justify-between gap-2">
                        <dt className="text-muted-foreground">
                            {t(`partner_products.ownership.${key}`)}
                        </dt>
                        <dd
                            className="font-medium tabular-nums"
                            data-test={`ownership-${key}`}
                        >
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>

            {ownership.units.length > 1 && (
                <details className="text-xs">
                    <summary className="text-muted-foreground cursor-pointer select-none">
                        {t('partner_products.ownership.by_variation')}
                    </summary>
                    <table className="mt-2 w-full text-left">
                        <thead className="text-muted-foreground">
                            <tr>
                                <th className="pr-2 font-normal">BPC</th>
                                <th className="pr-2 text-right font-normal">
                                    {t('partner_products.ownership.available')}
                                </th>
                                <th className="text-right font-normal">
                                    {t('partner_products.ownership.purchased')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {ownership.units.map((unit) => (
                                <tr key={unit.sku}>
                                    <td className="pr-2">
                                        {unit.variant ?? unit.sku}
                                    </td>
                                    <td className="pr-2 text-right tabular-nums">
                                        {unit.available}
                                    </td>
                                    <td className="text-right tabular-nums">
                                        {unit.purchased}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </details>
            )}

            <div className="space-y-1.5">
                <p className="text-muted-foreground text-xs font-medium">
                    {t('partner_products.ownership.storefronts')}
                </p>
                {ownership.storefronts.length === 0 ? (
                    <p className="text-muted-foreground text-xs">
                        {t('partner_products.ownership.no_storefront')}
                    </p>
                ) : (
                    <ul className="space-y-1.5">
                        {ownership.storefronts.map((shop) => (
                            <StorefrontRow
                                key={shop.id}
                                shop={shop}
                                slug={slug}
                            />
                        ))}
                    </ul>
                )}
            </div>
        </div>
    );
}

/**
 * One product the account bought, as a row of My Products: what it is, how
 * many units are where, and which storefronts sell it — with buying it again
 * and its page one click away. On a phone the three parts stack.
 */
export function MyProductRow({
    product,
    ownership,
}: {
    product: PartnerProductCard;
    ownership: PartnerOwnership;
}) {
    const { t } = useTranslation();
    const totals = ownership.totals;
    const figures = [
        ['available', totals.available, 'text-success'],
        ['reserved', totals.reserved, ''],
        ['sold', totals.sold, ''],
        ['purchased', totals.purchased, ''],
    ] as const;

    return (
        <article
            className="bg-card grid w-full gap-4 rounded-xl border p-4 shadow-xs lg:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1.3fr)] lg:gap-6"
            data-test="my-product-row"
        >
            {/* What it is. */}
            <div className="flex min-w-0 gap-3">
                <Link
                    href={productShow(product.slug)}
                    className="bg-muted size-20 shrink-0 overflow-hidden rounded-lg border"
                    tabIndex={-1}
                    aria-hidden="true"
                >
                    {product.image ? (
                        <img
                            src={product.image.url}
                            alt=""
                            loading="lazy"
                            className="size-full object-cover"
                        />
                    ) : (
                        <span className="text-muted-foreground grid size-full place-items-center">
                            <ImageOff className="size-5" aria-hidden="true" />
                        </span>
                    )}
                </Link>
                <div className="flex min-w-0 flex-1 flex-col gap-2">
                    <div className="min-w-0">
                        <h3 className="line-clamp-2 text-sm leading-5 font-semibold">
                            <Link
                                href={productShow(product.slug)}
                                className="hover:underline"
                            >
                                {product.name}
                            </Link>
                        </h3>
                        <p className="text-muted-foreground truncate text-[11px]">
                            <span className="font-mono">{product.bpc}</span>
                            {' · '}
                            {product.category}
                        </p>
                    </div>
                    <div className="mt-auto flex flex-wrap gap-2">
                        {product.wholesale && (
                            <Button asChild size="sm">
                                <Link href={wholesaleShow(product.slug)}>
                                    {t('partner_products.actions.reorder')}
                                </Link>
                            </Button>
                        )}
                        <Button asChild size="sm" variant="outline">
                            <Link href={productShow(product.slug)}>
                                {t('partner_products.actions.view')}
                            </Link>
                        </Button>
                    </div>
                </div>
            </div>

            {/* How many units are where. */}
            <div className="space-y-2">
                <dl className="grid grid-cols-4 gap-2">
                    {figures.map(([key, value, tone]) => (
                        <div
                            key={key}
                            className="bg-surface-subtle rounded-lg px-2 py-2 text-center"
                        >
                            <dt className="text-muted-foreground truncate text-[11px]">
                                {t(`partner_products.ownership.${key}`)}
                            </dt>
                            <dd
                                className={cn(
                                    'text-base font-semibold tabular-nums',
                                    tone,
                                )}
                                data-test={`ownership-${key}`}
                            >
                                {value}
                            </dd>
                        </div>
                    ))}
                </dl>
                {totals.unavailable > 0 && (
                    <p className="text-muted-foreground text-xs">
                        {t('partner_products.ownership.unavailable')}:{' '}
                        <span className="tabular-nums">
                            {totals.unavailable}
                        </span>
                    </p>
                )}
                {ownership.units.length > 1 && (
                    <details className="text-xs">
                        <summary className="text-muted-foreground cursor-pointer select-none">
                            {t('partner_products.ownership.by_variation')}
                        </summary>
                        <ul className="mt-1.5 divide-y rounded-lg border">
                            {ownership.units.map((unit) => (
                                <li
                                    key={unit.sku}
                                    className="flex justify-between gap-2 px-2.5 py-1.5"
                                >
                                    <span className="truncate">
                                        {unit.variant ?? unit.sku}
                                    </span>
                                    <span className="tabular-nums">
                                        {unit.available} / {unit.purchased}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
            </div>

            {/* Where it is sold. */}
            <div className="min-w-0 space-y-2">
                <p className="text-muted-foreground text-xs font-medium">
                    {t('partner_products.ownership.storefronts')}
                </p>
                {ownership.storefronts.length === 0 ? (
                    <p className="text-muted-foreground text-xs">
                        {t('partner_products.ownership.no_storefront')}
                    </p>
                ) : (
                    <ul className="space-y-3">
                        {ownership.storefronts.map((shop) => (
                            <StorefrontRow
                                key={shop.id}
                                shop={shop}
                                slug={product.slug}
                            />
                        ))}
                    </ul>
                )}
            </div>
        </article>
    );
}

export function ProductTile({
    product,
    scope = 'all',
}: {
    product: PartnerProductCard;
    scope?: 'all' | 'mine';
}) {
    const { t } = useTranslation();
    // Bought already: buying it again is offered under My Products, not here.
    const wholesale = product.wholesale;
    const selling = product.partner_selling;

    const firstTier = wholesale?.tiers[0];

    return (
        <Card
            className="group/card hover:border-foreground/15 flex w-full flex-col gap-0 overflow-hidden py-0 transition-shadow hover:shadow-md"
            data-test="partner-product-card"
        >
            {/* The photo, square, with what the product is for on top of it. */}
            <Link
                href={productShow(product.slug)}
                className="bg-muted relative block aspect-square overflow-hidden"
                tabIndex={-1}
                aria-hidden="true"
            >
                {product.image ? (
                    <img
                        src={product.image.url}
                        alt=""
                        className="size-full object-cover transition-transform duration-300 group-hover/card:scale-[1.03]"
                        loading="lazy"
                    />
                ) : (
                    <span className="text-muted-foreground flex size-full flex-col items-center justify-center gap-1 text-xs">
                        <ImageOff className="size-6" aria-hidden="true" />
                        {t('catalog.browse.no_image')}
                    </span>
                )}
                <span className="absolute inset-x-2 top-2 flex flex-wrap items-start justify-between gap-1">
                    <span className="flex flex-wrap gap-1">
                        {product.modes.wholesale && (
                            <StatusPill
                                tone="info"
                                label={t('partner_products.modes.wholesale')}
                            />
                        )}
                        {product.modes.partner_selling && (
                            <StatusPill
                                tone="success"
                                label={t(
                                    'partner_products.modes.partner_selling',
                                )}
                            />
                        )}
                    </span>
                    {wholesale && (
                        <StatusPill
                            tone={wholesale.in_stock ? 'success' : 'warning'}
                            label={t(
                                wholesale.in_stock
                                    ? 'catalog.browse.in_stock'
                                    : 'catalog.browse.out_of_stock',
                            )}
                        />
                    )}
                </span>
            </Link>

            <div className="flex flex-1 flex-col gap-2.5 p-3">
                <div className="min-w-0 space-y-0.5">
                    <p className="text-muted-foreground truncate text-[11px]">
                        <span className="font-mono">{product.bpc}</span>
                        {' · '}
                        {product.category}
                        {product.brand ? ` · ${product.brand}` : ''}
                    </p>
                    <h3 className="line-clamp-2 min-h-[2.5rem] text-sm leading-5 font-semibold">
                        <Link
                            href={productShow(product.slug)}
                            className="focus-visible:ring-ring rounded-sm hover:underline focus-visible:ring-2 focus-visible:outline-none"
                        >
                            {product.name}
                        </Link>
                    </h3>
                </div>

                <dl className="bg-surface-subtle space-y-1 rounded-lg px-2.5 py-2 text-[13px]">
                    {wholesale && (
                        <PriceRow
                            label={t('partner_products.price.wholesale')}
                            amount={wholesale.price}
                        />
                    )}
                    {selling && (
                        <PriceRow
                            label={t('partner_products.price.suggested')}
                            amount={selling.suggested_selling_price}
                        />
                    )}
                </dl>

                <div className="text-muted-foreground flex min-w-0 items-center gap-2 overflow-hidden text-[11px] whitespace-nowrap">
                    {wholesale && (
                        <span>
                            {t('partner_products.details.min_order')}:{' '}
                            {t('partner_products.details.units', {
                                count: wholesale.min_order_quantity,
                            })}
                        </span>
                    )}
                    {product.variant_count > 0 && (
                        <span>
                            {t('partner_products.details.variations')}:{' '}
                            {product.variant_count}
                        </span>
                    )}
                    {firstTier && (
                        <span className="bg-brand-subtle text-brand rounded-full px-2 py-0.5 font-medium">
                            {t('partner_products.details.tier', {
                                count: firstTier.min_quantity,
                                amount: firstTier.unit_price.formatted,
                            })}
                        </span>
                    )}
                </div>

                {scope === 'mine' && product.ownership && (
                    <OwnershipPanel
                        ownership={product.ownership}
                        slug={product.slug}
                    />
                )}

                {/* Ordering, buying again and putting it on a website happen on the product's page. */}
                <div className="mt-auto pt-1">
                    <Button asChild size="sm" className="w-full">
                        <Link href={productShow(product.slug)}>
                            {t('partner_products.actions.view')}
                        </Link>
                    </Button>
                </div>
            </div>
        </Card>
    );
}

function PriceRow({ label, amount }: { label: string; amount: Money | null }) {
    return (
        <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
            <dt className="text-muted-foreground text-xs">{label}</dt>
            <dd>
                {amount ? (
                    <MoneyAmount amount={amount} className="font-semibold" />
                ) : (
                    <span className="text-muted-foreground text-xs">—</span>
                )}
            </dd>
        </div>
    );
}
