import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    BadgeCheck,
    Ban,
    Check,
    ClipboardCheck,
    Factory,
    FileClock,
    FileText,
    Lock,
    ShieldQuestion,
    Users,
} from '@/components/icons';
import ListBoard, { BoardTiles } from '@/components/list-board';
import ConfirmButton from '@/components/confirm/confirm-button';
import MoreFilters from '@/components/data-table/more-filters';
import { TOOLBAR_SELECT } from '@/components/data-table/toolbar-select';
import DateField from '@/components/forms/date-field';
import StatCard, { StatCardGrid } from '@/components/stat-card';
import ManagedSupplierController from '@/actions/App/Http/Controllers/Admin/ManagedSupplierController';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import EmptyState from '@/components/states/empty-state';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import PagedList from '@/components/paged-list';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { create, index, show } from '@/routes/admin/suppliers';
import type { Column, Paginator } from '@/types';

const ALL = 'all';
const RELOAD_PROPS = ['suppliers'];

type Row = {
    id: string;
    reference: string;
    business_name: string;
    business_type: string | null;
    contact_person_name: string;
    email: string;
    mobile: string;
    email_verified: boolean;
    mobile_verified: boolean;
    kyc_status: string | null;
    kyc_status_label: string | null;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    /** Features staff have restricted (D137). */
    restrictions_in_force?: number;
    submitted_at: string | null;
    created_at: string | null;
};

type Draft = {
    id: string;
    business_name: string | null;
    contact_person_name: string | null;
    updated_at: string;
    updated_by: string | null;
};

type Option = { value: string; label: string };

type Stats = {
    total: number;
    active: number;
    pending_verification: number;
    pending_kyc: number;
    under_review: number;
    awaiting_approval: number;
    /** Under review and awaiting approval together: one card. */
    in_review: number;
    suspended: number;
    rejected: number;
    expiring_documents: number;
};

/**
 * The Supplier workspace: counts across the top (each one a filter), the
 * list with search and filters, and the registrations staff started and
 * have not finished.
 */
export default function AdminSuppliersIndex({
    suppliers,
    statuses,
    kyc_statuses = [],
    business_types = [],
    stats,
    drafts = [],
    can_create = false,
}: {
    suppliers: Paginator<Row>;
    statuses: Option[];
    kyc_statuses?: Option[];
    business_types?: Option[];
    stats?: Stats;
    drafts?: Draft[];
    can_create?: boolean;
}) {
    const { t, locale } = useTranslation();
    const permissions = usePage().props.permissions ?? {};
    const { getFilter, setFilter } = useTableQuery({ only: RELOAD_PROPS });
    const showingDrafts = getFilter('view') === 'drafts';

    // A count is a shortcut to the list it counts.
    const only = (filters: Record<string, string | undefined>) =>
        router.get(index().url, filters as Record<string, string>, {
            preserveState: true,
            preserveScroll: true,
        });

    const cards: {
        key: keyof Stats;
        icon: typeof Users;
        tone?: 'neutral' | 'success' | 'warning' | 'danger' | 'info';
        filters: Record<string, string>;
    }[] = [
        {
            key: 'active',
            icon: BadgeCheck,
            tone: 'success',
            filters: { status: 'approved' },
        },
        {
            key: 'pending_verification',
            icon: ShieldQuestion,
            tone: 'info',
            filters: { status: 'verification_pending' },
        },
        {
            key: 'pending_kyc',
            icon: FileText,
            tone: 'info',
            filters: { status: 'kyc_pending' },
        },
        {
            key: 'in_review',
            icon: ClipboardCheck,
            tone: 'warning',
            filters: { status: 'in_review' },
        },
        {
            key: 'suspended',
            icon: Ban,
            tone: 'danger',
            filters: { status: 'suspended' },
        },
        {
            key: 'rejected',
            icon: Ban,
            tone: 'danger',
            filters: { status: 'rejected' },
        },
        {
            key: 'expiring_documents',
            icon: FileClock,
            tone: 'warning',
            filters: { expiring: '1' },
        },
    ];

    const filterSelect = (
        key: string,
        label: string,
        options: Option[],
        allLabel: string,
        width = TOOLBAR_SELECT,
    ) => (
        <Select
            value={getFilter(key) ?? ALL}
            onValueChange={(value) =>
                setFilter(key, value === ALL ? undefined : value)
            }
        >
            <SelectTrigger size="sm" className={width} aria-label={label}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={ALL}>{allLabel}</SelectItem>
                {options.map((option) => (
                    <SelectItem key={option.value} value={option.value}>
                        {option.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    const yesNo: Option[] = [
        { value: 'yes', label: t('supplier.dashboard_admin.verified') },
        { value: 'no', label: t('supplier.dashboard_admin.not_verified') },
    ];

    const columns: Column<Row>[] = [
        {
            key: 'business',
            card: 'title',
            header: t('supplier.admin.suppliers.columns.business'),
            cell: (row) => (
                // In the table a very long name ends in an ellipsis rather
                // than pushing the status after it out of view.
                <div className="min-w-0 md:max-w-64 2xl:max-w-none">
                    <div className="truncate font-medium">
                        {row.business_name}
                    </div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.reference}
                        {row.business_type ? ` · ${row.business_type}` : ''}
                    </div>
                </div>
            ),
        },
        {
            key: 'contact',
            card: 'field',
            header: t('supplier.admin.suppliers.columns.contact'),
            priority: 'secondary',
            cell: (row) => (
                <div className="min-w-0">
                    <div className="truncate">{row.contact_person_name}</div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.email}
                        {row.email_verified && (
                            <Check
                                className="ml-1 inline size-3"
                                aria-label={t('accounts.verified')}
                            />
                        )}
                    </div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.mobile}
                        {row.mobile_verified && (
                            <Check
                                className="ml-1 inline size-3"
                                aria-label={t('accounts.verified')}
                            />
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'kyc',
            card: 'field',
            header: t('supplier.dashboard_admin.kyc'),
            priority: 'secondary',
            cell: (row) => row.kyc_status_label ?? '—',
        },
        {
            key: 'created_at',
            card: 'field',
            header: t('supplier.dashboard_admin.registered'),
            sortable: true,
            cell: (row) =>
                row.created_at
                    ? new Date(row.created_at).toLocaleDateString(locale)
                    : '—',
        },
        {
            key: 'status',
            card: 'badge',
            header: t('supplier.admin.suppliers.columns.status'),
            cell: (row) => (
                <span className="inline-flex flex-wrap items-center gap-1.5">
                    <StatusPill
                        tone={row.status_tone}
                        label={row.status_label}
                    />
                    {/* Beside the status, never in its place (D137). */}
                    {(row.restrictions_in_force ?? 0) > 0 && (
                        <StatusPill
                            tone="warning"
                            icon={Lock}
                            label={t('restriction.panel.pill', {
                                count: row.restrictions_in_force ?? 0,
                            })}
                        />
                    )}
                </span>
            ),
        },
        {
            key: 'actions',
            card: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <Button variant="ghost" size="sm" asChild>
                    <Link href={show(row.id)}>
                        {t('supplier.admin.suppliers.open')}
                    </Link>
                </Button>
            ),
        },
    ];

    // Only while there are drafts to choose; at the top of the list's own card.
    const board = (drafts.length > 0 || showingDrafts) && (
        <ListBoard framed={showingDrafts}>
            <BoardTiles
                label={t('supplier.admin.suppliers.title')}
                items={[
                    {
                        key: 'all',
                        label: t('supplier.dashboard_admin.all_suppliers'),
                        active: !showingDrafts,
                        onSelect: () => setFilter('view', undefined),
                    },
                    {
                        key: 'drafts',
                        label: t('supplier.dashboard_admin.drafts'),
                        count: drafts.length,
                        active: showingDrafts,
                        onSelect: () => setFilter('view', 'drafts'),
                    },
                ]}
            />
        </ListBoard>
    );

    return (
        <>
            <Head title={t('supplier.admin.suppliers.title')} />

            <PageContainer>
                <PageHeader
                    title={t('supplier.admin.suppliers.title')}
                    description={t('supplier.admin.suppliers.description')}
                    actions={
                        can_create || permissions['supplier.create'] ? (
                            <Button asChild>
                                <Link href={create()}>
                                    {t('supplier.onboarding.add_supplier')}
                                </Link>
                            </Button>
                        ) : undefined
                    }
                />

                {stats && (
                    <StatCardGrid className="sm:mb-6 sm:grid-cols-4 2xl:grid-cols-7">
                        {cards.map((card) => (
                            <button
                                key={card.key}
                                type="button"
                                onClick={() => only(card.filters)}
                                className="focus-visible:ring-ring h-full rounded-xl text-left focus-visible:ring-2 focus-visible:outline-none"
                            >
                                <StatCard
                                    className="hover:bg-accent/40 h-full transition"
                                    label={t(
                                        `supplier.dashboard_admin.stats.${card.key}`,
                                    )}
                                    value={stats[card.key].toLocaleString(
                                        locale,
                                    )}
                                    icon={card.icon}
                                    tone={card.tone}
                                />
                            </button>
                        ))}
                    </StatCardGrid>
                )}

                {showingDrafts ? (
                    <>
                        {board}
                        <DraftList drafts={drafts} />
                    </>
                ) : (
                    <DataTable
                        board={board}
                        columns={columns}
                        paginator={suppliers}
                        rowKey={(row) => row.id}
                        caption={t('supplier.admin.suppliers.title')}
                        searchPlaceholder={t('common.search.vendors')}
                        searchHelp={t(
                            'supplier.admin.suppliers.search_placeholder',
                        )}
                        onlyReload={RELOAD_PROPS}
                        activeFilters={
                            [
                                'status',
                                'kyc',
                                'mobile_verified',
                                'email_verified',
                                'business_type',
                                'created_from',
                                'created_to',
                            ].filter((key) => getFilter(key) !== undefined)
                                .length
                        }
                        inlineFilters
                        filters={
                            <>
                                <Select
                                    value={getFilter('status') ?? ALL}
                                    onValueChange={(value) =>
                                        setFilter(
                                            'status',
                                            value === ALL ? undefined : value,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        size="sm"
                                        className={TOOLBAR_SELECT}
                                        aria-label={t(
                                            'supplier.admin.suppliers.columns.status',
                                        )}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={ALL}>
                                            {t(
                                                'supplier.admin.suppliers.all_statuses',
                                            )}
                                        </SelectItem>
                                        {statuses.map((status) => (
                                            <SelectItem
                                                key={status.value}
                                                value={status.value}
                                            >
                                                {status.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {filterSelect(
                                    'kyc',
                                    t('supplier.dashboard_admin.kyc'),
                                    [
                                        {
                                            value: 'none',
                                            label: t(
                                                'supplier.dashboard_admin.kyc_none',
                                            ),
                                        },
                                        ...kyc_statuses,
                                    ],
                                    t('supplier.dashboard_admin.any_kyc'),
                                )}
                                {business_types.length > 0 &&
                                    filterSelect(
                                        'business_type',
                                        t(
                                            'supplier.onboarding.fields.business_type',
                                        ),
                                        business_types,
                                        t('supplier.dashboard_admin.any_type'),
                                    )}
                                <MoreFilters
                                    active={
                                        [
                                            'mobile_verified',
                                            'email_verified',
                                            'created_from',
                                            'created_to',
                                        ].filter(
                                            (key) =>
                                                getFilter(key) !== undefined,
                                        ).length
                                    }
                                >
                                    {filterSelect(
                                        'mobile_verified',
                                        t('supplier.dashboard_admin.mobile'),
                                        yesNo,
                                        t(
                                            'supplier.dashboard_admin.any_mobile',
                                        ),
                                        'w-48',
                                    )}
                                    {filterSelect(
                                        'email_verified',
                                        t('supplier.dashboard_admin.email'),
                                        yesNo,
                                        t('supplier.dashboard_admin.any_email'),
                                        'w-48',
                                    )}
                                    <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                        <span className="text-muted-foreground">
                                            {t('cases.filters.from')}
                                        </span>
                                        <DateField
                                            size="sm"
                                            className="w-full md:w-40"
                                            aria-label={t(
                                                'supplier.dashboard_admin.registered_from',
                                            )}
                                            value={
                                                getFilter('created_from') ?? ''
                                            }
                                            onChange={(value) =>
                                                setFilter(
                                                    'created_from',
                                                    value || undefined,
                                                )
                                            }
                                        />
                                    </label>
                                    <label className="grid gap-1.5 text-sm md:flex md:items-center md:gap-1">
                                        <span className="text-muted-foreground">
                                            {t('cases.filters.to')}
                                        </span>
                                        <DateField
                                            size="sm"
                                            className="w-full md:w-40"
                                            aria-label={t(
                                                'supplier.dashboard_admin.registered_to',
                                            )}
                                            value={
                                                getFilter('created_to') ?? ''
                                            }
                                            onChange={(value) =>
                                                setFilter(
                                                    'created_to',
                                                    value || undefined,
                                                )
                                            }
                                        />
                                    </label>
                                </MoreFilters>
                            </>
                        }
                        emptyState={
                            <ListEmptyState
                                icon={Factory}
                                title={t(
                                    'supplier.admin.suppliers.empty_title',
                                )}
                                description={t(
                                    'supplier.admin.suppliers.empty_description',
                                )}
                            />
                        }
                    />
                )}
            </PageContainer>
        </>
    );
}

/** Registrations staff started and have not finished, newest first. */
function DraftList({ drafts }: { drafts: Draft[] }) {
    const { t, locale } = useTranslation();

    if (drafts.length === 0) {
        return (
            <EmptyState
                icon={FileText}
                title={t('supplier.dashboard_admin.no_drafts')}
                description={t('supplier.dashboard_admin.no_drafts_help')}
            />
        );
    }

    return (
        <div className="bg-card overflow-hidden rounded-xl border">
            <PagedList items={drafts} pageKey="drafts_page">
                {(rows) => (
                    <ul className="divide-border divide-y">
                        {rows.map((draft) => (
                            <li
                                key={draft.id}
                                className="flex flex-wrap items-center gap-3 px-4 py-3"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="truncate font-medium">
                                        {draft.business_name ??
                                            t(
                                                'supplier.dashboard_admin.untitled_draft',
                                            )}
                                    </div>
                                    <div className="text-muted-foreground truncate text-xs">
                                        {draft.contact_person_name ?? '—'} ·{' '}
                                        {new Date(
                                            draft.updated_at,
                                        ).toLocaleString(locale)}
                                        {draft.updated_by
                                            ? ` · ${draft.updated_by}`
                                            : ''}
                                    </div>
                                </div>
                                <Button asChild size="sm">
                                    <Link
                                        href={create({
                                            query: { draft: draft.id },
                                        })}
                                    >
                                        {t(
                                            'supplier.dashboard_admin.continue_draft',
                                        )}
                                    </Link>
                                </Button>
                                <ConfirmButton
                                    variant="ghost"
                                    size="sm"
                                    confirm={{
                                        confirmLabel: t(
                                            'supplier.dashboard_admin.delete_draft',
                                        ),
                                    }}
                                    onClick={() =>
                                        router.delete(
                                            ManagedSupplierController.destroyDraft.url(
                                                draft.id,
                                            ),
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {t('supplier.dashboard_admin.delete_draft')}
                                </ConfirmButton>
                            </li>
                        ))}
                    </ul>
                )}
            </PagedList>
        </div>
    );
}

AdminSuppliersIndex.layout = {
    breadcrumbs: [{ title: 'nav.suppliers', href: index() }],
};
