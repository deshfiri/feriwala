import { Head, Link, router } from '@inertiajs/react';
import {
    Archive,
    ChartColumn,
    Eye,
    EyeOff,
    Film,
    FolderTree,
    MoreHorizontal,
    Pencil,
    Plus,
    Trash2,
} from '@/components/icons';
import LearningVideoController from '@/actions/App/Http/Controllers/Admin/LearningVideoController';
import DataTable from '@/components/data-table/data-table';
import ListEmptyState from '@/components/data-table/list-empty-state';
import NativeSelect from '@/components/forms/native-select';
import { formatDuration } from '@/components/learning/format';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useConfirm } from '@/hooks/use-confirm';
import { useTableQuery } from '@/hooks/use-table-query';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { analytics } from '@/routes/admin/learning-center';
import { index as categoriesIndex } from '@/routes/admin/learning-center/categories';
import { create, edit, index } from '@/routes/admin/learning-center/videos';
import { toast } from 'sonner';
import type { Column, Paginator } from '@/types';

type Row = {
    id: string;
    title: string;
    category: string;
    thumbnail: string | null;
    source: string;
    source_label: string;
    status: string;
    status_label: string;
    status_tone: StatusTone;
    published_at: string | null;
    duration_seconds: number | null;
    views: number;
    started: number;
    completed: number;
    featured: boolean;
    priority: number;
    /** Who it is for (D112): partners, vendors or both. */
    audience: string;
    audience_label: string;
};

type Option = { value: string; label: string };

type Props = {
    videos: Paginator<Row>;
    filters: {
        search: string | null;
        status: string | null;
        category: string | null;
        audience: string | null;
    };
    statuses: Option[];
    audiences: Option[];
    categories: (Option & { enabled: boolean })[];
    can: { create: boolean; edit: boolean; publish: boolean; delete: boolean };
};

/**
 * The Learning Center's videos, for staff (decided 2026-12-14): what each is,
 * who it is for (D112), where it stands, and how it is watched.
 */
export default function LearningVideos({
    videos,
    filters,
    statuses,
    audiences,
    categories,
    can,
}: Props) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const { setFilter } = useTableQuery({ only: ['videos', 'filters'] });

    const status = async (
        row: Row,
        to: 'published' | 'unpublished' | 'archived',
    ) => {
        if (to !== 'published') {
            const asked = await confirm({
                title: t(
                    `learning.admin.actions.${to === 'unpublished' ? 'unpublish' : 'archive'}_title`,
                ),
                description: t(
                    `learning.admin.actions.${to === 'unpublished' ? 'unpublish' : 'archive'}_body`,
                ),
                confirmLabel: t(
                    `learning.admin.actions.${to === 'unpublished' ? 'unpublish' : 'archive'}`,
                ),
                destructive: true,
            });

            if (!asked) {
                return;
            }
        }

        router.post(
            LearningVideoController.status.url(row.id),
            { to },
            { preserveScroll: true },
        );
    };

    const remove = async (row: Row) => {
        const asked = await confirm({
            title: t('learning.admin.actions.delete_title'),
            description: t('learning.admin.actions.delete_body'),
            confirmLabel: t('learning.admin.actions.delete'),
            destructive: true,
        });

        if (asked) {
            router.delete(LearningVideoController.destroy.url(row.id), {
                preserveScroll: true,
                onError: (errors) => {
                    if (errors.video) {
                        toast.error(errors.video);
                    }
                },
            });
        }
    };

    // Who it is for, in the line under its title: a column of its own would push the table past the screen.
    const forWhom = (row: Row) =>
        t('learning.admin.videos.for', {
            audience: row.audience_label.toLocaleLowerCase(locale),
        });

    const published = (row: Row) =>
        row.published_at
            ? new Date(row.published_at).toLocaleString(locale, {
                  dateStyle: 'medium',
                  timeStyle: 'short',
              })
            : t('learning.admin.videos.not_published');

    /*
     * Edit stays a button; publishing, archiving and deleting sit in the row's
     * menu, so the row keeps one line however long its title. A published
     * video is unpublished before it can be deleted (owner, 2026-12-23).
     */
    const actions = (row: Row) => {
        const live = ['published', 'scheduled'].includes(row.status);
        const canPublish = can.publish && !live;
        const canUnpublish = can.publish && live;
        const canArchive = can.publish && row.status !== 'archived';
        const canDelete = can.delete && row.status !== 'published';

        return (
            <div className="flex flex-nowrap items-center justify-end gap-1">
                {can.edit && (
                    <Button variant="ghost" size="sm" asChild>
                        <Link href={edit(row.id)}>
                            <Pencil aria-hidden="true" />
                            {t('learning.admin.actions.edit')}
                        </Link>
                    </Button>
                )}
                {(canPublish || canUnpublish || canArchive || canDelete) && (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                variant="ghost"
                                size="icon"
                                className="size-8 min-h-9 min-w-9"
                                aria-label={t('learning.admin.actions.more', {
                                    title: row.title,
                                })}
                            >
                                <MoreHorizontal
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            {canPublish && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        void status(row, 'published')
                                    }
                                >
                                    <Eye
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('learning.admin.actions.publish')}
                                </DropdownMenuItem>
                            )}
                            {canUnpublish && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        void status(row, 'unpublished')
                                    }
                                >
                                    <EyeOff
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('learning.admin.actions.unpublish')}
                                </DropdownMenuItem>
                            )}
                            {canArchive && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        void status(row, 'archived')
                                    }
                                >
                                    <Archive
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    {t('learning.admin.actions.archive')}
                                </DropdownMenuItem>
                            )}
                            {canDelete && (
                                <>
                                    {(canPublish ||
                                        canUnpublish ||
                                        canArchive) && (
                                        <DropdownMenuSeparator />
                                    )}
                                    <DropdownMenuItem
                                        variant="destructive"
                                        onSelect={() => void remove(row)}
                                    >
                                        <Trash2
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        {t('learning.admin.actions.delete')}
                                    </DropdownMenuItem>
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
        );
    };

    const columns: Column<Row>[] = [
        {
            key: 'title',
            header: t('learning.admin.videos.columns.video'),
            sortable: true,
            priority: 'primary',
            cell: (row) => (
                <div className="flex max-w-md min-w-72 items-center gap-3">
                    <div className="bg-muted aspect-video w-24 shrink-0 overflow-hidden rounded-md">
                        {row.thumbnail && (
                            <img
                                src={row.thumbnail}
                                alt=""
                                loading="lazy"
                                className="size-full object-cover"
                            />
                        )}
                    </div>
                    <div className="min-w-0">
                        <p
                            className="line-clamp-2 font-medium break-words"
                            title={row.title}
                        >
                            {row.title}
                        </p>
                        <p className="text-muted-foreground text-xs">
                            {[
                                row.source_label,
                                formatDuration(row.duration_seconds),
                                forWhom(row),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </div>
                </div>
            ),
        },
        {
            key: 'category',
            header: t('learning.admin.videos.columns.category'),
            cell: (row) => (
                <span className="whitespace-nowrap">{row.category}</span>
            ),
        },
        {
            key: 'status',
            header: t('learning.admin.videos.columns.status'),
            priority: 'primary',
            cell: (row) => (
                <StatusPill tone={row.status_tone} label={row.status_label} />
            ),
        },
        {
            key: 'published_at',
            header: t('learning.admin.videos.columns.published'),
            sortable: true,
            cell: (row) => (
                <span className="text-sm whitespace-nowrap">
                    {published(row)}
                </span>
            ),
        },
        {
            key: 'views',
            header: t('learning.admin.videos.columns.views'),
            sortable: true,
            align: 'end',
            cell: (row) => (
                <span className="tabular-nums">
                    {row.views.toLocaleString(locale)}
                </span>
            ),
        },
        {
            key: 'completed',
            header: t('learning.admin.videos.columns.completed'),
            align: 'end',
            priority: 'tertiary',
            cell: (row) => (
                <span className="tabular-nums">
                    {row.completed.toLocaleString(locale)} /{' '}
                    {row.started.toLocaleString(locale)}
                </span>
            ),
        },
        {
            key: 'actions',
            header: '',
            alwaysVisible: true,
            align: 'end',
            cell: actions,
        },
    ];

    return (
        <>
            <Head title={t('learning.admin.videos.title')} />

            <PageContainer>
                <PageHeader
                    title={t('learning.admin.videos.title')}
                    description={t('learning.admin.videos.description')}
                    actions={
                        <>
                            {/*
                             * Three buttons do not fit a phone's row: there the
                             * two ways out are icons (their names stay for
                             * screen readers) and the one action keeps its words.
                             * From `sm` they are the text buttons they always
                             * were; `w-auto!` because app.css holds an icon
                             * button's width outside the layers.
                             */}
                            <Button
                                variant="outline"
                                size="icon"
                                asChild
                                className="sm:w-auto! sm:px-4 sm:py-2"
                            >
                                <Link href={categoriesIndex()}>
                                    <FolderTree
                                        aria-hidden="true"
                                        className="sm:hidden"
                                    />
                                    <span className="max-sm:sr-only">
                                        {t('nav.learning_categories')}
                                    </span>
                                </Link>
                            </Button>
                            <Button
                                variant="outline"
                                size="icon"
                                asChild
                                className="sm:w-auto! sm:px-4 sm:py-2"
                            >
                                <Link href={analytics()}>
                                    <ChartColumn
                                        aria-hidden="true"
                                        className="sm:hidden"
                                    />
                                    <span className="max-sm:sr-only">
                                        {t('nav.learning_analytics')}
                                    </span>
                                </Link>
                            </Button>
                            {can.create && (
                                <Button asChild>
                                    <Link href={create()}>
                                        <Plus aria-hidden="true" />
                                        {t('learning.admin.videos.add')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <DataTable
                    columns={columns}
                    paginator={videos}
                    rowKey={(row) => row.id}
                    caption={t('learning.admin.videos.title')}
                    searchPlaceholder={t('common.search.videos')}
                    searchHelp={t('learning.admin.videos.search')}
                    onlyReload={['videos', 'filters']}
                    activeFilters={
                        [
                            filters.status,
                            filters.category,
                            filters.audience,
                        ].filter(Boolean).length
                    }
                    filters={
                        <div className="flex flex-wrap gap-2">
                            <NativeSelect
                                size="sm"
                                aria-label={t(
                                    'learning.admin.videos.columns.status',
                                )}
                                value={filters.status ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'status',
                                        event.target.value || undefined,
                                    )
                                }
                                className="w-40"
                            >
                                <option value="">
                                    {t('learning.admin.videos.all_statuses')}
                                </option>
                                {statuses.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                size="sm"
                                aria-label={t(
                                    'learning.admin.videos.columns.category',
                                )}
                                value={filters.category ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'category',
                                        event.target.value || undefined,
                                    )
                                }
                                className="w-56"
                            >
                                <option value="">
                                    {t('learning.admin.videos.all_categories')}
                                </option>
                                {categories.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                size="sm"
                                aria-label={t(
                                    'learning.admin.videos.columns.audience',
                                )}
                                value={filters.audience ?? ''}
                                onChange={(event) =>
                                    setFilter(
                                        'audience',
                                        event.target.value || undefined,
                                    )
                                }
                                className="w-48"
                            >
                                <option value="">
                                    {t('learning.admin.videos.all_audiences')}
                                </option>
                                {audiences.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                    }
                    renderCard={(row) => (
                        <div className="space-y-2">
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <p className="line-clamp-2 text-sm font-medium break-words">
                                        {row.title}
                                    </p>
                                    <p className="text-muted-foreground text-xs">
                                        {row.category} · {forWhom(row)}
                                    </p>
                                </div>
                                <StatusPill
                                    tone={row.status_tone}
                                    label={row.status_label}
                                />
                            </div>
                            <p className="text-muted-foreground text-xs">
                                {published(row)} ·{' '}
                                {t('learning.card.views', { count: row.views })}
                            </p>
                            {actions(row)}
                        </div>
                    )}
                    emptyState={
                        <ListEmptyState
                            icon={Film}
                            title={t('learning.admin.videos.empty')}
                            description={t(
                                'learning.admin.videos.empty_description',
                            )}
                            action={
                                can.create ? (
                                    <Button asChild>
                                        <Link href={create()}>
                                            {t('learning.admin.videos.add')}
                                        </Link>
                                    </Button>
                                ) : undefined
                            }
                        />
                    }
                />
            </PageContainer>
        </>
    );
}

LearningVideos.layout = {
    breadcrumbs: [{ title: 'nav.learning_videos', href: index() }],
};
