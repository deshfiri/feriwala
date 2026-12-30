import { Head, Link } from '@inertiajs/react';
import { LifeBuoy, Plus } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import MoreFilters from '@/components/data-table/more-filters';
import { TOOLBAR_SELECT } from '@/components/data-table/toolbar-select';
import DateField from '@/components/forms/date-field';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import {
    PersonAvatar,
    TicketPreview,
    TicketTabs,
    useAgo,
} from '@/components/support/support-ui';
import { Button } from '@/components/ui/button';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { useSupportPaths } from '@/lib/support-paths';
import { index } from '@/routes/support';
import type { Column, Paginator } from '@/types';
import type { SupportOption, SupportTicketRow } from '@/types/support';

type Props = {
    tickets: Paginator<SupportTicketRow>;
    counts: Record<string, number>;
    filters: {
        search: string | null;
        status: string | null;
        category?: string | null;
        priority?: string | null;
        unread?: boolean;
        from?: string | null;
        to?: string | null;
    };
    statuses: SupportOption[];
    categories?: SupportOption[];
    priorities?: SupportOption[];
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
    categories = [],
    priorities = [],
}: Props) {
    const { t, locale } = useTranslation();
    const paths = useSupportPaths();
    const ago = useAgo();
    const { setFilter } = useTableQuery({ only: ['tickets', 'filters'] });
    const filtered = Boolean(
        filters.search ||
        filters.status ||
        filters.category ||
        filters.priority ||
        filters.unread ||
        filters.from ||
        filters.to,
    );
    const pick = (
        key: 'priority' | 'category',
        label: string,
        options: SupportOption[],
        all: string,
    ) => (
        <NativeSelect
            size="sm"
            aria-label={label}
            value={filters[key] ?? ''}
            onChange={(event) =>
                setFilter(key, event.target.value || undefined)
            }
            // "All categories" needs a little more than the others.
            className={cn(TOOLBAR_SELECT, key === 'category' && 'md:min-w-35')}
            data-test={`support-filter-${key}`}
        >
            <option value="">{all}</option>
            {options.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </NativeSelect>
    );

    const columns: Column<SupportTicketRow>[] = [
        {
            key: 'subject',
            header: t('support.columns.ticket'),
            cell: (row) => (
                <div className="min-w-0">
                    <Link
                        href={paths.show(row.id)}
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
                    <TicketPreview row={row} viewer={paths.viewer} />
                    <div className="text-muted-foreground text-xs">
                        <span className="font-mono">{row.reference}</span> ·{' '}
                        {row.category}
                    </div>
                </div>
            ),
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
            cell: (row) =>
                row.assignee ? (
                    <div className="flex min-w-0 items-center gap-2">
                        <PersonAvatar name={row.assignee} staff size="sm" />
                        <span className="truncate text-sm">{row.assignee}</span>
                    </div>
                ) : (
                    <span className="text-muted-foreground text-sm">
                        {t('support.not_assigned_yet')}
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
                <span
                    className="text-sm whitespace-nowrap"
                    title={new Date(row.last_activity_at).toLocaleString(
                        locale,
                        { dateStyle: 'medium', timeStyle: 'short' },
                    )}
                >
                    {ago(row.last_activity_at)}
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
                            <Link href={paths.create()}>
                                <Plus />
                                {t('support.new_ticket')}
                            </Link>
                        </Button>
                    }
                />

                <DataTable
                    board={
                        <TicketTabs
                            label={t('support.columns.status')}
                            items={[
                                {
                                    key: 'all',
                                    label: t('support.tabs.all'),
                                    count: Object.values(counts).reduce(
                                        (sum, count) => sum + count,
                                        0,
                                    ),
                                    active: !filters.status,
                                    onSelect: () =>
                                        setFilter('status', undefined),
                                },
                                ...statuses.map((status) => ({
                                    key: status.value,
                                    label: status.label,
                                    count: counts[status.value] ?? 0,
                                    active: filters.status === status.value,
                                    onSelect: () =>
                                        setFilter('status', status.value),
                                })),
                            ]}
                        />
                    }
                    columns={columns}
                    paginator={tickets}
                    rowKey={(row) => row.id}
                    caption={t('support.title')}
                    searchPlaceholder={t('common.search.tickets')}
                    searchHelp={t('support.search')}
                    onlyReload={['tickets', 'filters']}
                    activeFilters={
                        [
                            filters.status,
                            filters.priority,
                            filters.category,
                            filters.unread,
                            filters.from,
                            filters.to,
                        ].filter(Boolean).length
                    }
                    inlineFilters
                    filters={
                        <>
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
                                className={TOOLBAR_SELECT}
                            >
                                <option value="">
                                    {t('support.all_statuses')}
                                </option>
                                <option value="active">
                                    {t('support.active')}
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
                            {pick(
                                'priority',
                                t('support.fields.priority'),
                                priorities,
                                t('support.all_priorities'),
                            )}
                            {pick(
                                'category',
                                t('support.fields.category'),
                                categories,
                                t('support.all_categories'),
                            )}
                            <label className="flex items-center gap-2 text-sm whitespace-nowrap">
                                <input
                                    type="checkbox"
                                    checked={filters.unread ?? false}
                                    onChange={(event) =>
                                        setFilter(
                                            'unread',
                                            event.target.checked
                                                ? '1'
                                                : undefined,
                                        )
                                    }
                                    className="accent-brand"
                                    data-test="support-filter-unread"
                                />
                                {t('support.unread_only')}
                            </label>
                            <MoreFilters
                                active={
                                    [filters.from, filters.to].filter(Boolean)
                                        .length
                                }
                            >
                                {(['from', 'to'] as const).map((key) => (
                                    <label
                                        key={key}
                                        className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1"
                                    >
                                        <span className="text-muted-foreground">
                                            {t(`support.${key}`)}
                                        </span>
                                        <DateField
                                            className="w-full md:w-40"
                                            value={filters[key] ?? ''}
                                            onChange={(value) =>
                                                setFilter(
                                                    key,
                                                    value || undefined,
                                                )
                                            }
                                            data-test={`support-filter-${key}`}
                                        />
                                    </label>
                                ))}
                            </MoreFilters>
                        </>
                    }
                    renderCard={(row) => (
                        // The whole card opens the ticket, as a list's cards
                        // do: the link's own layer covers the card, edge to
                        // edge (the list pads each card by 16px and 12px).
                        <div className="has-[a:hover]:bg-surface-hover has-[a:active]:bg-surface-hover relative -mx-4 -my-3 space-y-1.5 px-4 py-3 transition-colors">
                            <div className="flex items-start justify-between gap-3">
                                <Link
                                    href={paths.show(row.id)}
                                    className="inline-flex min-w-0 items-center gap-2 text-sm font-medium after:absolute after:inset-0"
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
                            <TicketPreview row={row} viewer={paths.viewer} />
                            <div className="text-muted-foreground text-xs">
                                {row.reference} · {row.category} ·{' '}
                                {ago(row.last_activity_at)}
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
