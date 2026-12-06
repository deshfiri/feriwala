import { Head, Link } from '@inertiajs/react';
import { LifeBuoy, Plus } from 'lucide-react';
import DataTable from '@/components/data-table/data-table';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { create, index, show } from '@/routes/support';
import type { Column, Paginator } from '@/types';
import type { SupportOption, SupportTicketRow } from '@/types/support';

type Props = {
    tickets: Paginator<SupportTicketRow>;
    counts: Record<string, number>;
    filters: { search: string | null; status: string | null };
    statuses: SupportOption[];
};

/**
 * A partner's support tickets with Banij: the counts by status, then every
 * ticket of their own business, newest activity first. A dot marks one with a
 * reply they have not opened yet.
 */
export default function SupportIndex({
    tickets,
    counts,
    filters,
    statuses,
}: Props) {
    const { t, locale } = useTranslation();
    const { setFilter } = useTableQuery({ only: ['tickets', 'filters'] });
    const filtered = Boolean(filters.search || filters.status);

    const columns: Column<SupportTicketRow>[] = [
        {
            key: 'subject',
            header: t('support.columns.ticket'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={show(row.id)}
                        className="inline-flex items-center gap-2 font-medium underline-offset-4 hover:underline"
                    >
                        {row.unread && (
                            <span
                                className="bg-brand size-2 shrink-0 rounded-full"
                                aria-label={t('support.unread')}
                            />
                        )}
                        <span className="truncate">{row.subject}</span>
                    </Link>
                    <div className="text-muted-foreground font-mono text-xs">
                        {row.reference}
                    </div>
                </div>
            ),
        },
        {
            key: 'category',
            header: t('support.columns.category'),
            priority: 'secondary',
            cell: (row) => <span className="text-sm">{row.category}</span>,
        },
        {
            key: 'status',
            header: t('support.columns.status'),
            cell: (row) => (
                <StatusPill tone={row.status_tone} label={row.status_label} />
            ),
        },
        {
            key: 'assignee',
            header: t('support.columns.agent'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-sm">
                    {row.assignee ?? t('support.not_assigned_yet')}
                </span>
            ),
        },
        {
            key: 'created',
            header: t('support.columns.created'),
            priority: 'secondary',
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {new Date(row.created_at).toLocaleDateString(locale)}
                </span>
            ),
        },
        {
            key: 'activity',
            header: t('support.columns.last_reply'),
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {new Date(row.last_activity_at).toLocaleString(locale, {
                        dateStyle: 'medium',
                        timeStyle: 'short',
                    })}
                </span>
            ),
        },
    ];

    return (
        <>
            <Head title={t('support.title')} />

            <PageContainer>
                <PageHeader
                    title={t('support.title')}
                    description={t('support.description')}
                    actions={
                        <Button asChild>
                            <Link href={create()}>
                                <Plus />
                                {t('support.new_ticket')}
                            </Link>
                        </Button>
                    }
                />

                <StatCardGrid>
                    {statuses.map((status) => (
                        <button
                            key={status.value}
                            type="button"
                            onClick={() =>
                                setFilter(
                                    'status',
                                    filters.status === status.value
                                        ? undefined
                                        : status.value,
                                )
                            }
                            className="text-left"
                            aria-pressed={filters.status === status.value}
                        >
                            <StatCard
                                size="compact"
                                label={status.label}
                                value={String(counts[status.value] ?? 0)}
                            />
                        </button>
                    ))}
                </StatCardGrid>

                <DataTable
                    columns={columns}
                    paginator={tickets}
                    rowKey={(row) => row.id}
                    caption={t('support.title')}
                    searchPlaceholder={t('support.search')}
                    onlyReload={['tickets', 'filters']}
                    filters={
                        <NativeSelect
                            size="sm"
                            aria-label={t('support.columns.status')}
                            value={filters.status ?? ''}
                            onChange={(event) =>
                                setFilter(
                                    'status',
                                    event.target.value || undefined,
                                )
                            }
                            className="sm:w-48"
                        >
                            <option value="">
                                {t('support.all_statuses')}
                            </option>
                            <option value="active">
                                {t('support.active')}
                            </option>
                            {statuses.map((status) => (
                                <option key={status.value} value={status.value}>
                                    {status.label}
                                </option>
                            ))}
                        </NativeSelect>
                    }
                    renderCard={(row) => (
                        <div className="space-y-1.5">
                            <div className="flex items-start justify-between gap-3">
                                <Link
                                    href={show(row.id)}
                                    className="inline-flex min-w-0 items-center gap-2 font-medium"
                                >
                                    {row.unread && (
                                        <span
                                            className="bg-brand size-2 shrink-0 rounded-full"
                                            aria-label={t('support.unread')}
                                        />
                                    )}
                                    <span className="truncate">
                                        {row.subject}
                                    </span>
                                </Link>
                                <StatusPill
                                    tone={row.status_tone}
                                    label={row.status_label}
                                />
                            </div>
                            <div className="text-muted-foreground text-xs">
                                {row.reference} · {row.category}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={LifeBuoy}
                            title={t(
                                filtered
                                    ? 'support.no_matches'
                                    : 'support.empty',
                            )}
                            description={t(
                                filtered
                                    ? 'support.no_matches_help'
                                    : 'support.empty_help',
                            )}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

SupportIndex.layout = {
    breadcrumbs: [{ title: 'nav.support', href: index() }],
};
