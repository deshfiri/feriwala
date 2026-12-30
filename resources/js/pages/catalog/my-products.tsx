import {
    History,
    ImageOff,
    PackagePlus,
    Search,
    PackageSend,
} from '@/components/icons';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import WholesaleCartController from '@/actions/App/Http/Controllers/Erp/WholesaleCartController';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import QuantityStepper from '@/components/forms/quantity-stepper';
import SendToMeDialog, {
    type SendOptions,
} from '@/components/my-products/send-to-me-dialog';
import StorefrontRow from '@/components/my-products/storefront-row';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index as catalogIndex, show as productShow } from '@/routes/catalog';
import { history as historyRoute } from '@/routes/catalog/mine';
import type { Column, Paginator, PartnerOwnership } from '@/types';
import productMovementsShape from '@/skeletons/product-movements.json';

type Figures = {
    bought: number;
    available: number;
    reserved: number;
    on_the_way: number;
    sold: number;
    back: number;
    sent_to_you: number;
};

type Unit = Figures & {
    bpc: string;
    variant: string | null;
    variant_sku: string | null;
    price_paid: Money | null;
};

export type MyProductCard = {
    id: string;
    slug: string;
    name: string;
    bpc: string;
    image: { url: string; alt: string | null } | null;
    min_order_quantity: number;
    price_paid: Money | null;
    units: Unit[];
    totals: Figures;
    can_sell: boolean;
    can_buy_more: boolean;
    storefronts: PartnerOwnership['storefronts'];
};

type HistoryRow = {
    at: string;
    event: string;
    quantity: number;
    variant: string | null;
    reference: string | null;
    unit_price: Money | null;
};

type Props = {
    products: Paginator<MyProductCard>;
    filters: { search: string; stock: StockFilter | null; sort: Sort };
    send: SendOptions;
};

type StockFilter = 'available' | 'reserved' | 'on_the_way' | 'back';
type Sort = 'recent' | 'name' | 'available';

const STOCK_FILTERS: StockFilter[] = [
    'available',
    'reserved',
    'on_the_way',
    'back',
];
const SORTS: Sort[] = ['recent', 'name', 'available'];

const FIGURES: (keyof Figures)[] = [
    'bought',
    'available',
    'reserved',
    'on_the_way',
    'sold',
];

/**
 * My Products: the Partner's own stock, kept at Banij Warehouse (D34, amended
 * 2026-12-14). Every figure is the server's; no warehouse is ever named.
 */
export default function MyProducts({ products, filters, send }: Props) {
    const { t } = useTranslation();
    const { setFilter, clearAll } = useTableQuery({
        only: ['products', 'filters'],
    });
    const filtered = filters.search !== '' || filters.stock !== null;

    // The table is never shown: every product is a card of its own.
    const columns: Column<MyProductCard>[] = [
        {
            key: 'name',
            header: t('partner_products.my_products.title'),
            alwaysVisible: true,
            cell: (product) => product.name,
        },
    ];

    return (
        <>
            <Head title={t('partner_products.my_products.title')} />

            <PageContainer>
                <PageHeader
                    title={t('partner_products.my_products.title')}
                    description={t('partner_products.my_products.description')}
                />
                <RestrictionNotices features={['my_products']} />

                <DataTable
                    columns={columns}
                    paginator={products}
                    rowKey={(product) => product.id}
                    caption={t('partner_products.my_products.title')}
                    searchPlaceholder={t('common.search.products')}
                    searchHelp={t('partner_products.my_products.search')}
                    onlyReload={['products', 'filters']}
                    tilesOnly
                    tileGridClassName="grid-cols-1 gap-4"
                    renderTile={(product) => (
                        <ProductCard product={product} send={send} />
                    )}
                    activeFilters={
                        (filters.stock !== null ? 1 : 0) +
                        (filters.sort !== 'recent' ? 1 : 0)
                    }
                    filters={
                        <>
                            <NativeSelect
                                size="sm"
                                aria-label={t(
                                    'partner_products.my_products.stock',
                                )}
                                value={filters.stock ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'stock',
                                        event.target.value || undefined,
                                    )
                                }
                                className="sm:w-44"
                            >
                                <option value="">
                                    {t(
                                        'partner_products.my_products.all_stock',
                                    )}
                                </option>
                                {STOCK_FILTERS.map((stock) => (
                                    <option key={stock} value={stock}>
                                        {t(
                                            `partner_products.my_products.figures.${stock}`,
                                        )}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                size="sm"
                                aria-label={t(
                                    'partner_products.my_products.sort',
                                )}
                                value={filters.sort}
                                onChange={(event) =>
                                    setFilter(
                                        'sort',
                                        event.target.value === 'recent'
                                            ? undefined
                                            : event.target.value,
                                    )
                                }
                                className="sm:w-44"
                            >
                                {SORTS.map((sort) => (
                                    <option key={sort} value={sort}>
                                        {t(
                                            `partner_products.my_products.sorts.${sort}`,
                                        )}
                                    </option>
                                ))}
                            </NativeSelect>
                        </>
                    }
                    emptyState={
                        filtered ? (
                            <EmptyState
                                icon={Search}
                                title={
                                    filters.search !== ''
                                        ? t(
                                              'partner_products.my_products.no_matches',
                                              { search: filters.search },
                                          )
                                        : t(
                                              'partner_products.my_products.no_matches_filters',
                                          )
                                }
                                description={t(
                                    filters.search !== ''
                                        ? 'partner_products.my_products.no_matches_help'
                                        : 'partner_products.my_products.no_matches_filters_help',
                                )}
                                action={
                                    <Button
                                        variant="outline"
                                        onClick={clearAll}
                                    >
                                        {t(
                                            filters.search !== ''
                                                ? 'partner_products.my_products.clear_search'
                                                : 'partner_products.my_products.clear_filters',
                                        )}
                                    </Button>
                                }
                            />
                        ) : (
                            <EmptyState
                                title={t(
                                    'partner_products.my_products.empty_title',
                                )}
                                description={t(
                                    'partner_products.my_products.empty_help',
                                )}
                                action={
                                    <Button asChild variant="outline">
                                        <Link href={catalogIndex()}>
                                            {t(
                                                'partner_products.my_products.browse',
                                            )}
                                        </Link>
                                    </Button>
                                }
                            />
                        )
                    }
                />
            </PageContainer>
        </>
    );
}

function ProductCard({
    product,
    send,
}: {
    product: MyProductCard;
    send: SendOptions;
}) {
    const { t } = useTranslation();
    const [buying, setBuying] = useState(false);
    const [sending, setSending] = useState(false);
    const [viewing, setViewing] = useState(false);
    const variations = product.units.filter((unit) => unit.variant !== null);

    return (
        // The list's tile is the card's frame.
        <div className="flex flex-col" data-test="my-product">
            {/* On a phone the photo sits beside the name and the buttons
                share a row under both; from `sm`, one row as before. */}
            <div className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-4 p-4 sm:flex sm:flex-row sm:items-start sm:gap-4 sm:p-5">
                <div className="bg-muted flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-lg sm:size-20">
                    {product.image ? (
                        <img
                            src={product.image.url}
                            alt={product.image.alt ?? product.name}
                            className="size-full object-cover"
                        />
                    ) : (
                        <ImageOff
                            className="text-muted-foreground size-6"
                            aria-hidden="true"
                        />
                    )}
                </div>

                <div className="min-w-0 flex-1 space-y-1">
                    <p className="leading-6 font-semibold break-words">
                        {product.can_sell || product.can_buy_more ? (
                            <Link
                                href={productShow(product.slug)}
                                className="underline-offset-4 hover:underline"
                            >
                                {product.name}
                            </Link>
                        ) : (
                            product.name
                        )}
                    </p>
                    <p className="text-muted-foreground font-mono text-xs">
                        {t('partner_products.my_products.bpc', {
                            code: product.bpc,
                        })}
                    </p>
                    <p className="text-muted-foreground text-sm">
                        {product.price_paid
                            ? t('partner_products.my_products.price_paid', {
                                  amount: product.price_paid.formatted,
                              })
                            : t('partner_products.my_products.price_unknown')}
                    </p>
                </div>

                <div className="flex shrink-0 flex-wrap gap-2 max-sm:col-span-2 max-sm:*:flex-auto">
                    {product.totals.available > 0 && (
                        <Button
                            variant="outline"
                            onClick={() => setSending(true)}
                            data-test="send-to-me"
                        >
                            <PackageSend
                                aria-hidden="true"
                                className="max-sm:hidden"
                            />
                            {t('partner_products.my_products.send.open')}
                        </Button>
                    )}
                    {product.can_buy_more && (
                        <Button
                            variant="outline"
                            onClick={() => setBuying(true)}
                            data-test="buy-more"
                        >
                            <PackagePlus
                                aria-hidden="true"
                                className="max-sm:hidden"
                            />
                            {t('partner_products.my_products.buy_more')}
                        </Button>
                    )}
                    <Button
                        variant="outline"
                        onClick={() => setViewing(true)}
                        data-test="history"
                    >
                        <History aria-hidden="true" className="max-sm:hidden" />
                        {t('partner_products.my_products.history')}
                    </Button>
                </div>
            </div>

            <FiguresRow figures={product.totals} />

            {variations.length > 0 && <VariationsTable units={variations} />}

            <div className="border-t px-4 py-4 sm:px-5">
                <p className="text-sm font-medium">
                    {t('partner_products.my_products.sell')}
                </p>
                {product.can_sell && product.storefronts.length > 0 && (
                    <p className="text-muted-foreground mt-0.5 mb-3 text-xs">
                        {t('partner_products.my_products.sell_help')}
                    </p>
                )}
                {!product.can_sell ? (
                    <p className="text-muted-foreground mt-1 text-sm">
                        {t('partner_products.my_products.not_on_offer')}
                    </p>
                ) : product.storefronts.length === 0 ? (
                    <p className="text-muted-foreground mt-1 text-sm">
                        {t('partner_products.my_products.no_websites')}
                    </p>
                ) : (
                    <ul className="grid gap-2 lg:grid-cols-2">
                        {product.storefronts.map((shop) => (
                            <StorefrontRow
                                key={shop.id}
                                shop={shop}
                                slug={product.slug}
                            />
                        ))}
                    </ul>
                )}
            </div>

            {sending && (
                <SendToMeDialog
                    product={product}
                    send={send}
                    onClose={() => setSending(false)}
                />
            )}
            {buying && (
                <BuyMoreDialog
                    product={product}
                    onClose={() => setBuying(false)}
                />
            )}
            {viewing && (
                <HistoryDialog
                    product={product}
                    onClose={() => setViewing(false)}
                />
            )}
        </div>
    );
}

function FiguresRow({ figures }: { figures: Figures }) {
    const { t } = useTranslation();
    const shown: (keyof Figures)[] = [
        ...FIGURES,
        ...(figures.sent_to_you > 0 ? (['sent_to_you'] as const) : []),
        ...(figures.back > 0 ? (['back'] as const) : []),
    ];

    return (
        <dl
            // Three across on a phone and a tablet, so no figure is left on a
            // row of its own; side by side, sharing the width, on a computer.
            // The last row's foot line lies over the next section's own.
            className="-mb-px grid grid-cols-3 border-t lg:mb-0 lg:flex"
            data-test="my-product-figures"
        >
            {/* One row of equal columns on a wide screen, however many
                figures there are, so no empty box is left at the end. */}
            {shown.map((figure) => (
                <div
                    key={figure}
                    className="border-b px-4 py-3 sm:border-r sm:px-5 lg:flex-1 lg:border-b-0 lg:last:border-r-0"
                >
                    <dt className="text-muted-foreground text-xs">
                        {t(`partner_products.my_products.figures.${figure}`)}
                    </dt>
                    <dd
                        className="text-lg font-semibold tabular-nums"
                        data-test={`figure-${figure}`}
                    >
                        {figures[figure]}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/** The same figures for each variation, one row each, as the server counted them. */
function VariationsTable({ units }: { units: Unit[] }) {
    const { t } = useTranslation();
    const shown: (keyof Figures)[] = [
        'available',
        'reserved',
        'on_the_way',
        'sold',
        'bought',
    ];

    return (
        <div
            className="border-t px-4 py-4 sm:px-5"
            data-test="my-product-variations"
        >
            <p className="mb-2 text-sm font-medium">
                {t('partner_products.my_products.variations')}
            </p>
            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full text-sm">
                    <thead className="bg-muted/40">
                        <tr>
                            <th
                                scope="col"
                                className="text-muted-foreground px-3 py-2 text-left text-xs font-medium"
                            >
                                {t('partner_products.my_products.variation')}
                            </th>
                            {shown.map((figure) => (
                                <th
                                    key={figure}
                                    scope="col"
                                    className="text-muted-foreground px-3 py-2 text-right text-xs font-medium whitespace-nowrap"
                                >
                                    {t(
                                        `partner_products.my_products.figures.${figure}`,
                                    )}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-border divide-y">
                        {units.map((unit) => (
                            <tr key={unit.bpc}>
                                <th
                                    scope="row"
                                    className="px-3 py-2 text-left font-normal"
                                >
                                    <span className="block font-medium">
                                        {unit.variant}
                                    </span>
                                    <span className="text-muted-foreground font-mono text-xs">
                                        {unit.bpc}
                                    </span>
                                </th>
                                {shown.map((figure) => (
                                    <td
                                        key={figure}
                                        className="px-3 py-2 text-right tabular-nums"
                                    >
                                        {unit[figure]}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

/**
 * Buy more: the quantity goes into the wholesale cart, kept at Banij Warehouse,
 * and the Partner carries on to checkout, where every figure is priced again.
 */
function BuyMoreDialog({
    product,
    onClose,
}: {
    product: MyProductCard;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const variations = product.units.filter((unit) => unit.variant_sku);
    const [variant, setVariant] = useState(variations[0]?.variant_sku ?? '');
    const [quantity, setQuantity] = useState(
        String(product.min_order_quantity),
    );
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const submit = () => {
        router.post(
            WholesaleCartController.store.url(),
            {
                product: product.slug,
                variant: variant === '' ? null : variant,
                quantity,
                destination: 'warehouse',
                order_now: true,
            },
            {
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) =>
                    setError(
                        errors.quantity ??
                            errors.variant ??
                            errors.product ??
                            null,
                    ),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !busy && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('partner_products.my_products.buy_more_title', {
                            name: product.name,
                        })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('partner_products.my_products.buy_more_help')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    {variations.length > 0 && (
                        <div className="grid gap-2">
                            <label
                                htmlFor="buy-more-variant"
                                className="text-sm font-medium"
                            >
                                {t('partner_products.my_products.variation')}
                            </label>
                            <NativeSelect
                                id="buy-more-variant"
                                value={variant}
                                onChange={(event) =>
                                    setVariant(event.target.value)
                                }
                            >
                                {variations.map((unit) => (
                                    <option
                                        key={unit.bpc}
                                        value={unit.variant_sku ?? ''}
                                    >
                                        {unit.variant}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                    )}
                    <div className="grid gap-2">
                        <span className="text-sm font-medium">
                            {t('partner_products.my_products.quantity')}
                        </span>
                        <QuantityStepper
                            name="quantity"
                            min={product.min_order_quantity}
                            max={1000000}
                            label={t('partner_products.my_products.quantity')}
                            value={quantity}
                            onValueChange={setQuantity}
                        />
                        {product.min_order_quantity > 1 && (
                            <p className="text-muted-foreground text-xs">
                                {t('partner_products.my_products.minimum', {
                                    count: product.min_order_quantity,
                                })}
                            </p>
                        )}
                    </div>
                    {error && (
                        <p className="text-danger text-sm" role="alert">
                            {error}
                        </p>
                    )}
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={onClose} disabled={busy}>
                        {t('common.actions.cancel')}
                    </Button>
                    <Button
                        onClick={submit}
                        disabled={busy || quantity === ''}
                        data-test="buy-more-continue"
                    >
                        {busy && <Spinner />}
                        {t('partner_products.my_products.continue')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** One product's movements, newest first, a page at a time. */
function HistoryDialog({
    product,
    onClose,
}: {
    product: MyProductCard;
    onClose: () => void;
}) {
    const { t, locale } = useTranslation();
    const [rows, setRows] = useState<HistoryRow[]>([]);
    const [page, setPage] = useState(1);
    const [last, setLast] = useState(1);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const controller = new AbortController();

        const load = async () => {
            setLoading(true);
            setFailed(false);

            try {
                const response = await fetch(
                    historyRoute.url(
                        { product: product.slug },
                        { query: { page } },
                    ),
                    {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        credentials: 'same-origin',
                        signal: controller.signal,
                    },
                );

                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                const body = (await response.json()) as {
                    data: HistoryRow[];
                    last_page: number;
                };

                setRows((before) =>
                    page === 1 ? body.data : [...before, ...body.data],
                );
                setLast(body.last_page);
            } catch {
                if (!controller.signal.aborted) {
                    setFailed(true);
                }
            } finally {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            }
        };

        void load();

        return () => controller.abort();
    }, [product.slug, page]);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="flex max-h-[85vh] flex-col sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {t('partner_products.my_products.history_title', {
                            name: product.name,
                        })}
                    </DialogTitle>
                </DialogHeader>

                <div className="min-h-0 flex-1 overflow-y-auto">
                    {failed ? (
                        <p className="text-danger text-sm" role="alert">
                            {t('partner_products.my_products.history_failed')}
                        </p>
                    ) : !loading && rows.length === 0 ? (
                        <p className="text-muted-foreground text-sm">
                            {t('partner_products.my_products.history_empty')}
                        </p>
                    ) : (
                        <FetchedSection
                            as="ul"
                            name="product-movements"
                            shape={productMovementsShape as Shape}
                            content={rows.length > 0 ? rows : null}
                            className="divide-border divide-y"
                            data-test="history-rows"
                        >
                            {rows.map((row, index) => (
                                <li
                                    key={`${row.at}-${index}`}
                                    className="flex items-start justify-between gap-4 py-2.5 text-sm"
                                >
                                    <span className="min-w-0">
                                        <span className="block font-medium">
                                            {t(
                                                `partner_products.my_products.events.${row.event}`,
                                            )}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {new Date(row.at).toLocaleString(
                                                locale,
                                            )}
                                            {row.variant
                                                ? ` · ${row.variant}`
                                                : ''}
                                            {row.reference
                                                ? ` · ${t('partner_products.my_products.for_order', { reference: row.reference })}`
                                                : ''}
                                        </span>
                                        {row.unit_price && (
                                            <span className="text-muted-foreground block text-xs">
                                                {t(
                                                    'partner_products.my_products.each',
                                                    {
                                                        amount: row.unit_price
                                                            .formatted,
                                                    },
                                                )}
                                            </span>
                                        )}
                                    </span>
                                    <span className="shrink-0 font-semibold tabular-nums">
                                        {row.quantity}
                                    </span>
                                </li>
                            ))}
                        </FetchedSection>
                    )}
                    {loading && rows.length > 0 && (
                        <p className="flex justify-center py-3">
                            <Spinner />
                        </p>
                    )}
                </div>

                {!failed && page < last && (
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setPage((now) => now + 1)}
                            disabled={loading}
                        >
                            {t('partner_products.my_products.load_more')}
                        </Button>
                    </DialogFooter>
                )}
            </DialogContent>
        </Dialog>
    );
}
