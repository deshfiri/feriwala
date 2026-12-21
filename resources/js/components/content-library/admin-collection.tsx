import { Link } from '@inertiajs/react';
import {
    Download,
    Eye,
    EyeOff,
    MoreHorizontal,
    Pencil,
    Send,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import {
    GroupTabs,
    LoadMore,
    RowsFailed,
    RowsLoading,
} from '@/components/content-library/collection-parts';
import ContentPreviewDialog from '@/components/content-library/content-preview';
import ContentThumb from '@/components/content-library/content-thumb';
import NativeSelect from '@/components/forms/native-select';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useConfirm } from '@/hooks/use-confirm';
import { forgetContentPages, useContentPage } from '@/hooks/use-content-page';
import { useTranslation } from '@/hooks/use-translation';
import {
    askServer,
    dateLabel,
    formatBytes,
    Refused,
    startDownload,
} from '@/lib/content-library';
import type { StatusTone } from '@/lib/status';
import { edit } from '@/routes/admin/content-library';
import {
    download as itemDownload,
    many,
    show as itemShow,
} from '@/routes/admin/content-library/items';
import { items as productItems } from '@/routes/admin/content-library/products';
import type {
    AdminContentPage,
    AdminContentRow,
    ContentAbilities,
    ContentPreview,
    ContentStatus,
    ContentTypes,
} from '@/types/content-library';

export const STATUS_TONES: Record<ContentStatus, StatusTone> = {
    published: 'success',
    scheduled: 'info',
    draft: 'neutral',
    unpublished: 'warning',
};

/** The filters of the list that also narrow what an opened product shows. */
const CARRIED = ['status', 'review', 'from', 'to'];

/**
 * Everything one product has, for staff: each item changed from its own row, and
 * any number of them at once.
 */
export default function AdminCollection({
    productId,
    productName,
    total,
    initial,
    types,
    can,
    onChanged,
}: {
    productId: string;
    productName: string;
    total: number;
    initial?: AdminContentPage;
    types: ContentTypes;
    can: ContentAbilities;
    /** Told after anything was changed: the row's own counts are old. */
    onChanged: () => void;
}) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const { page, group, failed, loadingMore, choose, more, reload } =
        useContentPage<AdminContentRow>({
            url: (query) => {
                const now = new URLSearchParams(
                    typeof window === 'undefined' ? '' : window.location.search,
                );

                return productItems.url(productId, {
                    query: {
                        ...Object.fromEntries(
                            CARRIED.filter((key) => now.has(key)).map((key) => [
                                key,
                                now.get(key),
                            ]),
                        ),
                        ...query,
                    },
                });
            },
            initial,
            total,
        });
    const [picked, setPicked] = useState<Set<string>>(new Set());
    const [previewing, setPreviewing] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const rows = page?.data ?? [];
    const chosen = rows.filter((row) => picked.has(row.id));
    const all = rows.length > 0 && chosen.length === rows.length;
    const shared =
        chosen.length === 0
            ? []
            : types[chosen[0].kind].filter((type) =>
                  chosen.every((row) => types[row.kind].includes(type)),
              );

    const told = (failure: unknown) =>
        toast.error(
            (failure instanceof Refused && failure.message) ||
                t('content_library.errors.failed'),
        );

    const act = async (
        doing: 'type' | 'publish' | 'unpublish' | 'delete',
        on: AdminContentRow[],
        type?: string,
    ) => {
        if (
            (doing === 'delete' || doing === 'unpublish') &&
            !(await confirm({
                description: t(`content_library.admin.${doing}_confirm`, {
                    count: on.length,
                    name: on[0].name,
                }),
                confirmLabel: t(`content_library.admin.${doing}`),
            }))
        ) {
            return;
        }

        setBusy(true);

        try {
            const { message } = await askServer<{ message: string }>(
                many.url(),
                {
                    method: 'PATCH',
                    body: { ids: on.map((row) => row.id), do: doing, type },
                },
            );
            toast.success(message);
            setPicked(new Set());
            forgetContentPages();
            await reload();
            onChanged();
        } catch (failure) {
            told(failure);
        } finally {
            setBusy(false);
        }
    };

    return (
        <div data-test="admin-collection">
            <div className="flex min-h-12 flex-wrap items-center gap-2 px-3 py-2 sm:px-4">
                {rows.length > 0 && (can.edit || can.delete) && (
                    <label className="flex items-center gap-2 pr-1 text-sm">
                        <Checkbox
                            checked={
                                all
                                    ? true
                                    : chosen.length > 0 && 'indeterminate'
                            }
                            onCheckedChange={() =>
                                setPicked(
                                    all
                                        ? new Set()
                                        : new Set(rows.map((row) => row.id)),
                                )
                            }
                            aria-label={t('content_library.select_all')}
                        />
                        {chosen.length > 0 &&
                            t('content_library.selected', {
                                count: chosen.length,
                            })}
                    </label>
                )}
                {chosen.length > 0 ? (
                    <>
                        {can.edit && shared.length > 0 && (
                            <NativeSelect
                                size="sm"
                                className="w-auto"
                                value=""
                                disabled={busy}
                                onChange={(event) =>
                                    void act('type', chosen, event.target.value)
                                }
                                aria-label={t(
                                    'content_library.admin.change_type',
                                )}
                            >
                                <option value="" disabled>
                                    {t('content_library.admin.change_type')}
                                </option>
                                {shared.map((type) => (
                                    <option key={type} value={type}>
                                        {t(`content_library.types.${type}`)}
                                    </option>
                                ))}
                            </NativeSelect>
                        )}
                        {can.edit &&
                            chosen.some(
                                (row) => row.status === 'published',
                            ) && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() =>
                                        void act('unpublish', chosen)
                                    }
                                >
                                    {t('content_library.admin.unpublish')}
                                </Button>
                            )}
                        {can.publish &&
                            chosen.some(
                                (row) => row.status === 'unpublished',
                            ) && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => void act('publish', chosen)}
                                >
                                    {t('content_library.admin.publish')}
                                </Button>
                            )}
                        {can.delete && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => void act('delete', chosen)}
                            >
                                <Trash2 aria-hidden="true" />
                                {t('content_library.admin.delete')}
                            </Button>
                        )}
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setPicked(new Set())}
                        >
                            {t('content_library.clear_selection')}
                        </Button>
                    </>
                ) : (
                    page !== null && (
                        <GroupTabs
                            counts={page.counts}
                            group={group}
                            onChoose={(next) => {
                                setPicked(new Set());
                                choose(next);
                            }}
                        />
                    )
                )}
            </div>

            {page === null ? (
                failed ? (
                    <RowsFailed onRetry={() => void reload()} />
                ) : (
                    <RowsLoading />
                )
            ) : rows.length === 0 ? (
                <p className="text-muted-foreground border-t px-4 py-6 text-center text-sm">
                    {t('content_library.none_of_type')}
                </p>
            ) : (
                <ul className="divide-y border-t">
                    {rows.map((row) => (
                        <li
                            key={row.id}
                            className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 sm:min-h-14 sm:flex-nowrap sm:px-4"
                        >
                            {(can.edit || can.delete) && (
                                <Checkbox
                                    checked={picked.has(row.id)}
                                    onCheckedChange={() =>
                                        setPicked((now) => {
                                            const next = new Set(now);

                                            if (!next.delete(row.id)) {
                                                next.add(row.id);
                                            }

                                            return next;
                                        })
                                    }
                                    aria-label={t('content_library.select', {
                                        name: row.name,
                                    })}
                                />
                            )}
                            <button
                                type="button"
                                onClick={() => setPreviewing(row.id)}
                                aria-label={`${t('content_library.actions.preview')}: ${row.name}`}
                                className="focus-visible:ring-ring rounded-md outline-none focus-visible:ring-2"
                            >
                                <ContentThumb
                                    kind={row.kind}
                                    src={row.thumbnail}
                                />
                            </button>
                            <div
                                className="min-w-0 flex-1"
                                title={
                                    row.original_name === null
                                        ? undefined
                                        : t(
                                              'content_library.form.original_name',
                                              { name: row.original_name },
                                          )
                                }
                            >
                                <p className="truncate text-sm font-medium">
                                    {row.name}
                                </p>
                                {row.review !== null ? (
                                    <p className="text-warning text-xs">
                                        {t('content_library.admin.review_flag')}
                                    </p>
                                ) : (
                                    (row.excerpt ?? row.label) && (
                                        <p className="text-muted-foreground truncate text-xs">
                                            {row.excerpt ?? row.label}
                                        </p>
                                    )
                                )}
                                <p className="text-muted-foreground text-xs sm:hidden">
                                    {[
                                        t(
                                            `content_library.status.${row.status}`,
                                        ),
                                        row.format,
                                        row.size && formatBytes(row.size),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                            </div>
                            <span className="text-muted-foreground w-28 shrink-0 text-right text-xs tabular-nums max-md:hidden">
                                {[row.format, row.size && formatBytes(row.size)]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </span>
                            <span
                                className="text-muted-foreground flex w-14 shrink-0 items-center justify-end gap-1 text-xs tabular-nums max-lg:hidden"
                                title={t('content_library.columns.downloads')}
                            >
                                <Download
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                <span className="sr-only">
                                    {t('content_library.columns.downloads')}
                                </span>
                                {row.downloads}
                            </span>
                            <span className="text-muted-foreground w-24 shrink-0 text-right text-xs max-md:hidden">
                                {(row.published_at ?? row.scheduled_at) &&
                                    dateLabel(
                                        (row.published_at ??
                                            row.scheduled_at) as string,
                                        locale,
                                    )}
                            </span>
                            <span className="flex w-28 shrink-0 justify-end max-sm:hidden">
                                <StatusPill
                                    tone={STATUS_TONES[row.status]}
                                    label={t(
                                        `content_library.status.${row.status}`,
                                    )}
                                />
                            </span>
                            <RowMenu
                                row={row}
                                can={can}
                                disabled={busy}
                                onPreview={() => setPreviewing(row.id)}
                                onAct={(doing) => void act(doing, [row])}
                            />
                        </li>
                    ))}
                </ul>
            )}

            {page !== null && failed && (
                <RowsFailed onRetry={() => void more()} />
            )}
            {page?.next != null && !failed && (
                <LoadMore busy={loadingMore} onClick={() => void more()} />
            )}

            <ContentPreviewDialog
                ids={rows.map((row) => row.id)}
                open={previewing}
                onOpen={setPreviewing}
                load={async (id) => ({
                    ...(await askServer<ContentPreview>(itemShow.url(id))),
                    product: productName,
                })}
                downloadUrl={(id) => itemDownload.url(id)}
            />
        </div>
    );
}

function RowMenu({
    row,
    can,
    disabled,
    onPreview,
    onAct,
}: {
    row: AdminContentRow;
    can: ContentAbilities;
    disabled: boolean;
    onPreview: () => void;
    onAct: (doing: 'publish' | 'unpublish' | 'delete') => void;
}) {
    const { t } = useTranslation();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    size="icon"
                    variant="ghost"
                    className="size-8"
                    disabled={disabled}
                    aria-label={`${t('content_library.actions.more')}: ${row.name}`}
                >
                    <MoreHorizontal />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuItem onSelect={onPreview}>
                    <Eye aria-hidden="true" />
                    {t('content_library.actions.preview')}
                </DropdownMenuItem>
                {row.kind !== 'link' && (
                    <DropdownMenuItem
                        onSelect={() => startDownload(itemDownload.url(row.id))}
                    >
                        <Download aria-hidden="true" />
                        {t('content_library.actions.download')}
                    </DropdownMenuItem>
                )}
                {can.edit && row.form !== null && (
                    <DropdownMenuItem asChild>
                        <Link href={edit(row.form)}>
                            <Pencil aria-hidden="true" />
                            {t('content_library.admin.edit_content')}
                        </Link>
                    </DropdownMenuItem>
                )}
                {can.edit && row.status === 'published' && (
                    <DropdownMenuItem onSelect={() => onAct('unpublish')}>
                        <EyeOff aria-hidden="true" />
                        {t('content_library.admin.unpublish')}
                    </DropdownMenuItem>
                )}
                {can.publish && row.status === 'unpublished' && (
                    <DropdownMenuItem onSelect={() => onAct('publish')}>
                        <Send aria-hidden="true" />
                        {t('content_library.admin.publish')}
                    </DropdownMenuItem>
                )}
                {can.delete && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant="destructive"
                            onSelect={() => onAct('delete')}
                        >
                            <Trash2 aria-hidden="true" />
                            {t('content_library.admin.delete')}
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
