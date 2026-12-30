import { Link } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    Download,
    Eye,
    EyeOff,
    MoreHorizontal,
    Pencil,
    RefreshCw,
    Send,
    Trash2,
} from '@/components/icons';
import {
    byRelease,
    GroupTabs,
    LibraryCard,
    LoadMore,
    ReleaseCard,
    RowsFailed,
} from '@/components/content-library/collection-parts';
import {
    ContentItemRow,
    ContentItemsBar,
} from '@/components/content-library/content-item-row';
import ContentPreviewDialog from '@/components/content-library/content-preview';
import WrittenDialog, {
    type Written,
} from '@/components/content-library/written-dialog';
import NativeSelect from '@/components/forms/native-select';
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
import { useContentPage } from '@/hooks/use-content-page';
import { useSectionArrival } from '@/hooks/use-page-arrival';
import { useTranslation } from '@/hooks/use-translation';
import {
    askServer,
    libraryChanged,
    momentLabel,
    Refused,
    serialOf,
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
import {
    destroy as destroyRelease,
    edit as editRelease,
    publish as publishRelease,
    unpublish as unpublishRelease,
} from '@/routes/admin/content-library/releases';
import type {
    AdminContentPage,
    AdminContentRow,
    AdminReleaseInfo,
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

/** From this size a replacement file goes in parts. */
const PARTS_FROM = 48 * 1024 * 1024;

/**
 * Everything one product has, for staff, release by release: each item and each
 * release changed from its own line, and any number of items at once.
 */
export default function AdminReleases({
    productId,
    productName,
    contents,
    types,
    accepts,
    can,
}: {
    productId: string;
    productName: string;
    contents: AdminContentPage;
    types: ContentTypes;
    accepts: string[];
    can: ContentAbilities;
}) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    // The one just released from the form.
    const [released] = useState(() =>
        typeof window === 'undefined'
            ? null
            : new URLSearchParams(window.location.search).get('release'),
    );
    const {
        page,
        group,
        failed,
        loading,
        loadingMore,
        choose,
        more,
        change,
        reload,
    } = useContentPage<AdminContentRow, AdminContentPage>({
        url: (query) =>
            productItems.url(productId, {
                query: {
                    // What the list was narrowed to holds here too.
                    ...Object.fromEntries(
                        new URLSearchParams(window.location.search),
                    ),
                    ...query,
                },
            }),
        initial: contents,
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

    const rows = page.data;
    const list = useRef<HTMLDivElement>(null);

    // Another type, or what was just changed, comes up as every section does.
    useSectionArrival(list, loading);
    const chosen = rows.filter((row) => picked.has(row.id));
    const all = rows.length > 0 && chosen.length === rows.length;
    // A picture's link can be what a picture is, not something else (D123).
    const typesOf = (row: AdminContentRow) =>
        row.kind === 'image' && row.by_link
            ? types.image_link
            : types[row.kind];
    const shared =
        chosen.length === 0
            ? []
            : typesOf(chosen[0]).filter((type) =>
                  chosen.every((row) => typesOf(row).includes(type)),
              );

    const toggle = (id: string) =>
        setPicked((now) => {
            const next = new Set(now);

            if (!next.delete(id)) {
                next.add(id);
            }

            return next;
        });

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
            libraryChanged();
            await reload();
        } catch (failure) {
            told(failure);
        } finally {
            setBusy(false);
        }
    };

    /** Something done to a whole release. */
    const release = async (
        url: string,
        method: 'POST' | 'DELETE',
        asking?: 'delete' | 'unpublish',
    ) => {
        if (
            asking !== undefined &&
            !(await confirm({
                description: t(
                    `content_library.admin.${asking}_release_confirm`,
                ),
                confirmLabel: t(`content_library.admin.${asking}`),
            }))
        ) {
            return;
        }

        setBusy(true);

        try {
            const { message } = await askServer<{ message: string }>(url, {
                method,
            });
            toast.success(message);
            libraryChanged();
            await reload();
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
                    // A picture's link is changed as a link is.
                    kind:
                        row.kind === 'text'
                            ? 'text'
                            : row.kind === 'link' || row.by_link
                              ? 'link'
                              : 'file',
                    type: row.type,
                    body: item.text ?? '',
                    url: item.url ?? '',
                    label: item.title ?? '',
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
                              ...(written.kind === 'link' && {
                                  url: written.url,
                              }),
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
        <LibraryCard data-test="admin-collection">
            <ContentItemsBar
                count={chosen.length}
                all={all}
                onAll={
                    rows.length === 0 || !(can.edit || can.delete)
                        ? undefined
                        : () =>
                              setPicked(
                                  all
                                      ? new Set()
                                      : new Set(rows.map((row) => row.id)),
                              )
                }
                onClear={
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setPicked(new Set())}
                    >
                        {t('content_library.clear_selection')}
                    </Button>
                }
                tabs={
                    <GroupTabs
                        counts={page.counts}
                        group={group}
                        onChoose={(next) => {
                            setPicked(new Set());
                            choose(next);
                        }}
                    />
                }
                actions={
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
                        {/* Never while Partners see it: it is unpublished first. */}
                        {can.delete &&
                            chosen.every(
                                (row) => row.status !== 'published',
                            ) && (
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
                    </>
                }
            />

            {failed ? (
                <RowsFailed onRetry={() => void reload()} />
            ) : (
                <div ref={list} aria-busy={loading}>
                    {byRelease(rows).map(([id, items]) => {
                        const info = page.releases[id];

                        return (
                            <ReleaseCard
                                key={id}
                                id={id}
                                marked={id === released}
                                name={
                                    info.title ??
                                    (info.number === null
                                        ? t(
                                              `content_library.admin.${info.status}_release`,
                                          )
                                        : t('content_library.release_name', {
                                              number: serialOf(info.number),
                                          }))
                                }
                                when={
                                    info.status === 'scheduled'
                                        ? t('content_library.admin.goes_out', {
                                              when: momentLabel(
                                                  info.at,
                                                  locale,
                                              ),
                                          })
                                        : momentLabel(info.at, locale)
                                }
                                about={[
                                    info.contents,
                                    info.by &&
                                        t('content_library.admin.by', {
                                            name: info.by,
                                        }),
                                    info.notified &&
                                        t('content_library.admin.notified'),
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                                badges={
                                    <>
                                        {info.latest && (
                                            <StatusPill
                                                tone="success"
                                                label={t(
                                                    'content_library.latest',
                                                )}
                                            />
                                        )}
                                        {info.status === 'unpublished' && (
                                            <StatusPill
                                                tone={STATUS_TONES[info.status]}
                                                label={t(
                                                    `content_library.status.${info.status}`,
                                                )}
                                            />
                                        )}
                                    </>
                                }
                                notes={(
                                    ['notes', 'internal_notes'] as const
                                ).map(
                                    (note) =>
                                        info[note] && (
                                            <p
                                                key={note}
                                                className="mt-1 text-xs whitespace-pre-line"
                                            >
                                                <span className="font-medium">
                                                    {t(
                                                        `content_library.form.${note}`,
                                                    )}
                                                    :{' '}
                                                </span>
                                                {info[note]}
                                            </p>
                                        ),
                                )}
                                actions={
                                    <ReleaseActions
                                        info={info}
                                        can={can}
                                        busy={busy}
                                        onAct={release}
                                    />
                                }
                            >
                                {items.map((row) => (
                                    <ContentItemRow
                                        key={row.id}
                                        row={row}
                                        selected={picked.has(row.id)}
                                        onSelect={
                                            can.edit || can.delete
                                                ? () => toggle(row.id)
                                                : undefined
                                        }
                                        onPreview={() => setPreviewing(row.id)}
                                        status={
                                            row.status === info.status
                                                ? undefined
                                                : t(
                                                      `content_library.status.${row.status}`,
                                                  )
                                        }
                                        note={
                                            replacing?.id === row.id
                                                ? t(
                                                      'content_library.admin.replacing',
                                                      {
                                                          percent:
                                                              replacing.percent,
                                                      },
                                                  )
                                                : row.review !== null && (
                                                      <span className="text-warning">
                                                          {t(
                                                              'content_library.admin.review_flag',
                                                          )}
                                                      </span>
                                                  )
                                        }
                                    >
                                        <span
                                            className="text-muted-foreground flex w-14 shrink-0 items-center justify-end gap-1 text-xs tabular-nums max-lg:hidden"
                                            title={t(
                                                'content_library.columns.downloads',
                                            )}
                                        >
                                            <Download
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                            <span className="sr-only">
                                                {t(
                                                    'content_library.columns.downloads',
                                                )}
                                            </span>
                                            {row.downloads}
                                        </span>
                                        <span className="flex w-28 shrink-0 justify-end max-sm:hidden">
                                            {/* Only where it is not as its release is. */}
                                            {row.status !== info.status && (
                                                <StatusPill
                                                    tone={
                                                        STATUS_TONES[row.status]
                                                    }
                                                    label={t(
                                                        `content_library.status.${row.status}`,
                                                    )}
                                                />
                                            )}
                                        </span>
                                        <RowMenu
                                            row={row}
                                            can={can}
                                            disabled={
                                                busy || replacing !== null
                                            }
                                            onPreview={() =>
                                                setPreviewing(row.id)
                                            }
                                            onEdit={() => void edit(row)}
                                            onReplace={() => {
                                                target.current = row;
                                                picker.current?.click();
                                            }}
                                            onAct={(doing) =>
                                                void act(doing, [row])
                                            }
                                        />
                                    </ContentItemRow>
                                ))}
                            </ReleaseCard>
                        );
                    })}
                    {rows.length === 0 && (
                        <p className="text-muted-foreground border-t p-8 text-center text-sm">
                            {t('content_library.none_of_type')}
                        </p>
                    )}
                    {page.next !== null && (
                        <LoadMore
                            busy={loadingMore}
                            onClick={() => void more()}
                        />
                    )}
                </div>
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
        </LibraryCard>
    );
}

/** What can be done with a whole release, by where it stands. */
function ReleaseActions({
    info,
    can,
    busy,
    onAct,
}: {
    info: AdminReleaseInfo;
    can: ContentAbilities;
    busy: boolean;
    onAct: (
        url: string,
        method: 'POST' | 'DELETE',
        asking?: 'delete' | 'unpublish',
    ) => Promise<void>;
}) {
    const { t } = useTranslation();
    const goOut = () => void onAct(publishRelease.url(info.id), 'POST');

    return (
        <>
            {info.editable && can.publish && (
                <>
                    <Button size="sm" variant="outline" asChild>
                        <Link href={editRelease(info.id)}>
                            <Pencil aria-hidden="true" />
                            {t('content_library.admin.edit_release')}
                        </Link>
                    </Button>
                    <Button size="sm" disabled={busy} onClick={goOut}>
                        <Send aria-hidden="true" />
                        {t('content_library.form.now')}
                    </Button>
                </>
            )}
            {info.status === 'unpublished' && can.publish && (
                <Button
                    size="sm"
                    variant="outline"
                    disabled={busy}
                    onClick={goOut}
                >
                    <Send aria-hidden="true" />
                    {t('content_library.admin.publish')}
                </Button>
            )}
            {info.status === 'published' && can.edit && (
                <Button
                    size="sm"
                    variant="outline"
                    disabled={busy}
                    onClick={() =>
                        void onAct(
                            unpublishRelease.url(info.id),
                            'POST',
                            'unpublish',
                        )
                    }
                >
                    <EyeOff aria-hidden="true" />
                    {t('content_library.admin.unpublish')}
                </Button>
            )}
            {can.delete && info.status !== 'published' && (
                <Button
                    size="icon"
                    variant="ghost"
                    className="size-8 max-sm:w-10 max-sm:flex-none!"
                    disabled={busy}
                    title={t('content_library.admin.delete')}
                    aria-label={t('content_library.admin.delete')}
                    onClick={() =>
                        void onAct(
                            destroyRelease.url(info.id),
                            'DELETE',
                            'delete',
                        )
                    }
                >
                    <Trash2 aria-hidden="true" />
                </Button>
            )}
        </>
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
    const written = row.kind === 'text' || row.kind === 'link' || row.by_link;

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    size="icon"
                    variant="ghost"
                    className="size-8 max-sm:size-10"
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
                        {t(
                            `content_library.admin.edit_${row.by_link ? 'link' : row.kind}`,
                        )}
                    </DropdownMenuItem>
                )}
                {can.edit && !written && (
                    <DropdownMenuItem onSelect={onEdit}>
                        <Pencil aria-hidden="true" />
                        {t('content_library.admin.edit_about')}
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
                {can.delete && row.status !== 'published' && (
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
