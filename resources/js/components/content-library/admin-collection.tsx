import {
    Download,
    Eye,
    EyeOff,
    MoreHorizontal,
    Pencil,
    RefreshCw,
    Send,
    Trash2,
} from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    GroupTabs,
    LoadMore,
    RowsFailed,
    RowsLoading,
} from '@/components/content-library/collection-parts';
import ContentPreviewDialog from '@/components/content-library/content-preview';
import ContentThumb from '@/components/content-library/content-thumb';
import WrittenDialog, {
    type Written,
} from '@/components/content-library/written-dialog';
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
import { thumbnailOf } from '@/lib/content-thumbnail';
import { uploadContentFile } from '@/lib/content-upload';
import type { StatusTone } from '@/lib/status';
import {
    download as itemDownload,
    many,
    show as itemShow,
    update as itemUpdate,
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

/** From this size a replacement file goes in parts. */
const PARTS_FROM = 48 * 1024 * 1024;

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
    accepts,
    can,
    onChanged,
}: {
    productId: string;
    productName: string;
    total: number;
    initial?: AdminContentPage;
    types: ContentTypes;
    accepts: string[];
    can: ContentAbilities;
    /** Told after anything was changed: the row's own counts are old. */
    onChanged: () => void;
}) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const { page, group, failed, loadingMore, choose, more, change, reload } =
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
    const [editing, setEditing] = useState<{
        row: AdminContentRow;
        value: Written;
    } | null>(null);
    const [busy, setBusy] = useState(false);
    const [replacing, setReplacing] = useState<{
        id: string;
        percent: number;
    } | null>(null);
    const picker = useRef<HTMLInputElement>(null);
    const target = useRef<AdminContentRow | null>(null);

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

    const edit = async (row: AdminContentRow) => {
        try {
            const item = await askServer<ContentPreview>(itemShow.url(row.id));
            setEditing({
                row,
                value: {
                    kind: row.kind as Written['kind'],
                    type: row.type,
                    body: item.text ?? '',
                    url: item.url ?? '',
                    label: item.label ?? '',
                    description: item.description ?? '',
                },
            });
        } catch (failure) {
            told(failure);
        }
    };

    const saveEdit = async (written: Written) => {
        if (editing === null) {
            return;
        }

        setBusy(true);

        try {
            const { item, message } = await askServer<{
                item: AdminContentRow;
                message: string;
            }>(itemUpdate.url(editing.row.id), {
                method: 'PATCH',
                body:
                    written.kind === 'text'
                        ? { body: written.body }
                        : {
                              url: written.url,
                              label: written.label,
                              description: written.description,
                          },
            });
            change(item.id, item);
            toast.success(message);
            setEditing(null);
        } catch (failure) {
            told(failure);
        } finally {
            setBusy(false);
        }
    };

    const replace = async (file: File) => {
        const row = target.current;

        if (
            row === null ||
            !(await confirm({
                description: t('content_library.admin.replace_confirm', {
                    name: row.name,
                }),
                confirmLabel: t('content_library.admin.replace'),
            }))
        ) {
            return;
        }

        setReplacing({ id: row.id, percent: 0 });

        try {
            const kept = await uploadContentFile(file, {
                product: null,
                thumbnail: await thumbnailOf(file),
                partsFrom: PARTS_FROM,
                onProgress: (sent) =>
                    setReplacing({
                        id: row.id,
                        percent: Math.min(
                            99,
                            Math.floor((sent / file.size) * 100),
                        ),
                    }),
                signal: new AbortController().signal,
            });
            const { item, message } = await askServer<{
                item: AdminContentRow;
                message: string;
            }>(itemUpdate.url(row.id), {
                method: 'PATCH',
                body: {
                    file_id: kept.id,
                    thumbnail_id: kept.thumbnail_id,
                    original_name: file.name,
                },
            });
            change(item.id, item);
            toast.success(message);
        } catch (failure) {
            told(failure);
        } finally {
            setReplacing(null);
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
                                {replacing?.id === row.id ? (
                                    <p
                                        role="status"
                                        className="text-muted-foreground text-xs"
                                    >
                                        {t('content_library.admin.replacing', {
                                            percent: replacing.percent,
                                        })}
                                    </p>
                                ) : row.review !== null ? (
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
                                disabled={busy || replacing !== null}
                                onPreview={() => setPreviewing(row.id)}
                                onEdit={() => void edit(row)}
                                onReplace={() => {
                                    target.current = row;
                                    picker.current?.click();
                                }}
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

            <input
                ref={picker}
                type="file"
                accept={accepts.join(',')}
                className="sr-only"
                tabIndex={-1}
                aria-label={t('content_library.admin.replace')}
                onChange={(event) => {
                    const file = event.target.files?.[0];
                    event.target.value = '';

                    if (file) {
                        void replace(file);
                    }
                }}
            />
            <WrittenDialog
                value={editing?.value ?? null}
                types={[]}
                editing
                busy={busy}
                onSave={(written) => void saveEdit(written)}
                onClose={() => setEditing(null)}
            />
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
    onEdit,
    onReplace,
    onAct,
}: {
    row: AdminContentRow;
    can: ContentAbilities;
    disabled: boolean;
    onPreview: () => void;
    onEdit: () => void;
    onReplace: () => void;
    onAct: (doing: 'publish' | 'unpublish' | 'delete') => void;
}) {
    const { t } = useTranslation();
    const written = row.kind === 'text' || row.kind === 'link';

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
                {can.edit && written && (
                    <DropdownMenuItem onSelect={onEdit}>
                        <Pencil aria-hidden="true" />
                        {t(`content_library.admin.edit_${row.kind}`)}
                    </DropdownMenuItem>
                )}
                {can.edit && !written && (
                    <DropdownMenuItem onSelect={onReplace}>
                        <RefreshCw aria-hidden="true" />
                        {t('content_library.admin.replace')}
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
