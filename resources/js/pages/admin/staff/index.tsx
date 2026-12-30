import { Head, Link } from '@inertiajs/react';
import { ChevronRight, UserCog, UserPlus } from '@/components/icons';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { index as rolesIndex } from '@/routes/admin/roles';
import {
    create as staffCreate,
    index as staffIndex,
    show as staffShow,
} from '@/routes/admin/staff';
import type { StatusTone } from '@/lib/status';
import type { Column, Paginator } from '@/types';

type StaffRow = {
    public_id: string;
    name: string;
    email: string;
    role_label: string | null;
    requires_two_factor: boolean;
    two_factor_enabled: boolean;
    identity_status_label: string;
    identity_status_tone: StatusTone;
};

type Props = {
    staff: Paginator<StaffRow>;
    filters: { search: string };
    can: { invite: boolean };
};

/**
 * Platform staff and the role each one holds (Platform Staff management).
 *
 * Every login here has no business account at all (D23) -- a business
 * account's own staff are a different scope entirely, reached from the
 * account dossier instead.
 */
export default function PlatformStaffIndex({ staff, can }: Props) {
    const { t } = useTranslation();

    const columns: Column<StaffRow>[] = [
        {
            key: 'name',
            header: t('access.staff.columns.name'),
            cell: (row) => (
                <div className="min-w-0">
                    <div className="font-medium">{row.name}</div>
                    <div className="text-muted-foreground truncate text-xs">
                        {row.email}
                    </div>
                </div>
            ),
        },
        {
            key: 'role',
            header: t('access.staff.columns.role'),
            cell: (row) => row.role_label ?? t('access.staff.no_role'),
        },
        {
            key: 'two_factor',
            header: t('access.staff.columns.two_factor'),
            priority: 'secondary',
            cell: (row) =>
                row.requires_two_factor ? (
                    <StatusPill
                        tone={row.two_factor_enabled ? 'success' : 'danger'}
                        label={
                            row.two_factor_enabled
                                ? t('access.staff.two_factor_enabled')
                                : t('access.staff.two_factor_disabled')
                        }
                    />
                ) : (
                    '—'
                ),
        },
        {
            key: 'status',
            header: t('access.staff.columns.status'),
            cell: (row) => (
                <StatusPill
                    tone={row.identity_status_tone}
                    label={row.identity_status_label}
                />
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: (row) => (
                <Button variant="ghost" size="sm" asChild>
                    <Link href={staffShow(row.public_id)}>
                        {t('access.staff.manage')}
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title={t('access.staff.title')} />

            <PageContainer>
                <PageHeader
                    title={t('access.staff.title')}
                    description={t('access.staff.description')}
                    back={{
                        href: rolesIndex(),
                        label: t('access.roles.title'),
                    }}
                    actions={
                        can.invite && (
                            <Button asChild>
                                <Link href={staffCreate()}>
                                    <UserPlus aria-hidden="true" />
                                    {t('access.staff.invite')}
                                </Link>
                            </Button>
                        )
                    }
                />

                <DataTable
                    columns={columns}
                    paginator={staff}
                    rowKey={(row) => row.public_id}
                    caption={t('access.staff.title')}
                    searchPlaceholder={t('common.search.staff')}
                    searchHelp={t('access.staff.search_placeholder')}
                    onlyReload={['staff']}
                    renderCard={(row) => (
                        <Link
                            href={staffShow(row.public_id)}
                            className="flex items-center justify-between gap-3"
                        >
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-sm font-medium">
                                    {row.name}
                                </div>
                                <div className="text-muted-foreground truncate text-xs">
                                    {row.role_label ??
                                        t('access.staff.no_role')}
                                </div>
                            </div>
                            <StatusPill
                                tone={row.identity_status_tone}
                                label={row.identity_status_label}
                            />
                            <ChevronRight
                                aria-hidden="true"
                                className="text-muted-foreground -mr-1 size-4 shrink-0"
                            />
                        </Link>
                    )}
                    emptyState={
                        <ListEmptyState
                            icon={UserCog}
                            title={t('access.staff.empty_title')}
                            description={t('access.staff.empty_description')}
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

PlatformStaffIndex.layout = {
    breadcrumbs: [{ title: 'access.staff.title', href: staffIndex() }],
};
