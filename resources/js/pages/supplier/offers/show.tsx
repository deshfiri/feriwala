import { ImageOff, Pencil } from '@/components/icons';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import MoneyInput from '@/components/money-input';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import Notice from '@/components/notice';
import StatusPill from '@/components/status-pill';
import UpdateQuantity from '@/pages/supplier/stock/update-quantity';
import { Button } from '@/components/ui/button';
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
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import {
    availability,
    index as offersIndex,
    rate as rateRoute,
} from '@/routes/supplier/offers';
import type { SupplierOwnOffer } from '@/types';

type Offer = SupplierOwnOffer & {
    rate_history: {
        supplier_rate: Money;
        effective_from: string;
        by_vendor: boolean;
    }[];
};

/**
 * One of the Supplier's own products. The vendor sets its own supply price
 * here, in force at once, and marks the product available or unavailable for
 * supply (D131); the platform's prices are never shown and never change from
 * here. An order already allocated keeps the price it was allocated at.
 */
export default function SupplierOfferShow({ offer }: { offer: Offer }) {
    const { t, locale } = useTranslation();

    const facts: [string, React.ReactNode][] = [
        [t('supplier.offers.bpc'), offer.bpc],
        [
            t('supplier.offers.variant'),
            offer.variant
                ? `${offer.variant.label} (${offer.variant.sku})`
                : '—',
        ],
        [t('supplier.offers.supply_mode'), offer.supply_mode_label],
        [
            t('supplier.offers.availability'),
            offer.supply_mode === 'ready_stock'
                ? (offer.available_quantity ?? 0).toLocaleString(locale)
                : offer.fulfilment_capacity !== null
                  ? t('supplier.offers.capacity', {
                        count: offer.fulfilment_capacity.toLocaleString(locale),
                    })
                  : '—',
        ],
        [
            t('supplier.offers.lead_time'),
            offer.lead_time_days === null
                ? '—'
                : t('supplier.offers.days', { count: offer.lead_time_days }),
        ],
        [t('supplier.offers.source'), offer.origin_label],
        [
            t('supplier.offers.updated'),
            offer.updated_at
                ? new Date(offer.updated_at).toLocaleDateString(locale)
                : '—',
        ],
    ];

    return (
        <>
            <Head title={offer.product_name} />

            <PageContainer width="narrow">
                <PageHeader
                    title={offer.product_name}
                    description={offer.reference}
                    back={{
                        href: offersIndex(),
                        label: t('supplier.nav.products'),
                    }}
                    meta={
                        <>
                            <StatusPill
                                tone={
                                    offer.status === 'active'
                                        ? 'success'
                                        : 'danger'
                                }
                                label={
                                    offer.status === 'active'
                                        ? t('supplier.offers.state_active')
                                        : t('supplier.offers.state_suspended')
                                }
                            />
                            {!offer.is_available && (
                                <StatusPill
                                    tone="warning"
                                    label={t(
                                        offer.availability_requested_at
                                            ? 'supplier.offers.availability_requested'
                                            : 'supplier.offers.unavailable',
                                    )}
                                />
                            )}
                        </>
                    }
                    actions={<AvailabilitySwitch offer={offer} />}
                />
                <RestrictionNotices
                    features={['price_modification', 'stock_management']}
                />

                {!offer.is_available && (
                    <Notice tone="warning">
                        {t(
                            offer.availability_requested_at
                                ? 'supplier.offers.availability_requested_help'
                                : 'supplier.offers.unavailable_help',
                        )}
                    </Notice>
                )}

                <SectionCard
                    title={t('supplier.offers.rate')}
                    actionsInline
                    actions={<ChangePrice offer={offer} />}
                >
                    <div className="flex flex-wrap items-start gap-4">
                        <div className="bg-muted flex size-20 shrink-0 items-center justify-center overflow-hidden rounded-md border">
                            {offer.image ? (
                                <img
                                    src={offer.image.url}
                                    alt={offer.image.alt ?? offer.product_name}
                                    className="size-full object-cover"
                                />
                            ) : (
                                <ImageOff
                                    className="text-muted-foreground size-5"
                                    aria-label={t('supplier.offers.no_image')}
                                />
                            )}
                        </div>
                        {/* Beside the picture on a phone too, rather than
                            dropping under it. */}
                        <div className="min-w-0 flex-1 space-y-1">
                            <MoneyAmount
                                amount={offer.supplier_rate}
                                size="large"
                            />
                        </div>
                    </div>

                    <dl className="mt-4 grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                        {facts.map(([label, value]) => (
                            <div key={label} className="min-w-0">
                                <dt className="text-muted-foreground text-xs">
                                    {label}
                                </dt>
                                <dd className="break-words">{value}</dd>
                            </div>
                        ))}
                    </dl>
                </SectionCard>

                {/* Stock is changed here only, on the product's own page (owner, 2026-12-26). */}
                {offer.supply_mode === 'ready_stock' && (
                    <SectionCard
                        title={t('supplier.stock.title')}
                        actionsInline
                        actions={
                            offer.is_available ? (
                                <UpdateQuantity
                                    offer={{
                                        id: offer.id,
                                        product_name: offer.product_name,
                                        available_quantity:
                                            offer.available_quantity ?? 0,
                                        reserved_quantity:
                                            offer.reserved_quantity ?? 0,
                                    }}
                                />
                            ) : undefined
                        }
                    >
                        <dl className="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                            {(
                                [
                                    [
                                        'physical',
                                        (offer.available_quantity ?? 0) +
                                            (offer.reserved_quantity ?? 0),
                                    ],
                                    ['held', offer.reserved_quantity ?? 0],
                                    [
                                        'available',
                                        offer.available_quantity ?? 0,
                                    ],
                                    ['supplied', offer.supplied_quantity ?? 0],
                                ] as const
                            ).map(([key, figure]) => (
                                <div key={key}>
                                    <dt className="text-muted-foreground text-xs">
                                        {t(`supplier.stock.figures.${key}`)}
                                    </dt>
                                    <dd className="text-base font-semibold tabular-nums">
                                        {figure.toLocaleString(locale)}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </SectionCard>
                )}

                <SectionCard title={t('supplier.offers.rate_history')}>
                    <PagedList
                        items={offer.rate_history}
                        pageKey="rates_page"
                        bleed
                    >
                        {(rows) => (
                            <ul className="divide-border divide-y text-sm">
                                {rows.map((change, position) => (
                                    <li
                                        key={position}
                                        className="flex flex-wrap justify-between gap-2 py-2"
                                    >
                                        <span className="flex items-baseline gap-2">
                                            <MoneyAmount
                                                amount={change.supplier_rate}
                                            />
                                            <span className="text-muted-foreground text-xs">
                                                {change.by_vendor
                                                    ? t(
                                                          'supplier.offers.by_you',
                                                      )
                                                    : t(
                                                          'supplier.offers.by_banij',
                                                      )}
                                            </span>
                                        </span>
                                        <span className="text-muted-foreground">
                                            {t(
                                                'supplier.offers.effective_from',
                                            )}{' '}
                                            {new Date(
                                                change.effective_from,
                                            ).toLocaleDateString(locale)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </PagedList>
                </SectionCard>
            </PageContainer>
        </>
    );
}

/** The vendor's own supply price, asked for in a pop-up and in force at once. */
function ChangePrice({ offer }: { offer: Offer }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button variant="outline" size="sm" onClick={() => setOpen(true)}>
                <Pencil aria-hidden="true" />
                {t('supplier.offers.change_price')}
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('supplier.offers.change_price')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('supplier.offers.change_price_help')}
                        </DialogDescription>
                    </DialogHeader>

                    <Form
                        {...rateRoute.form(offer.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setOpen(false)}
                        className="grid gap-4"
                    >
                        {({ processing, errors }) => (
                            <>
                                <MoneyInput
                                    id="vendor-new-price"
                                    name="rate"
                                    label={t('supplier.offers.new_price')}
                                    defaultValue={offer.supplier_rate.amount}
                                    error={errors.rate}
                                    required
                                />
                                <FormField
                                    label={t('supplier.offers.price_note')}
                                    error={errors.note}
                                >
                                    {(field) => (
                                        <Input
                                            {...field}
                                            name="note"
                                            placeholder={t('placeholder.note')}
                                        />
                                    )}
                                </FormField>

                                <DialogFooter className="gap-2 sm:gap-2">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => setOpen(false)}
                                    >
                                        {t('common.actions.cancel')}
                                    </Button>
                                    <Button type="submit" disabled={processing}>
                                        {processing && <Spinner />}
                                        {t('supplier.offers.save_price')}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * Available or unavailable for supply. Marking it unavailable is confirmed
 * first: no new order comes to it until it is marked available again.
 */
function AvailabilitySwitch({ offer }: { offer: Offer }) {
    const { t } = useTranslation();

    // Asked already: Banij decides, nothing to press (owner, 2026-12-26).
    if (!offer.is_available && offer.availability_requested_at) {
        return null;
    }

    return (
        <Form
            {...availability.form(offer.id)}
            options={{ preserveScroll: true }}
        >
            <input
                type="hidden"
                name="available"
                value={offer.is_available ? '0' : '1'}
            />
            <ConfirmButton
                type="submit"
                variant="outline"
                size="sm"
                confirm={{
                    description: t(
                        offer.is_available
                            ? 'supplier.offers.unavailable_confirm'
                            : 'supplier.offers.request_available_confirm',
                    ),
                    destructive: false,
                }}
            >
                {t(
                    offer.is_available
                        ? 'supplier.offers.mark_unavailable'
                        : 'supplier.offers.request_available',
                )}
            </ConfirmButton>
        </Form>
    );
}
