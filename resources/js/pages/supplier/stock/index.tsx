import { Boxes } from '@/components/icons';
import { RestrictionNotices } from '@/components/restrictions/restricted-state';
import { Head, Link } from '@inertiajs/react';
import TablePagination from '@/components/data-table/table-pagination';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { show } from '@/routes/supplier/offers';
import type { Paginator } from '@/types';

type Offer = {
    id: string;
    product_name: string;
    available_quantity: number;
    /** Held for Banij's orders: reserved, and committed to an order. */
    reserved_quantity: number;
    is_available: boolean;
    /** Handed over to Banij (D131). */
    supplied_quantity: number;
    pending_update: boolean;
    recent_updates: {
        id: string;
        requested_quantity: number;
        status_label: string;
        decision_note: string | null;
        created_at: string;
    }[];
};

/**
 * The Supplier's own availability. A submission only — the quantity changes
 * once staff approves it, and central warehouse stock is never shown here.
 * Each figure is shown as it stands; a new one is asked for in a pop-up, never
 * in a field left open on the page (2026-12-25).
 */
export default function SupplierStock({
    offers,
}: {
    /** Ten offers at a time. */
    offers: Paginator<Offer>;
}) {
    const { t, locale } = useTranslation();
    const { goToPage } = useTableQuery({ only: ['offers'] });

    return (
        <>
            <Head title={t('supplier.stock.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.stock.title')}
                    description={t('supplier.stock.description')}
                />
                <RestrictionNotices features={['stock_management']} />

                {offers.total === 0 && (
                    <SectionCard>
                        <EmptyState
                            icon={Boxes}
                            title={t('supplier.stock.empty_title')}
                            description={t('supplier.stock.empty_description')}
                        />
                    </SectionCard>
                )}

                {offers.data.map((offer) => (
                    <SectionCard
                        key={offer.id}
                        title={offer.product_name}
                        description={
                            offer.is_available
                                ? undefined
                                : t('supplier.offers.unavailable_help')
                        }
                        actionsInline
                        actions={
                            // Stock is changed on the product's own page (owner, 2026-12-26).
                            <Button variant="outline" size="sm" asChild>
                                <Link href={show(offer.id)}>
                                    {t('supplier.stock.open_product')}
                                </Link>
                            </Button>
                        }
                    >
                        <dl className="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                            {(
                                [
                                    [
                                        'physical',
                                        offer.available_quantity +
                                            offer.reserved_quantity,
                                    ],
                                    ['held', offer.reserved_quantity],
                                    ['available', offer.available_quantity],
                                    ['supplied', offer.supplied_quantity],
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

                        {offer.recent_updates.length > 0 && (
                            <div className="mt-4">
                                <h3 className="text-sm font-semibold">
                                    {t('supplier.stock.recent')}
                                </h3>
                                <ul className="divide-border mt-2 divide-y text-sm">
                                    {offer.recent_updates.map((update) => (
                                        <li
                                            key={update.id}
                                            className="flex flex-wrap justify-between gap-2 py-2"
                                        >
                                            <span>
                                                {update.requested_quantity.toLocaleString(
                                                    locale,
                                                )}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {update.status_label} ·{' '}
                                                {new Date(
                                                    update.created_at,
                                                ).toLocaleDateString(locale)}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </SectionCard>
                ))}

                <TablePagination paginator={offers} onPageChange={goToPage} />
            </PageContainer>
        </>
    );
}
