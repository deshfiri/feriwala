import { router } from '@inertiajs/react';
import { PencilLine, Trash2 } from 'lucide-react';
import { useId, useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import MoneyField from '@/components/forms/money-field';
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
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { update as setOnStorefront } from '@/routes/catalog/mine/websites';
import { destroy as deleteFromStorefront } from '@/routes/websites/products';
import type { PartnerOwnership } from '@/types';

type Shop = PartnerOwnership['storefronts'][number];

/**
 * One storefront of a product the account bought: whether it is on sale there,
 * and at what price.
 *
 * The price is shown, never left open to type into. Changing it is a step of
 * its own -- Edit price, type it, save -- and putting a product on sale asks
 * for its price first, the saved or suggested one filled in. The allowed range
 * is shown so it can be read, never enforced here: the server checks every
 * price against the current minimum and maximum, and its answer is shown as it
 * is.
 *
 * Taken off sale, it can be deleted from the storefront, which leaves the
 * purchase and its stock as they are.
 */
export default function StorefrontRow({
    shop,
    slug,
}: {
    shop: Shop;
    slug: string;
}) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const live = shop.state === 'published';
    const terms = shop.terms;
    const canSetPrice = terms?.allows_user_pricing ?? true;
    const [dialog, setDialog] = useState<'publish' | 'price' | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const send = (published: boolean, price?: string) => {
        router.put(
            setOnStorefront({ product: slug, website: shop.id }).url,
            published && canSetPrice && price !== undefined
                ? { published, price }
                : { published },
            {
                preserveScroll: true,
                onStart: () => {
                    setBusy(true);
                    setError(null);
                },
                onSuccess: () => setDialog(null),
                onError: (errors) =>
                    setError(errors.price ?? errors.website ?? null),
                onFinish: () => setBusy(false),
            },
        );
    };

    const remove = (selection: string) =>
        router.delete(
            deleteFromStorefront({ website: shop.id, selection }).url,
            {
                preserveScroll: true,
                onStart: () => {
                    setBusy(true);
                    setError(null);
                },
                onFinish: () => setBusy(false),
            },
        );

    const open = (which: 'publish' | 'price') => {
        setError(null);
        setDialog(which);
    };

    return (
        <li
            className="space-y-2 rounded-lg border p-3"
            data-test="ownership-storefront"
        >
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0 space-y-1">
                    <p className="truncate text-sm font-medium">{shop.name}</p>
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
                </div>

                <div className="flex flex-wrap gap-2">
                    {live && canSetPrice && (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={busy}
                            onClick={() => open('price')}
                            data-test="edit-price"
                        >
                            <PencilLine aria-hidden="true" />
                            {t('partner_products.ownership.edit_price')}
                        </Button>
                    )}
                    {live ? (
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={busy}
                            data-test="take-off"
                            onClick={async () => {
                                if (
                                    await confirm({
                                        confirmLabel: t(
                                            'partner_products.ownership.unpublish',
                                        ),
                                    })
                                ) {
                                    send(false);
                                }
                            }}
                        >
                            {t('partner_products.ownership.unpublish')}
                        </Button>
                    ) : (
                        <Button
                            size="sm"
                            disabled={busy}
                            data-test="put-on-sale"
                            onClick={() =>
                                canSetPrice ? open('publish') : send(true)
                            }
                        >
                            {busy && dialog === null && <Spinner />}
                            {t('partner_products.ownership.publish')}
                        </Button>
                    )}
                    {!live && shop.selection && (
                        <ConfirmButton
                            size="sm"
                            variant="outline"
                            className="text-danger"
                            disabled={busy}
                            confirm={{
                                title: t(
                                    'partner_products.ownership.delete_title',
                                    {
                                        name: shop.name,
                                    },
                                ),
                                description: t('website.products.delete_body'),
                                confirmLabel: t('common.actions.delete'),
                            }}
                            onClick={() => remove(shop.selection as string)}
                            data-test="delete-from-storefront"
                        >
                            <Trash2 aria-hidden="true" />
                            {t('common.actions.delete')}
                        </ConfirmButton>
                    )}
                </div>
            </div>

            <p className="text-sm" data-test="selling-price">
                <SellingPrice shop={shop} canSetPrice={canSetPrice} />
            </p>

            {error && dialog === null && (
                <p role="alert" className="text-danger text-xs font-medium">
                    {error}
                </p>
            )}

            {dialog !== null && (
                <PriceDialog
                    shop={shop}
                    mode={dialog}
                    busy={busy}
                    error={error}
                    onSubmit={(price) => send(true, price)}
                    onClose={() => setDialog(null)}
                />
            )}
        </li>
    );
}

/** What the storefront sells it for, or would, as plain text. */
function SellingPrice({
    shop,
    canSetPrice,
}: {
    shop: Shop;
    canSetPrice: boolean;
}) {
    const { t } = useTranslation();
    const suggested = shop.terms?.suggested ?? null;

    if (!canSetPrice) {
        return (
            <span className="text-muted-foreground">
                {t('partner_products.ownership.price_fixed')}
            </span>
        );
    }

    if (shop.price) {
        return (
            <>
                <span className="text-muted-foreground">
                    {t('partner_products.ownership.selling_price')}
                </span>{' '}
                <span className="font-semibold tabular-nums">
                    {shop.price.formatted}
                </span>
            </>
        );
    }

    return (
        <span className="text-muted-foreground">
            {suggested
                ? t('partner_products.ownership.suggested', {
                      amount: suggested.formatted,
                  })
                : t('partner_products.ownership.no_price')}
        </span>
    );
}

/**
 * The price, typed and saved as one step: to change it on a storefront where
 * the product is on sale, or to put it on sale at it.
 */
function PriceDialog({
    shop,
    mode,
    busy,
    error,
    onSubmit,
    onClose,
}: {
    shop: Shop;
    mode: 'publish' | 'price';
    busy: boolean;
    error: string | null;
    onSubmit: (price: string) => void;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const terms = shop.terms;
    const id = useId();
    const [price, setPrice] = useState(
        shop.price?.amount ?? terms?.suggested?.amount ?? '',
    );

    return (
        <Dialog open onOpenChange={(next) => !next && !busy && onClose()}>
            <DialogContent className="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            mode === 'publish'
                                ? 'partner_products.ownership.put_on_sale_title'
                                : 'partner_products.ownership.edit_price_title',
                            { name: shop.name },
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            mode === 'publish'
                                ? 'partner_products.ownership.put_on_sale_help'
                                : 'partner_products.ownership.edit_price_help',
                        )}
                    </DialogDescription>
                </DialogHeader>

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        onSubmit(price);
                    }}
                >
                    <div className="grid gap-2">
                        <Label htmlFor={id}>
                            {t('partner_products.ownership.your_price')}
                        </Label>
                        <MoneyField
                            id={id}
                            name="price"
                            value={price}
                            onChange={setPrice}
                            aria-describedby={`${id}-range`}
                            aria-invalid={error ? true : undefined}
                            aria-required
                        />
                        <p
                            id={`${id}-range`}
                            className="text-muted-foreground text-xs tabular-nums"
                        >
                            {terms?.minimum || terms?.maximum
                                ? t('partner_products.ownership.range', {
                                      min: terms?.minimum?.formatted ?? '—',
                                      max: terms?.maximum?.formatted ?? '—',
                                  })
                                : t('partner_products.ownership.no_range')}
                            {terms?.suggested
                                ? ` · ${t('partner_products.ownership.suggested', { amount: terms.suggested.formatted })}`
                                : ''}
                        </p>
                        {error && (
                            <p
                                role="alert"
                                className="text-danger text-sm font-medium"
                            >
                                {error}
                            </p>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={busy}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <Button
                            type="submit"
                            disabled={busy || price.trim() === ''}
                            data-test="price-dialog-save"
                        >
                            {busy && <Spinner />}
                            {t(
                                mode === 'publish'
                                    ? 'partner_products.ownership.publish'
                                    : 'partner_products.ownership.save_price',
                            )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
