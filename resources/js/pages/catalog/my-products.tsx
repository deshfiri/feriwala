import { Head, Link, router } from '@inertiajs/react';
import { History, ImageOff, PackagePlus, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import WholesaleCartController from '@/actions/App/Http/Controllers/Erp/WholesaleCartController';
import TablePagination from '@/components/data-table/table-pagination';
import NativeSelect from '@/components/forms/native-select';
import QuantityStepper from '@/components/forms/quantity-stepper';
import StorefrontRow from '@/components/my-products/storefront-row';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index as catalogIndex } from '@/routes/catalog';
import { history as historyRoute } from '@/routes/catalog/mine';
import type { Paginator, PartnerOwnership } from '@/types';

type Figures = {
    bought: number;
    available: number;
    reserved: number;
    on_the_way: number;
    sold: number;
    back: number;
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
    filters: { search: string };
};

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
export default function MyProducts({ products, filters }: Props) {
    const { t } = useTranslation();
    const { search, setSearch, goToPage } = useTableQuery({
        only: ['products', 'filters'],
    });

    return (
        <>
            <Head title={t('partner_products.my_products.title')} />

            <PageContainer>
                <PageHeader
                    title={t('partner_products.my_products.title')}
                    description={t('partner_products.my_products.description')}
                />

                <div className="relative max-w-sm">
                    <Search
                        className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2"
                        aria-hidden="true"
                    />
                    <Input
                        type="search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder={t('partner_products.my_products.search')}
                        aria-label={t('partner_products.my_products.search')}
                        className="pl-8"
                    />
                </div>

                {products.data.length === 0 ? (
                    <EmptyState
                        title={t('partner_products.my_products.empty_title')}
                        description={
                            filters.search === ''
                                ? t('partner_products.my_products.empty_help')
                                : undefined
                        }
                        action={
                            <Button asChild variant="outline">
                                <Link href={catalogIndex()}>
                                    {t('partner_products.my_products.browse')}
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <div className="space-y-4" data-test="my-products">
                        {products.data.map((product) => (
                            <ProductCard key={product.id} product={product} />
                        ))}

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

function ProductCard({ product }: { product: MyProductCard }) {
    const { t } = useTranslation();
    const [buying, setBuying] = useState(false);
    const [viewing, setViewing] = useState(false);
    const variations = product.units.filter((unit) => unit.variant !== null);

    return (
        <Card className="gap-0 p-0" data-test="my-product">
            <div className="flex flex-col gap-4 p-5 sm:flex-row sm:items-start">
                <div className="bg-muted flex size-20 shrink-0 items-center justify-center overflow-hidden rounded-lg">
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
                        {product.name}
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

                <div className="flex shrink-0 flex-wrap gap-2">
                    {product.can_buy_more && (
                        <Button
                            variant="outline"
                            onClick={() => setBuying(true)}
                            data-test="buy-more"
                        >
                            <PackagePlus aria-hidden="true" />
                            {t('partner_products.my_products.buy_more')}
                        </Button>
                    )}
                    <Button
                        variant="outline"
                        onClick={() => setViewing(true)}
                        data-test="history"
                    >
                        <History aria-hidden="true" />
                        {t('partner_products.my_products.history')}
                    </Button>
                </div>
            </div>

            <FiguresRow figures={product.totals} />

            {variations.length > 0 && (
                <div className="border-t px-5 py-4">
                    <p className="mb-2 text-sm font-medium">
                        {t('partner_products.my_products.variations')}
                    </p>
                    <ul className="divide-border divide-y rounded-lg border">
                        {variations.map((unit) => (
                            <li
                                key={unit.bpc}
                                className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3 py-2 text-sm"
                            >
                                <span className="min-w-0">
                                    <span className="block font-medium">
                                        {unit.variant}
                                    </span>
                                    <span className="text-muted-foreground font-mono text-xs">
                                        {unit.bpc}
                                    </span>
                                </span>
                                <span className="text-muted-foreground text-xs tabular-nums">
                                    {FIGURES.map(
                                        (figure) =>
                                            `${t(`partner_products.my_products.figures.${figure}`)} ${unit[figure]}`,
                                    ).join(' · ')}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <div className="border-t px-5 py-4">
                <p className="mb-2 text-sm font-medium">
                    {t('partner_products.my_products.sell')}
                </p>
                {!product.can_sell ? (
                    <p className="text-muted-foreground text-sm">
                        {t('partner_products.my_products.not_on_offer')}
                    </p>
                ) : product.storefronts.length === 0 ? (
                    <p className="text-muted-foreground text-sm">
                        {t('partner_products.my_products.no_websites')}
                    </p>
                ) : (
                    <div className="space-y-2">
                        {product.storefronts.map((shop) => (
                            <StorefrontRow
                                key={shop.id}
                                shop={shop}
                                slug={product.slug}
                            />
                        ))}
                    </div>
                )}
            </div>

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
        </Card>
    );
}

function FiguresRow({ figures }: { figures: Figures }) {
    const { t } = useTranslation();
    const shown: (keyof Figures)[] =
        figures.back > 0 ? [...FIGURES, 'back'] : FIGURES;

    return (
        <dl
            className="grid grid-cols-2 border-t sm:grid-cols-3 lg:grid-cols-6"
            data-test="my-product-figures"
        >
            {shown.map((figure) => (
                <div
                    key={figure}
                    className="border-b px-5 py-3 last:border-b-0 sm:border-r lg:border-b-0"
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
    const { t } = useTranslation();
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
                        <ul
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
                                            {new Date(row.at).toLocaleString()}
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
                        </ul>
                    )}
                    {loading && (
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
