import { Form, Head, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import SupplierStockOrderController from '@/actions/App/Http/Controllers/Admin/SupplierStockOrderController';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import SubmitButton from '@/components/forms/submit-button';
import MoneyAmount from '@/components/money-amount';
import MoneyInput from '@/components/money-input';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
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
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { index } from '@/routes/admin/supplier-offers';
import { store as activation } from '@/routes/admin/supplier-offers/activation';
import { decide as decideAvailability } from '@/routes/admin/supplier-offers/availability';
import { store as preferred } from '@/routes/admin/supplier-offers/preferred';
import { store as rates } from '@/routes/admin/supplier-offers/rates';
import { store as stockAdjustment } from '@/routes/admin/supplier-offers/stock-adjustment';
import { store as suspension } from '@/routes/admin/supplier-offers/suspension';
import ReasonTextarea from '@/components/forms/reason-textarea';

type Offer = {
    id: string;
    reference: string;
    supplier: string;
    product_name: string;
    status: string;
    is_preferred: boolean;
    supplier_rate: Money;
    platform_rate: Money;
    platform_margin: Money;
    available_quantity: number;
    can_edit: boolean;
    is_available: boolean;
    availability_requested_at: string | null;
    availability_request_note: string | null;
    can_order_stock: boolean;
    rate_history: {
        supplier_rate: Money;
        platform_rate: Money;
        effective_from: string;
        changed_by: string | null;
        reason: string;
    }[];
};

type Warehouse = { id: string; name: string };

export default function AdminSupplierOfferShow({
    offer,
    warehouses,
}: {
    offer: Offer;
    warehouses?: Warehouse[];
}) {
    const { t, locale } = useTranslation();
    const [ordering, setOrdering] = useState(false);

    const openOrder = () => {
        setOrdering(true);

        if (warehouses === undefined) {
            router.reload({ only: ['warehouses'] });
        }
    };

    return (
        <>
            <Head title={offer.product_name} />

            <PageContainer>
                <PageHeader
                    title={offer.product_name}
                    description={`${offer.reference} · ${offer.supplier}`}
                    back={{
                        href: index(),
                        label: t('supplier.admin.suppliers.back'),
                    }}
                    actions={
                        <>
                            {offer.can_order_stock &&
                                offer.status === 'active' && (
                                    <Button
                                        variant="outline"
                                        onClick={openOrder}
                                    >
                                        {t(
                                            'supplier.admin.stock_orders.order_stock',
                                        )}
                                    </Button>
                                )}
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
                        </>
                    }
                />

                {offer.availability_requested_at && offer.can_edit && (
                    <AvailabilityRequestCard offer={offer} />
                )}

                <div className="grid gap-6 lg:grid-cols-3">
                    <div className="space-y-6 lg:col-span-2">
                        <SectionCard title={t('supplier.nav.rates')}>
                            <dl className="grid gap-4 text-sm sm:grid-cols-3">
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        {t(
                                            'supplier.admin.offers.columns.supplier_rate',
                                        )}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={offer.supplier_rate}
                                            size="large"
                                        />
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        {t(
                                            'supplier.admin.offers.columns.platform_rate',
                                        )}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={offer.platform_rate}
                                            size="large"
                                        />
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground text-xs">
                                        {t(
                                            'supplier.admin.offers.columns.margin',
                                        )}
                                    </dt>
                                    <dd>
                                        <MoneyAmount
                                            amount={offer.platform_margin}
                                            size="large"
                                        />
                                    </dd>
                                </div>
                            </dl>
                        </SectionCard>

                        <SectionCard title={t('supplier.admin.offers.history')}>
                            <ol className="divide-border divide-y text-sm">
                                {offer.rate_history.map((change, position) => (
                                    <li
                                        key={position}
                                        className="space-y-0.5 py-3 first:pt-0 last:pb-0"
                                    >
                                        <div className="flex flex-wrap justify-between gap-2">
                                            <span>
                                                <MoneyAmount
                                                    amount={
                                                        change.supplier_rate
                                                    }
                                                />{' '}
                                                →{' '}
                                                <MoneyAmount
                                                    amount={
                                                        change.platform_rate
                                                    }
                                                />
                                            </span>
                                            <span className="text-muted-foreground text-xs">
                                                {change.changed_by ?? '—'} ·{' '}
                                                {new Date(
                                                    change.effective_from,
                                                ).toLocaleString(locale)}
                                            </span>
                                        </div>
                                        <p className="text-muted-foreground">
                                            {change.reason}
                                        </p>
                                    </li>
                                ))}
                            </ol>
                        </SectionCard>
                    </div>

                    {offer.can_edit && (
                        <aside className="space-y-6 lg:col-span-1">
                            <SectionCard
                                title={t('supplier.admin.offers.rates')}
                            >
                                <Form
                                    {...rates.form(offer.id)}
                                    options={{ preserveScroll: true }}
                                    className="space-y-3"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <MoneyInput
                                                id="supplier-rate"
                                                name="supplier_rate"
                                                label={t(
                                                    'supplier.admin.offers.supplier_rate',
                                                )}
                                                defaultValue={
                                                    offer.supplier_rate.amount
                                                }
                                                required
                                                error={errors.supplier_rate}
                                            />
                                            <MoneyInput
                                                id="platform-rate"
                                                name="platform_rate"
                                                label={t(
                                                    'supplier.admin.offers.platform_rate',
                                                )}
                                                defaultValue={
                                                    offer.platform_rate.amount
                                                }
                                                required
                                                error={errors.platform_rate}
                                            />
                                            <FormField
                                                label={t(
                                                    'supplier.admin.offers.reason',
                                                )}
                                                error={errors.reason}
                                            >
                                                {(field) => (
                                                    <ReasonTextarea
                                                        context="offer_price"
                                                        {...field}
                                                        name="reason"
                                                        required
                                                    />
                                                )}
                                            </FormField>
                                            <SubmitButton
                                                processing={processing}
                                                className="w-full"
                                            >
                                                {t(
                                                    'supplier.admin.offers.save_rates',
                                                )}
                                            </SubmitButton>
                                        </>
                                    )}
                                </Form>
                            </SectionCard>

                            <SectionCard title={t('supplier.offers.status')}>
                                <div className="space-y-3">
                                    {offer.status === 'active' ? (
                                        <Form
                                            {...suspension.form(offer.id)}
                                            options={{ preserveScroll: true }}
                                            className="space-y-3"
                                        >
                                            {({ processing }) => (
                                                <>
                                                    <FormField
                                                        label={t(
                                                            'supplier.admin.offers.reason',
                                                        )}
                                                    >
                                                        {(field) => (
                                                            <ReasonTextarea
                                                                context="offer_suspend"
                                                                {...field}
                                                                name="reason"
                                                            />
                                                        )}
                                                    </FormField>
                                                    <ConfirmButton
                                                        type="submit"
                                                        variant="destructive"
                                                        className="w-full gap-2"
                                                        disabled={processing}
                                                        aria-busy={
                                                            processing ||
                                                            undefined
                                                        }
                                                        confirm={{
                                                            confirmLabel: t(
                                                                'supplier.admin.offers.suspend',
                                                            ),
                                                        }}
                                                    >
                                                        {processing && (
                                                            <Spinner className="size-3.5" />
                                                        )}
                                                        {t(
                                                            'supplier.admin.offers.suspend',
                                                        )}
                                                    </ConfirmButton>
                                                </>
                                            )}
                                        </Form>
                                    ) : (
                                        <Form
                                            {...activation.form(offer.id)}
                                            options={{ preserveScroll: true }}
                                        >
                                            {({ processing }) => (
                                                <SubmitButton
                                                    processing={processing}
                                                    className="w-full"
                                                >
                                                    {t(
                                                        'supplier.admin.offers.activate',
                                                    )}
                                                </SubmitButton>
                                            )}
                                        </Form>
                                    )}

                                    {offer.status === 'active' &&
                                        !offer.is_preferred && (
                                            <Form
                                                {...preferred.form(offer.id)}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                            >
                                                {({ processing }) => (
                                                    <SubmitButton
                                                        processing={processing}
                                                        variant="outline"
                                                        className="w-full"
                                                    >
                                                        {t(
                                                            'supplier.admin.offers.set_preferred',
                                                        )}
                                                    </SubmitButton>
                                                )}
                                            </Form>
                                        )}
                                </div>
                            </SectionCard>

                            <SectionCard
                                title={t('supplier.admin.offers.adjust_stock')}
                                description={`${offer.available_quantity.toLocaleString(locale)}`}
                            >
                                <Form
                                    {...stockAdjustment.form(offer.id)}
                                    options={{ preserveScroll: true }}
                                    className="space-y-3"
                                >
                                    {({ processing, errors }) => (
                                        <>
                                            <FormField
                                                label={t(
                                                    'supplier.admin.offers.quantity',
                                                )}
                                                error={errors.quantity}
                                                required
                                            >
                                                {(field) => (
                                                    <Input
                                                        {...field}
                                                        type="number"
                                                        min={0}
                                                        name="quantity"
                                                        required
                                                        placeholder="0"
                                                    />
                                                )}
                                            </FormField>
                                            <FormField
                                                label={t(
                                                    'supplier.admin.offers.reason',
                                                )}
                                                error={errors.reason}
                                            >
                                                {(field) => (
                                                    <ReasonTextarea
                                                        context="offer_stock"
                                                        {...field}
                                                        name="reason"
                                                        required
                                                    />
                                                )}
                                            </FormField>
                                            <SubmitButton
                                                processing={processing}
                                                variant="outline"
                                                className="w-full"
                                            >
                                                {t(
                                                    'supplier.admin.offers.adjust_stock',
                                                )}
                                            </SubmitButton>
                                        </>
                                    )}
                                </Form>
                            </SectionCard>
                        </aside>
                    )}
                </div>
            </PageContainer>

            {offer.can_order_stock && (
                <OrderStockDialog
                    open={ordering}
                    onOpenChange={setOrdering}
                    offerId={offer.id}
                    available={offer.available_quantity}
                    warehouses={warehouses ?? []}
                />
            )}
        </>
    );
}

/** Banij ordering units from this vendor for one of its warehouses (D131). */
function OrderStockDialog({
    open,
    onOpenChange,
    offerId,
    available,
    warehouses,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    offerId: string;
    available: number;
    warehouses: Warehouse[];
}) {
    const { t, locale } = useTranslation();
    const form = useForm({
        offer: offerId,
        warehouse: '',
        quantity: '1',
        pickup_instructions: '',
    });
    const warehouse = form.data.warehouse || warehouses[0]?.id || '';

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, warehouse }));
        form.submit(SupplierStockOrderController.store(), {
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {t('supplier.admin.stock_orders.order_stock')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('supplier.admin.stock_orders.order_help')}{' '}
                        {t('supplier.admin.stock_orders.available', {
                            count: available.toLocaleString(locale),
                        })}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid grid-cols-2 gap-4">
                        <FormField
                            label={t('supplier.admin.stock_orders.quantity')}
                            error={form.errors.quantity}
                            required
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    type="number"
                                    min={1}
                                    value={form.data.quantity}
                                    onChange={(e) =>
                                        form.setData('quantity', e.target.value)
                                    }
                                    required
                                    placeholder="0"
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('supplier.admin.stock_orders.warehouse')}
                            error={form.errors.warehouse}
                            required
                        >
                            {(field) => (
                                <NativeSelect
                                    {...field}
                                    value={warehouse}
                                    onChange={(e) =>
                                        form.setData(
                                            'warehouse',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {warehouses.map((each) => (
                                        <option key={each.id} value={each.id}>
                                            {each.name}
                                        </option>
                                    ))}
                                </NativeSelect>
                            )}
                        </FormField>
                    </div>
                    <FormField
                        label={t('supplier.admin.stock_orders.pickup')}
                        error={form.errors.pickup_instructions}
                    >
                        {(field) => (
                            <Textarea
                                {...field}
                                rows={3}
                                value={form.data.pickup_instructions}
                                onChange={(e) =>
                                    form.setData(
                                        'pickup_instructions',
                                        e.target.value,
                                    )
                                }
                                placeholder={t('placeholder.pickup')}
                            />
                        )}
                    </FormField>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => onOpenChange(false)}
                        >
                            {t('common.actions.cancel')}
                        </Button>
                        <SubmitButton
                            processing={form.processing}
                            disabled={warehouse === ''}
                        >
                            {t('supplier.admin.stock_orders.place')}
                        </SubmitButton>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

AdminSupplierOfferShow.layout = {
    breadcrumbs: [{ title: 'nav.supplier_offers', href: index() }],
};

/**
 * The vendor asked Banij to make this product available again (owner,
 * 2026-12-26): approve it, or refuse it with a reason the vendor is told.
 */
function AvailabilityRequestCard({ offer }: { offer: Offer }) {
    const { t, locale } = useTranslation();
    const [refusing, setRefusing] = useState(false);
    const form = useForm({ decision: 'refuse', reason: '' });

    const refuse = (event: FormEvent) => {
        event.preventDefault();
        form.submit(decideAvailability(offer.id), {
            preserveScroll: true,
            onSuccess: () => setRefusing(false),
        });
    };

    return (
        <SectionCard
            title={t('supplier.admin.offers.availability.title')}
            description={t('supplier.admin.offers.availability.help', {
                date: new Date(
                    offer.availability_requested_at ?? '',
                ).toLocaleDateString(locale),
            })}
            actions={
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setRefusing(true)}
                    >
                        {t('supplier.admin.offers.availability.refuse')}
                    </Button>
                    <Form
                        {...decideAvailability.form(offer.id)}
                        transform={(data) => ({ ...data, decision: 'approve' })}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <SubmitButton processing={processing} size="sm">
                                {t(
                                    'supplier.admin.offers.availability.approve',
                                )}
                            </SubmitButton>
                        )}
                    </Form>
                </div>
            }
        >
            {offer.availability_request_note && (
                <p className="text-sm whitespace-pre-line">
                    {offer.availability_request_note}
                </p>
            )}

            <Dialog open={refusing} onOpenChange={setRefusing}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {t('supplier.admin.offers.availability.refuse')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'supplier.admin.offers.availability.refuse_help',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={refuse} className="grid gap-4">
                        <FormField
                            label={t(
                                'supplier.admin.offers.availability.reason',
                            )}
                            error={form.errors.reason}
                            required
                        >
                            {(field) => (
                                <Textarea
                                    {...field}
                                    rows={3}
                                    value={form.data.reason}
                                    onChange={(e) =>
                                        form.setData('reason', e.target.value)
                                    }
                                    required
                                    placeholder={t('reasons.write')}
                                />
                            )}
                        </FormField>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => setRefusing(false)}
                            >
                                {t('common.actions.cancel')}
                            </Button>
                            <SubmitButton processing={form.processing}>
                                {t('supplier.admin.offers.availability.refuse')}
                            </SubmitButton>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </SectionCard>
    );
}
