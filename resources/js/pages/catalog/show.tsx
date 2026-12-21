import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft, ImageOff, Paperclip, Play, Store } from 'lucide-react';
import { useRef, useState } from 'react';
import WholesaleCartController from '@/actions/App/Http/Controllers/Erp/WholesaleCartController';
import WebsiteProductController from '@/actions/App/Http/Controllers/Erp/WebsiteProductController';
import BackLink from '@/components/back-link';
import { RICH_TEXT } from '@/components/forms/rich-text-editor';
import PartnerCollection from '@/components/content-library/partner-collection';
import DetailList, { DetailItem } from '@/components/detail-list';
import NativeSelect from '@/components/forms/native-select';
import QuantityStepper from '@/components/forms/quantity-stepper';
import InputError from '@/components/input-error';
import MoneyAmount from '@/components/money-amount';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { index as productsIndex } from '@/routes/catalog';
import { show as wholesaleShow } from '@/routes/catalog/wholesale';
import { index as contentLibrary } from '@/routes/content-library';
import { show as cartShow } from '@/routes/wholesale/cart';
import { index as websiteProducts } from '@/routes/websites/products';
import type {
    BrowseDetail,
    ContentRow,
    PartnerProductCard,
    SalesChannelName,
} from '@/types';
import { ProductTile } from './products';

type Props = {
    channel: SalesChannelName | 'all';
    /** The ways this account can use the product; both for a unified page. */
    modes: { wholesale: boolean; partner_selling: boolean };
    product: BrowseDetail;
    /** Only the recommendations this account may itself open on this channel. */
    related: PartnerProductCard[];
    /**
     * The account's open storefronts, and whether each already sells this
     * (§15, P5-1). Empty on the wholesale screen and for an account with no
     * website.
     */
    websites?: {
        id: string;
        name: string;
        /** The shop's own logo; null without one. */
        logo?: string | null;
        selected: boolean;
    }[];
    /** Whether this account has bought the product. */
    purchased?: boolean;
    /** Whether it can go on a website: any catalogue product, for every account type. */
    can_publish?: boolean;
    /** The product's public identifier, for choosing it for a storefront. */
    product_id?: string;
    /** Updates published for this product, newest first (new feature). */
    content: ContentRow[];
    /** How much the Content Library has for this product. */
    library_count?: number;
    /** Whether stock can stop an order; when off, out-of-stock products can still be added. */
    stock_enforced?: boolean;
};

/**
 * One product, as a business account sees it on one channel (§13).
 *
 * The server only renders this when the account is eligible for the product on
 * this channel; anybody else gets a 404. Every figure is the server's own —
 * quantity pricing is resolved at each band's starting quantity before it
 * arrives, so a band the base price has since undercut shows what is charged.
 */
export default function CatalogueProduct({
    modes,
    product,
    related,
    websites = [],
    can_publish: canPublish = false,
    product_id: productId,
    content,
    library_count: libraryCount = 0,
    stock_enforced: stockEnforced = true,
}: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={product.name} />

            <PageContainer>
                <BackLink
                    href={productsIndex()}
                    className="text-muted-foreground hover:text-foreground inline-flex w-fit items-center gap-1.5 text-sm"
                >
                    <ArrowLeft className="size-4" aria-hidden="true" />
                    {t('partner_products.title')}
                </BackLink>

                {/*
                 * One column on a phone, two from `lg`. `grid-cols-1` and the
                 * `min-w-0` columns matter: an implicit `auto` column grows to
                 * a photo's own pixel width, which pushed the gallery past the
                 * page's edge.
                 *
                 * On a phone the photos come first, then what the product costs
                 * and how to order it, and the description last: it used to sit
                 * between the photos and "Add to cart", a long scroll away
                 * (owner, 2026-12-18). From `lg` the description is back under
                 * the photos, beside the rest.
                 */}
                <div className="grid grid-cols-1 items-start gap-4 sm:gap-6 lg:grid-cols-[minmax(0,11fr)_minmax(0,9fr)] lg:grid-rows-[auto_1fr] xl:gap-8">
                    <div className="min-w-0 lg:col-start-1 lg:row-start-1 lg:max-w-[44rem]">
                        <Gallery product={product} />
                    </div>

                    <div className="min-w-0 space-y-4 lg:col-start-2 lg:row-span-2 lg:row-start-1">
                        <Summary product={product} modes={modes} />

                        {modes.wholesale && (
                            <AddToCart
                                product={product}
                                stockEnforced={stockEnforced}
                            />
                        )}
                        {modes.partner_selling && (
                            <SellingGuidance product={product} />
                        )}

                        {modes.partner_selling && !canPublish && (
                            <Notice
                                tone="info"
                                title={t('catalog.websites.title')}
                                action={
                                    modes.wholesale ? (
                                        <Button size="sm" asChild>
                                            <Link
                                                href={wholesaleShow(
                                                    product.slug,
                                                )}
                                            >
                                                {t(
                                                    'partner_products.actions.order',
                                                )}
                                            </Link>
                                        </Button>
                                    ) : undefined
                                }
                            >
                                {t('catalog.websites.buy_first')}
                            </Notice>
                        )}

                        {modes.partner_selling &&
                            productId &&
                            websites.length > 0 && (
                                <WebsitesCard
                                    websites={websites}
                                    productId={productId}
                                />
                            )}

                        {product.variants.length > 0 && (
                            <Variations product={product} modes={modes} />
                        )}
                        <SectionCard
                            title={t('catalog.browse.specifications')}
                            className="min-w-0"
                        >
                            <DetailList columns={1}>
                                <DetailItem
                                    label={t('partner_products.details.bpc')}
                                >
                                    <span className="font-mono">
                                        {product.sku}
                                    </span>
                                </DetailItem>
                                <DetailItem
                                    label={t('catalog.browse.category')}
                                >
                                    {product.category}
                                </DetailItem>
                                {product.brand && (
                                    <DetailItem
                                        label={t('catalog.browse.brand')}
                                    >
                                        {product.brand}
                                    </DetailItem>
                                )}
                                {modes.wholesale && (
                                    <DetailItem
                                        label={t(
                                            'catalog.browse.order_quantity',
                                        )}
                                    >
                                        {orderRule(product, t)}
                                    </DetailItem>
                                )}
                                {product.variants.length > 0 && (
                                    <DetailItem
                                        label={t('catalog.browse.variations')}
                                    >
                                        {product.variants.length}
                                    </DetailItem>
                                )}
                                <DetailItem
                                    label={t(
                                        'partner_products.details.package',
                                    )}
                                >
                                    {t(
                                        product.package_scope === 'selected'
                                            ? 'partner_products.details.package_selected'
                                            : 'partner_products.details.package_all',
                                    )}
                                </DetailItem>
                            </DetailList>
                        </SectionCard>
                    </div>

                    {/* The description: last on a phone, under the photos from `lg`. */}
                    {product.description_html && (
                        <div className="min-w-0 lg:col-start-1 lg:row-start-2 lg:max-w-[44rem]">
                            <SectionCard title={t('catalog.browse.details')}>
                                {/* Cleaned to the description allowlist on the server. */}
                                <div
                                    className={cn(RICH_TEXT, 'max-w-prose')}
                                    data-test="product-description"
                                    dangerouslySetInnerHTML={{
                                        __html: product.description_html,
                                    }}
                                />
                            </SectionCard>
                        </div>
                    )}
                </div>

                {content.length > 0 && (
                    <SectionCard
                        title={t('catalog.content.title')}
                        description={t('catalog.content.description')}
                    >
                        <ol className="space-y-0">
                            {content.map((item, index) => (
                                <li
                                    key={item.id}
                                    className="relative flex gap-3"
                                >
                                    <div className="flex flex-col items-center">
                                        <span
                                            className="bg-primary mt-1.5 size-2.5 shrink-0 rounded-full"
                                            aria-hidden="true"
                                        />
                                        {index < content.length - 1 && (
                                            <span
                                                className="bg-border w-px flex-1"
                                                aria-hidden="true"
                                            />
                                        )}
                                    </div>

                                    <div className="min-w-0 flex-1 space-y-2 pb-6">
                                        <div>
                                            <p className="font-medium">
                                                {item.title}
                                            </p>
                                            <p className="text-muted-foreground text-xs">
                                                {new Date(
                                                    item.published_at,
                                                ).toLocaleString()}
                                            </p>
                                        </div>

                                        {item.body && (
                                            <p className="max-w-prose text-sm whitespace-pre-line">
                                                {item.body}
                                            </p>
                                        )}

                                        {item.attachment &&
                                            (item.attachment.is_image &&
                                            item.attachment.url ? (
                                                <img
                                                    src={item.attachment.url}
                                                    alt=""
                                                    className="max-h-48 max-w-full rounded-lg border object-cover"
                                                    onError={(event) => {
                                                        event.currentTarget.style.display =
                                                            'none';
                                                    }}
                                                />
                                            ) : (
                                                item.attachment.url && (
                                                    <a
                                                        href={
                                                            item.attachment.url
                                                        }
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="text-primary bg-muted/50 inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-sm underline"
                                                    >
                                                        <Paperclip
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                        {t(
                                                            'catalog.content.post_file',
                                                        )}
                                                    </a>
                                                )
                                            ))}
                                    </div>
                                </li>
                            ))}
                        </ol>
                    </SectionCard>
                )}

                {libraryCount > 0 && (
                    <SectionCard
                        title={t('content_library.title')}
                        contentClassName="p-0"
                        actions={
                            <Button variant="outline" size="sm" asChild>
                                <Link
                                    href={contentLibrary({
                                        query: { open: product.slug },
                                    })}
                                >
                                    {t('content_library.partner.open_library')}
                                </Link>
                            </Button>
                        }
                    >
                        <PartnerCollection
                            slug={product.slug}
                            total={libraryCount}
                        />
                    </SectionCard>
                )}

                {related.length > 0 && (
                    <SectionCard
                        title={t('catalog.browse.related')}
                        contentClassName="p-0"
                    >
                        <ul className="grid grid-cols-1 gap-4 p-4 sm:grid-cols-2 lg:grid-cols-4">
                            {related.map((item) => (
                                <li key={item.slug} className="flex min-w-0">
                                    <ProductTile product={item} />
                                </li>
                            ))}
                        </ul>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}

type Translate = ReturnType<typeof useTranslation>['t'];

/** "Between 10 and 500 units in one order", or "At least 10…". */
const orderRule = (product: BrowseDetail, t: Translate) =>
    product.max_order_quantity
        ? t('catalog.browse.order_between', {
              min: product.min_order_quantity ?? 1,
              max: product.max_order_quantity,
          })
        : t('catalog.browse.order_at_least', {
              min: product.min_order_quantity ?? 1,
          });

/**
 * The product's photos and videos: one large frame that always keeps its
 * square inside the column, and a strip of thumbnails that scrolls sideways
 * rather than pushing the page wider. Sticks beside the buying panel on a
 * wide screen.
 */
function Gallery({ product }: { product: BrowseDetail }) {
    const { t } = useTranslation();
    const [active, setActive] = useState(0);
    const [broken, setBroken] = useState<Set<number>>(() => new Set());

    const current =
        product.media[active] && !broken.has(active)
            ? product.media[active]
            : undefined;

    return (
        <section
            aria-label={t('catalog.browse.photos')}
            className="bg-card w-full min-w-0 space-y-3 rounded-2xl border p-3 shadow-sm sm:p-4"
        >
            <div className="bg-muted relative aspect-square w-full overflow-hidden rounded-xl">
                {current ? (
                    current.type === 'image' ? (
                        <img
                            src={current.url}
                            alt={current.alt ?? product.name}
                            className="absolute inset-0 size-full object-cover"
                            data-test="product-photo"
                            onError={() =>
                                setBroken((prev) => new Set(prev).add(active))
                            }
                        />
                    ) : (
                        <video
                            src={current.url}
                            controls
                            preload="metadata"
                            className="absolute inset-0 size-full object-contain"
                            aria-label={current.alt ?? product.name}
                        />
                    )
                ) : (
                    <span className="text-muted-foreground absolute inset-0 flex flex-col items-center justify-center gap-1 text-sm">
                        <ImageOff className="size-8" aria-hidden="true" />
                        {t('catalog.browse.no_image')}
                    </span>
                )}
            </div>

            {product.media.length > 1 && (
                <ul className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1">
                    {product.media.map((item, index) => (
                        <li key={item.url} className="shrink-0">
                            <button
                                type="button"
                                onClick={() => setActive(index)}
                                aria-pressed={index === active}
                                aria-label={item.alt ?? product.name}
                                className={cn(
                                    'bg-muted focus-visible:ring-ring relative flex size-16 items-center justify-center overflow-hidden rounded-lg border-2 transition focus-visible:ring-2 focus-visible:outline-none sm:size-20',
                                    index === active
                                        ? 'border-primary'
                                        : 'hover:border-foreground/30 border-transparent',
                                )}
                            >
                                {item.type === 'image' && !broken.has(index) ? (
                                    <img
                                        src={item.url}
                                        alt=""
                                        className="absolute inset-0 size-full object-cover"
                                        onError={() =>
                                            setBroken((prev) =>
                                                new Set(prev).add(index),
                                            )
                                        }
                                    />
                                ) : item.type === 'image' ? (
                                    <ImageOff
                                        className="text-muted-foreground size-4"
                                        aria-hidden="true"
                                    />
                                ) : (
                                    <Play
                                        className="text-muted-foreground size-5"
                                        aria-hidden="true"
                                    />
                                )}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

/**
 * Name, how the account may use the product, and — for wholesale — the price,
 * stock and quantity prices, all as the server sent them.
 */
function Summary({
    product,
    modes,
}: {
    product: BrowseDetail;
    modes: Props['modes'];
}) {
    const { t } = useTranslation();
    const tiers = product.quantity_pricing ?? [];

    return (
        <section className="bg-card space-y-5 rounded-2xl border p-4 shadow-sm sm:p-6">
            <div className="space-y-3">
                <p className="text-muted-foreground text-sm">
                    {product.category}
                    {product.brand && ` · ${product.brand}`}
                </p>
                <h1 className="text-2xl font-semibold tracking-tight text-balance break-words sm:text-3xl">
                    {product.name}
                </h1>
                <div className="flex flex-wrap items-center gap-2">
                    {modes.wholesale && (
                        <StatusPill
                            tone="info"
                            label={t('partner_products.modes.wholesale')}
                        />
                    )}
                    {modes.partner_selling && (
                        <StatusPill
                            tone="success"
                            label={t('partner_products.modes.partner_selling')}
                        />
                    )}
                    <span className="text-muted-foreground font-mono text-xs">
                        {t('catalog.browse.sku', { sku: product.sku })}
                    </span>
                </div>
            </div>

            {product.short_description && (
                <p className="text-muted-foreground max-w-prose leading-relaxed">
                    {product.short_description}
                </p>
            )}

            {modes.wholesale && (
                <div className="space-y-4 border-t pt-5">
                    <div className="flex flex-wrap items-end justify-between gap-3 max-sm:flex-col max-sm:items-start">
                        {product.wholesale_price && (
                            <div>
                                <p className="text-muted-foreground text-xs font-medium">
                                    {t('catalog.browse.wholesale_price')}
                                </p>
                                <MoneyAmount
                                    amount={product.wholesale_price}
                                    size="large"
                                />
                            </div>
                        )}

                        {product.in_stock !== undefined &&
                            (product.available === null ? (
                                <StatusPill
                                    tone={
                                        product.in_stock ? 'success' : 'warning'
                                    }
                                    label={t(
                                        product.in_stock
                                            ? 'catalog.browse.in_stock'
                                            : 'catalog.browse.out_of_stock',
                                    )}
                                />
                            ) : (
                                <StockLine
                                    inStock={product.in_stock}
                                    available={product.available ?? 0}
                                />
                            ))}
                    </div>

                    <p className="text-muted-foreground text-sm">
                        {orderRule(product, t)}
                    </p>

                    {tiers.length > 0 && (
                        <div className="space-y-2">
                            <p className="text-sm font-medium">
                                {t('catalog.browse.quantity_pricing')}
                            </p>
                            <ul
                                className="grid grid-cols-2 gap-2 sm:grid-cols-3"
                                aria-label={t(
                                    'catalog.browse.quantity_pricing_title',
                                )}
                            >
                                {tiers.map((band) => (
                                    <li
                                        key={band.min_quantity}
                                        className="bg-muted/40 min-w-0 rounded-lg border px-3 py-2"
                                    >
                                        <p className="text-muted-foreground text-xs">
                                            {t('catalog.browse.from_units', {
                                                count: band.min_quantity,
                                            })}
                                        </p>
                                        <p className="text-sm font-semibold tabular-nums">
                                            {t('catalog.browse.each', {
                                                amount: band.unit_price
                                                    .formatted,
                                            })}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}

/** Each variation with its price, quantity prices and stock. */
function Variations({
    product,
    modes,
}: {
    product: BrowseDetail;
    modes: Props['modes'];
}) {
    const { t } = useTranslation();

    return (
        <SectionCard title={t('catalog.browse.variations')}>
            <ul className="space-y-2">
                {product.variants.map((variant) => (
                    <li
                        key={variant.sku}
                        className="flex flex-wrap items-start justify-between gap-3 rounded-lg border px-4 py-3 text-sm"
                    >
                        <div className="min-w-0 space-y-1">
                            <p className="font-medium break-words">
                                {variant.label || variant.sku}
                            </p>
                            <p className="text-muted-foreground font-mono text-xs">
                                {variant.sku}
                            </p>
                            {variant.quantity_pricing &&
                                variant.quantity_pricing.length > 0 && (
                                    <p className="text-muted-foreground text-xs">
                                        {variant.quantity_pricing
                                            .map((band) =>
                                                t('catalog.browse.band', {
                                                    count: band.min_quantity,
                                                    amount: band.unit_price
                                                        .formatted,
                                                }),
                                            )
                                            .join(' · ')}
                                    </p>
                                )}
                        </div>
                        <div className="space-y-1 text-right">
                            {variant.wholesale_price && (
                                <MoneyAmount amount={variant.wholesale_price} />
                            )}
                            {modes.wholesale &&
                                variant.in_stock !== undefined && (
                                    <StockLine
                                        inStock={variant.in_stock}
                                        available={variant.available ?? 0}
                                    />
                                )}
                        </div>
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

/** The account's storefronts, and putting this product on one (§15, P5-1). */
function WebsitesCard({
    websites,
    productId,
}: {
    websites: NonNullable<Props['websites']>;
    productId: string;
}) {
    const { t } = useTranslation();

    return (
        <SectionCard
            title={t('catalog.websites.title')}
            description={t('catalog.websites.description')}
        >
            <ul className="space-y-2">
                {websites.map((website) => (
                    <li
                        key={website.id}
                        className="border-border flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3"
                        data-test="product-website"
                    >
                        <div className="flex min-w-0 items-center gap-3">
                            {website.logo ? (
                                <img
                                    src={website.logo}
                                    alt={website.name}
                                    className="h-9 w-auto max-w-40 shrink-0 object-contain"
                                    data-test="website-logo"
                                />
                            ) : (
                                <span className="bg-muted text-muted-foreground flex size-9 shrink-0 items-center justify-center rounded-lg">
                                    <Store
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </span>
                            )}
                            <div className="min-w-0 space-y-1">
                                <div
                                    className={cn(
                                        'truncate text-sm font-semibold',
                                        website.logo && 'sr-only',
                                    )}
                                >
                                    {website.name}
                                </div>
                            </div>
                        </div>

                        {website.selected ? (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={websiteProducts(website.id)}>
                                    {t('catalog.websites.manage')}
                                </Link>
                            </Button>
                        ) : (
                            <Form
                                {...WebsiteProductController.store.form(
                                    website.id,
                                )}
                                options={{
                                    preserveScroll: true,
                                }}
                                transform={(data) => ({
                                    ...data,
                                    product: productId,
                                })}
                            >
                                {({ processing, errors }) => (
                                    <div className="space-y-1">
                                        <Button
                                            type="submit"
                                            className="bg-brand text-brand-foreground hover:bg-brand/90"
                                            disabled={processing}
                                            data-test="add-to-website"
                                        >
                                            {processing && <Spinner />}
                                            {t('catalog.websites.add')}
                                        </Button>
                                        <InputError message={errors.product} />
                                    </div>
                                )}
                            </Form>
                        )}
                    </li>
                ))}
            </ul>
        </SectionCard>
    );
}

/**
 * Order this product wholesale (§14, P4-4).
 *
 * Sends only which product, which variation and how many. The server checks the
 * quantity rules and stock again and prices the line itself; the numbers shown
 * here are guidance, not what is charged.
 *
 * "Order now" puts the line in the cart and carries straight on to checkout,
 * where the payment method is chosen; "Add to cart" keeps shopping.
 */
function AddToCart({
    product,
    stockEnforced,
}: {
    product: BrowseDetail;
    stockEnforced: boolean;
}) {
    const { t } = useTranslation();
    const min = product.min_order_quantity ?? 1;
    const max = product.max_order_quantity;
    const hasVariants = product.variants.length > 0;
    const orderNow = useRef<HTMLInputElement>(null);
    const unavailable = stockEnforced && !product.in_stock;

    const choose = (intent: '0' | '1') => () => {
        if (orderNow.current) {
            orderNow.current.value = intent;
        }
    };

    return (
        <SectionCard
            title={t('wholesale.order.title')}
            description={t('wholesale.order.help')}
        >
            <Form
                {...WholesaleCartController.store.form()}
                options={{ preserveScroll: true }}
                className="space-y-5"
            >
                {({ errors, processing }) => (
                    <>
                        <input
                            type="hidden"
                            name="product"
                            value={product.slug}
                        />
                        <input
                            ref={orderNow}
                            type="hidden"
                            name="order_now"
                            defaultValue="0"
                        />

                        <fieldset className="space-y-4">
                            <legend className="sr-only">
                                {t('wholesale.order.what')}
                            </legend>

                            {hasVariants && (
                                <div className="grid gap-2">
                                    <Label htmlFor="cart-variant">
                                        {t('wholesale.cart.variation')}
                                    </Label>
                                    <NativeSelect
                                        id="cart-variant"
                                        name="variant"
                                        required
                                        defaultValue=""
                                    >
                                        <option value="" disabled>
                                            {t(
                                                'wholesale.cart.choose_variation',
                                            )}
                                        </option>
                                        {product.variants.map((variant) => (
                                            <option
                                                key={variant.sku}
                                                value={variant.sku}
                                            >
                                                {variant.label || variant.sku}
                                                {variant.in_stock
                                                    ? ''
                                                    : ` — ${t('catalog.browse.out_of_stock')}`}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <InputError message={errors.variant} />
                                </div>
                            )}

                            <div className="grid gap-2">
                                <Label htmlFor="cart-quantity">
                                    {t('wholesale.cart.add_quantity')}
                                </Label>
                                <QuantityStepper
                                    id="cart-quantity"
                                    name="quantity"
                                    defaultValue={min}
                                    min={min}
                                    max={max}
                                    size="large"
                                    label={t('wholesale.cart.add_quantity')}
                                    invalid={errors.quantity !== undefined}
                                />
                                <p className="text-muted-foreground text-xs">
                                    {max
                                        ? t('wholesale.order.quantity_range', {
                                              min,
                                              max,
                                          })
                                        : t('wholesale.order.quantity_min', {
                                              min,
                                          })}
                                </p>
                                <InputError
                                    message={errors.quantity ?? errors.product}
                                />
                            </div>
                        </fieldset>

                        <div className="space-y-3 border-t pt-5">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Button
                                    type="submit"
                                    size="lg"
                                    className="bg-brand text-brand-foreground hover:bg-brand/90 w-full"
                                    onClick={choose('0')}
                                    disabled={processing || unavailable}
                                    data-test="add-to-cart"
                                    data-tall
                                >
                                    {t('wholesale.cart.add')}
                                </Button>
                                <Button
                                    type="submit"
                                    size="lg"
                                    className="w-full"
                                    onClick={choose('1')}
                                    disabled={processing || unavailable}
                                    data-test="order-now"
                                    data-tall
                                >
                                    {processing && <Spinner />}
                                    {t('wholesale.order.now')}
                                </Button>
                            </div>
                            <div className="flex justify-center sm:justify-end">
                                <Link
                                    href={cartShow()}
                                    className="text-sm font-medium underline-offset-4 hover:underline"
                                >
                                    {t('wholesale.cart.view_cart')}
                                </Link>
                            </div>
                        </div>
                    </>
                )}
            </Form>
        </SectionCard>
    );
}

/** In stock with how many this account can order, or out of stock — in words. */
function StockLine({
    inStock,
    available,
}: {
    inStock: boolean;
    available: number;
}) {
    const { t } = useTranslation();

    return (
        <span className="inline-flex flex-wrap items-center justify-start gap-2 sm:justify-end">
            <StatusPill
                tone={inStock ? 'success' : 'warning'}
                label={t(
                    inStock
                        ? 'catalog.browse.in_stock'
                        : 'catalog.browse.out_of_stock',
                )}
            />
            {inStock && (
                <span className="text-muted-foreground text-xs tabular-nums">
                    {t('catalog.browse.available_to_order', {
                        count: available,
                    })}
                </span>
            )}
        </span>
    );
}

function SellingGuidance({ product }: { product: BrowseDetail }) {
    const { t } = useTranslation();

    const rows = [
        ['suggested', product.suggested_selling_price],
        ['minimum', product.minimum_selling_price],
        ['maximum', product.maximum_selling_price],
    ] as const;

    return (
        <SectionCard title={t('catalog.browse.selling_guidance')}>
            <dl className="grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
                {rows.map(([key, amount]) => (
                    <div
                        key={key}
                        className="bg-muted/40 min-w-0 space-y-1 rounded-lg border px-3 py-2"
                    >
                        <dt className="text-muted-foreground text-xs">
                            {t(`catalog.browse.${key}`)}
                        </dt>
                        <dd>
                            {amount ? (
                                <MoneyAmount amount={amount} />
                            ) : (
                                <span className="text-muted-foreground">
                                    {t('catalog.browse.not_set')}
                                </span>
                            )}
                        </dd>
                    </div>
                ))}
            </dl>
        </SectionCard>
    );
}
