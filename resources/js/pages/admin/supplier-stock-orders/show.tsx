import { Head, Link } from '@inertiajs/react';
import SupplierStockOrderController from '@/actions/App/Http/Controllers/Admin/SupplierStockOrderController';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import type { StatusTone } from '@/lib/status';
import FulfilmentCommitmentPanel, {
    type FulfilmentCommitment,
} from '@/pages/admin/orders/fulfilment-commitment-panel';
import { show as payable } from '@/routes/admin/supplier-payables';
import { index } from '@/routes/admin/supplier-stock-orders';

type StockOrder = {
    id: string;
    reference: string;
    supplier: string;
    product_name: string;
    variant: string | null;
    quantity: number;
    warehouse: string | null;
    rate: Money | null;
    total: Money | null;
    status_label: string;
    status_tone: StatusTone;
    created_at: string | null;
    requested_by: string | null;
    payable_id: string | null;
    commitment: FulfilmentCommitment;
};

/**
 * One stock order Banij placed with a vendor (D131): what, how many, for which
 * warehouse and at what rate, and the same vendor order panel the order page
 * uses, for the pickup instructions, the collection and Banij's check.
 */
export default function AdminSupplierStockOrderShow({
    order,
}: {
    order: StockOrder;
}) {
    const { t, locale } = useTranslation();
    const urls = {
        advance: SupplierStockOrderController.advance.url(order.id),
        check: SupplierStockOrderController.check.url(order.id),
        pickup: SupplierStockOrderController.pickup.url(order.id),
    };

    return (
        <>
            <Head title={order.reference} />

            <PageContainer>
                <PageHeader
                    title={`${order.product_name}${order.variant ? ` · ${order.variant}` : ''}`}
                    description={`${order.reference} · ${order.supplier}`}
                    back={{
                        href: index(),
                        label: t('supplier.admin.stock_orders.title'),
                    }}
                    actions={
                        <>
                            {order.payable_id && (
                                <Button variant="outline" asChild>
                                    <Link href={payable(order.payable_id)}>
                                        {t(
                                            'supplier.admin.stock_orders.payable',
                                        )}
                                    </Link>
                                </Button>
                            )}
                            <StatusPill
                                tone={order.status_tone}
                                label={order.status_label}
                            />
                        </>
                    }
                />

                <SectionCard title={t('supplier.admin.stock_orders.details')}>
                    <dl className="grid gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.admin.stock_orders.quantity')}
                            </dt>
                            <dd>{order.quantity.toLocaleString(locale)}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.admin.stock_orders.warehouse')}
                            </dt>
                            <dd>{order.warehouse ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.admin.stock_orders.requested_by')}
                            </dt>
                            <dd>
                                {order.requested_by ?? '—'}
                                {order.created_at &&
                                    ` · ${new Date(order.created_at).toLocaleDateString(locale)}`}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.admin.stock_orders.rate')}
                            </dt>
                            <dd>
                                {order.rate ? (
                                    <MoneyAmount amount={order.rate} />
                                ) : (
                                    '—'
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground text-xs">
                                {t('supplier.admin.stock_orders.columns.total')}
                            </dt>
                            <dd>
                                {order.total ? (
                                    <MoneyAmount
                                        amount={order.total}
                                        size="large"
                                    />
                                ) : (
                                    '—'
                                )}
                            </dd>
                        </div>
                    </dl>
                </SectionCard>

                <FulfilmentCommitmentPanel
                    urls={urls}
                    commitment={order.commitment}
                />
            </PageContainer>
        </>
    );
}

AdminSupplierStockOrderShow.layout = {
    breadcrumbs: [{ title: 'nav.supplier_stock_orders', href: index() }],
};
