import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { PackageX, SearchX } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import LineThumb from '@/components/line-thumb';
import MoneyAmount from '@/components/money-amount';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { index, show } from '@/routes/damages';
import type { Column, Paginator } from '@/types';
import type { PartnerDamageRow } from '@/types/cases';

type Option = { value: string; label: string };

type Props = {
    damages: Paginator<PartnerDamageRow>;
    filters: { search: string; status: string | null; cause: string | null };
    /** Only the statuses the Partner's own items are in. */
    statuses: Option[];
    causes: Option[];
};

/** Where a damage stands, as a tone: closed, on its way, refused, or still open. */
const statusTone = (status: string): StatusTone => {
    switch (status) {
        case 'finalized':
        case 'received_by_partner':
            return 'success';
        case 'dispatch_requested':
        case 'dispatched':
            return 'info';
        case 'rejected':
            return 'danger';
        default:
            return 'warning';
    }
};

/**
 * `My Products > My Damages` (D35): the damaged items the Partner bears the loss
 * for, in Banij's own list — search, filters, a table on a computer and a card
 * per item on a phone.
 *
 * Each says what it is, which order it came from, what it cost them, where the
 * item is now and where its delivery request stands. Only the Partner's own, and
 * only the ones they bear — a damage that was Banij's fault is not here at all.
 */
export default function MyDamages({
    damages,
    filters,
    statuses,
    causes,
}: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: ['damages', 'filters'] });
    const filtered =
        filters.search !== '' ||
        filters.status !== null ||
        filters.cause !== null;

    const loss = (damage: PartnerDamageRow) =>
        damage.approved_loss ? (
            <MoneyAmount amount={damage.approved_loss} direction="debit" />
        ) : (
            '—'
        );

    const columns: Column<PartnerDamageRow>[] = [
        {
            key: 'item',
            header: t('damages.summary'),
            alwaysVisible: true,
            cell: (damage) => <Item damage={damage} />,
        },
        {
            key: 'order',
            header: t('damages.order'),
            priority: 'secondary',
            cell: (damage) => (
                <span className="font-mono text-sm whitespace-nowrap">
                    {damage.order_number}
                </span>
            ),
        },
        {
            key: 'cause',
            header: t('damages.cause'),
            priority: 'secondary',
            cell: (damage) => damage.cause_label ?? '—',
        },
        {
            key: 'storage',
            header: t('damages.storage'),
            priority: 'secondary',
            cell: (damage) =>
                t(`damages.storage_states.${damage.storage_state}`),
        },
        {
            key: 'delivery',
            header: t('damages.delivery'),
            priority: 'secondary',
            cell: (damage) =>
                t(`damages.delivery_states.${damage.delivery_state}`),
        },
        {
            key: 'loss',
            header: t('damages.loss'),
            align: 'end',
            cell: (damage) => (
                <span className="whitespace-nowrap">{loss(damage)}</span>
            ),
        },
        {
            key: 'status',
            header: t('damages.status'),
            align: 'end',
            alwaysVisible: true,
            cell: (damage) => (
                <StatusPill
                    tone={statusTone(damage.status)}
                    label={damage.status_label}
                />
            ),
        },
    ];

    return (
        <>
            <Head title={t('damages.title')} />

            <PageContainer>
                <PageHeader
                    title={t('damages.title')}
                    description={t('damages.description')}
                />

                <DataTable
                    columns={columns}
                    paginator={damages}
                    rowKey={(damage) => damage.id}
                    caption={t('damages.title')}
                    searchPlaceholder={t('common.search.damages')}
                    searchHelp={t('damages.search')}
                    onlyReload={['damages', 'filters']}
                    activeFilters={
                        (filters.status !== null ? 1 : 0) +
                        (filters.cause !== null ? 1 : 0)
                    }
                    filters={
                        <>
                            <NativeSelect
                                size="sm"
                                aria-label={t('damages.status')}
                                value={filters.status ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'status',
                                        event.target.value || undefined,
                                    )
                                }
                                className="sm:w-44"
                            >
                                <option value="">
                                    {t('damages.all_statuses')}
                                </option>
                                {statuses.map((status) => (
                                    <option
                                        key={status.value}
                                        value={status.value}
                                    >
                                        {status.label}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                size="sm"
                                aria-label={t('damages.cause')}
                                value={filters.cause ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'cause',
                                        event.target.value || undefined,
                                    )
                                }
                                className="sm:w-48"
                            >
                                <option value="">
                                    {t('damages.all_causes')}
                                </option>
                                {causes.map((cause) => (
                                    <option
                                        key={cause.value}
                                        value={cause.value}
                                    >
                                        {cause.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </>
                    }
                    renderCard={(damage) => (
                        <article
                            aria-label={damage.reference}
                            className="space-y-3"
                        >
                            <div className="flex items-start justify-between gap-3">
                                <Item damage={damage} />
                                <StatusPill
                                    tone={statusTone(damage.status)}
                                    label={damage.status_label}
                                />
                            </div>
                            <dl className="space-y-1.5">
                                <Fact
                                    label={t('damages.order')}
                                    value={
                                        <span className="font-mono">
                                            {damage.order_number}
                                        </span>
                                    }
                                />
                                <Fact
                                    label={t('damages.cause')}
                                    value={damage.cause_label ?? '—'}
                                />
                                <Fact
                                    label={t('damages.loss')}
                                    value={loss(damage)}
                                />
                                <Fact
                                    label={t('damages.storage')}
                                    value={t(
                                        `damages.storage_states.${damage.storage_state}`,
                                    )}
                                />
                                <Fact
                                    label={t('damages.delivery')}
                                    value={t(
                                        `damages.delivery_states.${damage.delivery_state}`,
                                    )}
                                />
                                <Fact
                                    label={t('damages.updated')}
                                    value={new Date(
                                        damage.updated_at,
                                    ).toLocaleDateString(locale)}
                                />
                            </dl>
                        </article>
                    )}
                    emptyState={
                        <EmptyState
                            icon={filtered ? SearchX : PackageX}
                            title={t(
                                filtered
                                    ? 'damages.no_matches'
                                    : 'damages.empty',
                            )}
                            description={t(
                                filtered
                                    ? 'damages.no_matches_help'
                                    : 'damages.empty_help',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

MyDamages.layout = {
    breadcrumbs: [{ title: 'nav.my_damages', href: index() }],
};

/** The damaged item: its photo, its reference (the way in) and what it is. */
function Item({ damage }: { damage: PartnerDamageRow }) {
    const { t } = useTranslation();

    return (
        <div className="flex min-w-0 items-start gap-3">
            {damage.image ? (
                <img
                    src={damage.image.url}
                    alt={damage.image.alt ?? damage.product.name}
                    loading="lazy"
                    className="size-12 shrink-0 rounded-lg border object-cover"
                />
            ) : (
                <LineThumb name={damage.product.name} />
            )}
            <div className="min-w-0">
                <Link
                    href={show(damage.id)}
                    className="block truncate font-mono text-sm font-medium underline-offset-4 hover:underline"
                >
                    {damage.reference}
                </Link>
                <div className="truncate text-sm">{damage.product.name}</div>
                <div className="text-muted-foreground truncate text-sm">
                    {damage.product.variation
                        ? `${damage.product.variation} · `
                        : ''}
                    {t('cases.quantity_short', {
                        count: String(damage.quantity),
                    })}
                </div>
            </div>
        </div>
    );
}

/** One labelled line of a phone card, as the table's own cards set them. */
function Fact({ label, value }: { label: string; value: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-4">
            <dt className="text-muted-foreground text-sm">{label}</dt>
            <dd className="text-right text-sm break-words">{value}</dd>
        </div>
    );
}
