import { Head, Link } from '@inertiajs/react';
import { LifeBuoy, PenLine, Settings } from 'lucide-react';
import DataTable from '@/components/data-table/data-table';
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
import { index, show } from '@/routes/admin/support';
import { index as settings } from '@/routes/admin/support/settings';
import { edit as signature } from '@/routes/admin/support/signature';
import type { Column, Paginator } from '@/types';
import type { SupportOption, SupportTicketRow } from '@/types/support';

type Filters = {
    search: string | null;
    status: string | null;
    category: string | null;
    department: string | null;
    assignee: string | null;
    priority: string | null;
    unread: boolean;
    from: string | null;
    to: string | null;
    sort: 'activity' | 'created';
};

type Props = {
    tickets: Paginator<SupportTicketRow>;
    counts: Record<string, number>;
    filters: Filters;
    options: {
        statuses: SupportOption[];
        priorities: SupportOption[];
        categories: SupportOption[];
        departments: SupportOption[];
        agents: SupportOption[];
    };
    can: { settings: boolean; signature: boolean };
};

/**
 * Banij's support queue: the tickets this person may see — their departments'
 * and their own, or every one for a supervisor — with the counts that matter
 * and the filters to find one.
 */
export default function AdminSupportIndex({
    tickets,
    counts,
    filters,
    options,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const ago = useAgo();
    const { setFilter } = useTableQuery({
        only: ['tickets', 'filters', 'counts'],
    });

    const select = (
        key: keyof Filters,
        label: string,
        choices: SupportOption[],
        allLabel: string,
        extra: SupportOption[] = [],
    ) => (
        <NativeSelect
            size="sm"
            aria-label={label}
            value={(filters[key] as string | null) ?? ''}
            onChange={(event) =>
                setFilter(key, event.target.value || undefined)
            }
            className="sm:w-40"
        >
            <option value="">{allLabel}</option>
            {[...extra, ...choices].map((choice) => (
                <option key={choice.value} value={choice.value}>
                    {choice.label}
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
                    <TicketPreview row={row} viewer="staff" />
                    <div className="text-muted-foreground text-xs">
                        <span className="font-mono">{row.reference}</span> ·{' '}
                        {row.category}
                    </div>
                </div>
            ),
        },
        {
            key: 'partner',
            header: t('support.partner'),
            cell: (row) => (
                <div className="flex min-w-0 items-center gap-2">
                    <PersonAvatar name={row.partner ?? ''} size="sm" />
                    <span className="truncate text-sm">{row.partner}</span>
                </div>
            ),
        },
        {
            key: 'status',
            header: t('support.columns.status'),
            cell: (row) => (
                <div className="flex flex-wrap gap-1">
                    <StatusPill
                        tone={row.status_tone}
                        label={row.status_label}
                    />
                    {row.priority && row.priority !== 'normal' && (
                        <StatusPill
                            tone={row.priority_tone ?? 'neutral'}
                            label={row.priority_label ?? row.priority}
                        />
                    )}
                </div>
            ),
        },
        {
            key: 'assignee',
            header: t('support.columns.agent'),
            priority: 'secondary',
            cell: (row) => (
                <div className="flex min-w-0 items-center gap-2">
                    {row.assignee && (
                        <PersonAvatar name={row.assignee} staff size="sm" />
                    )}
                    <div className="grid min-w-0">
                        <span
                            className={
                                row.assignee
                                    ? 'truncate text-sm'
                                    : 'text-muted-foreground text-sm'
                            }
                        >
                            {row.assignee ?? t('support.unassigned')}
                        </span>
                        <span className="text-muted-foreground truncate text-xs">
                            {row.department ?? t('support.no_department')}
                        </span>
                    </div>
                </div>
            ),
        },
        {
            key: 'activity',
            header: t('support.columns.last_activity'),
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

    const isActive = (filter: Partial<Filters>) =>
        Object.entries(filter).every(
            ([key, value]) => filters[key as keyof Filters] === value,
        );

    const summary: { key: string; label: string; filter: Partial<Filters> }[] =
        [
            ...options.statuses.map((status) => ({
                key: status.value,
                label: status.label,
                filter: { status: status.value },
            })),
            {
                key: 'unassigned',
                label: t('support.unassigned'),
                filter: { assignee: 'none', status: 'active' },
            },
            {
                key: 'mine',
                label: t('support.assigned_to_me'),
                filter: { assignee: 'me', status: 'active' },
            },
        ];

    return (
        <>
            <Head title={t('nav.support_tickets')} />

            <PageContainer>
                <PageHeader
                    title={t('nav.support_tickets')}
                    description={t('support.admin_description')}
                    actions={
                        (can.signature || can.settings) && (
                            <>
                                {can.signature && (
                                    <Button variant="outline" asChild>
                                        <Link href={signature()}>
                                            <PenLine />
                                            {t('support.signatures.my_link')}
                                        </Link>
                                    </Button>
                                )}
                                {can.settings && (
                                    <Button variant="outline" asChild>
                                        <Link href={settings()}>
                                            <Settings />
                                            {t('nav.support_settings')}
                                        </Link>
                                    </Button>
                                )}
                            </>
                        )
                    }
                />

                <TicketTabs
                    label={t('support.columns.status')}
                    items={[
                        {
                            key: 'all',
                            label: t('support.tabs.all'),
                            count: options.statuses.reduce(
                                (sum, status) =>
                                    sum + (counts[status.value] ?? 0),
                                0,
                            ),
                            active: !filters.status && !filters.assignee,
                            href: index().url,
                        },
                        ...summary.map((item) => ({
                            key: item.key,
                            label: item.label,
                            count: counts[item.key] ?? 0,
                            active: isActive(item.filter),
                            href: index({
                                query: item.filter as Record<string, string>,
                            }).url,
                        })),
                    ]}
                />

                <DataTable
                    columns={columns}
                    paginator={tickets}
                    rowKey={(row) => row.id}
                    caption={t('nav.support_tickets')}
                    searchPlaceholder={t('support.admin_search')}
                    onlyReload={['tickets', 'filters', 'counts']}
                    activeFilters={
                        [
                            filters.status,
                            filters.priority,
                            filters.category,
                            filters.department,
                            filters.assignee,
                            filters.unread,
                        ].filter(Boolean).length
                    }
                    filters={
                        <div className="flex flex-wrap gap-2">
                            {select(
                                'status',
                                t('support.columns.status'),
                                options.statuses,
                                t('support.all_statuses'),
                                [
                                    {
                                        value: 'active',
                                        label: t('support.active'),
                                    },
                                ],
                            )}
                            {select(
                                'priority',
                                t('support.fields.priority'),
                                options.priorities,
                                t('support.all_priorities'),
                            )}
                            {select(
                                'category',
                                t('support.fields.category'),
                                options.categories,
                                t('support.all_categories'),
                            )}
                            {select(
                                'department',
                                t('support.fields.department'),
                                options.departments,
                                t('support.all_departments'),
                                [
                                    {
                                        value: 'none',
                                        label: t('support.no_department'),
                                    },
                                ],
                            )}
                            {select(
                                'assignee',
                                t('support.columns.agent'),
                                options.agents,
                                t('support.all_agents'),
                                [
                                    {
                                        value: 'me',
                                        label: t('support.assigned_to_me'),
                                    },
                                    {
                                        value: 'none',
                                        label: t('support.unassigned'),
                                    },
                                ],
                            )}
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={filters.unread}
                                    onChange={(event) =>
                                        setFilter(
                                            'unread',
                                            event.target.checked
                                                ? '1'
                                                : undefined,
                                        )
                                    }
                                    className="accent-brand"
                                />
                                {t('support.unread_only')}
                            </label>
                            <NativeSelect
                                size="sm"
                                aria-label={t('support.sort')}
                                value={filters.sort}
                                onChange={(event) =>
                                    setFilter(
                                        'sort',
                                        event.target.value === 'created'
                                            ? 'created'
                                            : undefined,
                                    )
                                }
                                className="sm:w-44"
                            >
                                <option value="activity">
                                    {t('support.sort_activity')}
                                </option>
                                <option value="created">
                                    {t('support.sort_created')}
                                </option>
                            </NativeSelect>
                        </div>
                    }
                    renderCard={(row) => (
                        // The whole card opens the ticket, as a list's cards
                        // do: the link's own layer covers the card, edge to
                        // edge (the list pads each card by 16px and 12px).
                        <div className="has-[a:hover]:bg-surface-hover has-[a:active]:bg-surface-hover relative -mx-4 -my-3 space-y-1.5 px-4 py-3 transition-colors">
                            <div className="flex items-start justify-between gap-3">
                                <Link
                                    href={show(row.id)}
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
                            <TicketPreview row={row} viewer="staff" />
                            <div className="text-muted-foreground text-xs">
                                {row.reference} · {row.partner} ·{' '}
                                {row.assignee ?? t('support.unassigned')} ·{' '}
                                {ago(row.last_activity_at)}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <EmptyState
                            icon={LifeBuoy}
                            title={t('support.admin_empty')}
                            description={t('support.admin_empty_help')}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

AdminSupportIndex.layout = {
    breadcrumbs: [{ title: 'nav.support_tickets', href: index() }],
};
