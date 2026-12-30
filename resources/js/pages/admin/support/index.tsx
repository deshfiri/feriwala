import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { LifeBuoy, PenLine, Settings } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import NativeSelect from '@/components/forms/native-select';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import {
    PersonAvatar,
    TicketPreview,
    TicketTabs,
    useAgo,
} from '@/components/support/support-ui';
import TicketBulkActions from '@/components/support/ticket-bulk-actions';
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

/** Waited longer than a day: the waiting time is drawn as a warning. */
const DAY = 86_400_000;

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
    const [selected, setSelected] = useState<Set<string | number>>(new Set());

    // How long the partner has waited for our reply: "45 min", "3 h", "2 d".
    const waited = (since: string) => {
        const minutes = Math.max(
            1,
            Math.floor((Date.now() - new Date(since).getTime()) / 60_000),
        );

        return minutes < 60
            ? t('support.waiting.minutes', { count: minutes })
            : minutes < 1440
              ? t('support.waiting.hours', { count: Math.floor(minutes / 60) })
              : t('support.waiting.days', {
                    count: Math.floor(minutes / 1440),
                });
    };

    const select = (
        key: keyof Filters,
        label: string,
        choices: SupportOption[],
        allLabel: string,
        extra: SupportOption[] = [],
        width = 'md:max-w-36 md:min-w-28 md:flex-1',
    ) => (
        <NativeSelect
            size="sm"
            className={width}
            aria-label={label}
            value={(filters[key] as string | null) ?? ''}
            onChange={(event) =>
                setFilter(key, event.target.value || undefined)
            }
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
                // Bounded, so a long subject or reply shortens with "…" and the
                // table fits the card: the last column is never cut off.
                <div className="max-w-[16rem] min-w-0 2xl:max-w-[34rem]">
                    <Link
                        href={show(row.id)}
                        className="flex max-w-full items-center gap-2 font-medium underline-offset-4 hover:underline"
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
                <div className="flex max-w-40 min-w-0 items-center gap-2 2xl:max-w-60">
                    <PersonAvatar name={row.partner ?? ''} size="sm" />
                    <span
                        className="truncate text-sm"
                        title={row.partner ?? undefined}
                    >
                        {row.partner}
                    </span>
                    {/* A vendor's ticket says so (D137). */}
                    {row.customer_kind === 'vendor' && (
                        <StatusPill
                            tone="neutral"
                            label={t('support.partner_panel.vendor')}
                        />
                    )}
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
            key: 'priority',
            header: t('support.columns.priority'),
            priority: 'secondary',
            cell: (row) =>
                row.priority ? (
                    <StatusPill
                        tone={row.priority_tone ?? 'neutral'}
                        label={row.priority_label ?? row.priority}
                    />
                ) : null,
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
                <div className="grid">
                    <span
                        className="text-sm whitespace-nowrap"
                        title={new Date(row.last_activity_at).toLocaleString(
                            locale,
                            { dateStyle: 'medium', timeStyle: 'short' },
                        )}
                    >
                        {ago(row.last_activity_at)}
                    </span>
                    {/* How long the partner has waited for our reply. */}
                    {row.waiting_since && (
                        <span
                            className={
                                Date.now() -
                                    new Date(row.waiting_since).getTime() >
                                DAY
                                    ? 'text-warning text-xs font-medium whitespace-nowrap'
                                    : 'text-muted-foreground text-xs whitespace-nowrap'
                            }
                            title={t('support.waiting.title')}
                            data-test="ticket-waiting"
                        >
                            {t('support.waiting.label', {
                                time: waited(row.waiting_since),
                            })}
                        </span>
                    )}
                </div>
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

                <DataTable
                    board={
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
                                    active:
                                        !filters.status && !filters.assignee,
                                    href: index().url,
                                },
                                ...summary.map((item) => ({
                                    key: item.key,
                                    label: item.label,
                                    count: counts[item.key] ?? 0,
                                    active: isActive(item.filter),
                                    href: index({
                                        query: item.filter as Record<
                                            string,
                                            string
                                        >,
                                    }).url,
                                })),
                            ]}
                        />
                    }
                    columns={columns}
                    paginator={tickets}
                    rowKey={(row) => row.id}
                    selection={{ selected, onChange: setSelected }}
                    inlineFilters
                    bulkActions={(ids) => (
                        <TicketBulkActions
                            ids={[...ids].map(String)}
                            statuses={options.statuses}
                            agents={options.agents}
                            priorities={options.priorities}
                            onDone={() => setSelected(new Set())}
                        />
                    )}
                    caption={t('nav.support_tickets')}
                    searchPlaceholder={t('common.search.tickets')}
                    searchHelp={t('support.admin_search')}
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
                        <>
                            {select(
                                'status',
                                t('support.columns.status'),
                                options.statuses,
                                t('support.filter.status'),
                                [
                                    {
                                        value: 'active',
                                        label: t('support.active'),
                                    },
                                ],
                                'md:max-w-32 md:min-w-23.5 md:flex-1',
                            )}
                            {select(
                                'priority',
                                t('support.fields.priority'),
                                options.priorities,
                                t('support.filter.priority'),
                                [],
                                'md:max-w-32 md:min-w-24.5 md:flex-1',
                            )}
                            {select(
                                'category',
                                t('support.fields.category'),
                                options.categories,
                                t('support.filter.category'),
                                [],
                                'md:max-w-36 md:min-w-29 md:flex-1',
                            )}
                            {select(
                                'department',
                                t('support.fields.department'),
                                options.departments,
                                t('support.filter.department'),
                                [
                                    {
                                        value: 'none',
                                        label: t('support.no_department'),
                                    },
                                ],
                                'md:max-w-40 md:min-w-34 md:flex-1',
                            )}
                            {select(
                                'assignee',
                                t('support.columns.agent'),
                                options.agents,
                                t('support.filter.agent'),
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
                                'md:max-w-28 md:min-w-23 md:flex-1',
                            )}
                            <label className="flex items-center gap-2 text-sm whitespace-nowrap">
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
                                {t('support.filter.unread')}
                            </label>
                            <NativeSelect
                                size="sm"
                                className="md:max-w-32 md:min-w-24.5 md:flex-1"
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
                            >
                                <option value="activity">
                                    {t('support.filter.sort_activity')}
                                </option>
                                <option value="created">
                                    {t('support.filter.sort_created')}
                                </option>
                            </NativeSelect>
                        </>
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
                                {row.reference} · {row.partner}
                                {row.customer_kind === 'vendor' &&
                                    ` (${t('support.partner_panel.vendor')})`}{' '}
                                · {row.assignee ?? t('support.unassigned')} ·{' '}
                                {ago(row.last_activity_at)}
                            </div>
                        </div>
                    )}
                    emptyState={
                        <ListEmptyState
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
