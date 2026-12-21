import { Copy, Download, ExternalLink, Eye, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    GroupTabs,
    LoadMore,
    RowsFailed,
    RowsLoading,
} from '@/components/content-library/collection-parts';
import ContentPreviewDialog from '@/components/content-library/content-preview';
import ContentThumb from '@/components/content-library/content-thumb';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { useClipboard } from '@/hooks/use-clipboard';
import { useContentPage } from '@/hooks/use-content-page';
import { useTranslation } from '@/hooks/use-translation';
import {
    askServer,
    dateLabel,
    formatBytes,
    Refused,
    startDownload,
} from '@/lib/content-library';
import { cn } from '@/lib/utils';
import {
    download as archiveDownload,
    show as archiveState,
} from '@/routes/content-library/archives';
import {
    download as itemDownload,
    seen as itemSeen,
    show as itemShow,
} from '@/routes/content-library/items';
import { items as productItems } from '@/routes/content-library/products';
import { store as askForArchive } from '@/routes/content-library/products/archives';
import type {
    ContentArchive,
    ContentPage,
    ContentPreview,
    ContentRow,
} from '@/types/content-library';

/** How often a ZIP being prepared is asked after. */
const ASK_AGAIN_MS = 1500;

/**
 * Everything one product has, for a Partner: seen, saved, copied or opened from
 * its own row, one at a time or as a ZIP. What is used stops being new.
 */
export default function PartnerCollection({
    slug,
    total,
    initial,
    release,
    onSeen,
    onArchived,
}: {
    slug: string;
    total: number;
    initial?: ContentPage;
    /** The release a notification pointed at: its rows are marked. */
    release?: string | null;
    /** Told when something new has been used. */
    onSeen?: () => void;
    /** Told when a ZIP is being saved: all that is in it has been used. */
    onArchived?: () => void;
}) {
    const { t, locale } = useTranslation();
    const { page, group, failed, loadingMore, choose, more, change, reload } =
        useContentPage<ContentRow>({
            url: (query) => productItems.url(slug, { query }),
            initial,
            total,
        });
    const [chosen, setChosen] = useState<Set<string>>(new Set());
    const [previewing, setPreviewing] = useState<string | null>(null);
    const [, copy] = useClipboard();
    const rows = page?.data ?? [];
    const zip = useArchive(slug, ({ group: only, ids }) => {
        rows.filter(
            (row) =>
                row.is_new &&
                row.kind !== 'link' &&
                (ids?.includes(row.id) ?? (only ?? row.group) === row.group),
        ).forEach((row) => change(row.id, { is_new: false }));
        onArchived?.();
    });

    const savable = rows.filter((row) => row.kind !== 'link');
    const allChosen =
        savable.length > 0 && savable.every((row) => chosen.has(row.id));

    /** `tell` is false when the server knows already, from the request itself. */
    const used = (id: string, tell = true) => {
        if (rows.find((row) => row.id === id)?.is_new) {
            change(id, { is_new: false });
            onSeen?.();
        }

        if (tell) {
            void askServer(itemSeen.url(id), { method: 'POST' }).catch(
                () => {},
            );
        }
    };

    const save = (id: string) => {
        startDownload(itemDownload.url(id));
        used(id, false);
    };

    const saveChosen = () => {
        const ids = [...chosen];
        setChosen(new Set());

        if (ids.length === 1) {
            save(ids[0]);
        } else {
            void zip.ask({ ids });
        }
    };

    const copyText = async (row: ContentRow) => {
        try {
            const item = await askServer<ContentPreview>(itemShow.url(row.id));

            if (await copy(item.text ?? '')) {
                toast.success(t('content_library.actions.copied'));
            }

            used(row.id, false);
        } catch {
            toast.error(t('content_library.errors.failed'));
        }
    };

    const toggle = (id: string) =>
        setChosen((now) => {
            const next = new Set(now);

            if (!next.delete(id)) {
                next.add(id);
            }

            return next;
        });

    const isFile = (kind: string) => !['', 'links'].includes(kind);

    return (
        <div data-test="content-collection">
            <div className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 sm:px-4">
                {chosen.size > 0 ? (
                    <div className="flex flex-wrap items-center gap-2 text-sm">
                        <span className="font-medium">
                            {t('content_library.selected', {
                                count: chosen.size,
                            })}
                        </span>
                        <Button
                            size="sm"
                            disabled={zip.busy}
                            onClick={saveChosen}
                        >
                            <Download aria-hidden="true" />
                            {t('content_library.partner.download_selected')}
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setChosen(new Set())}
                        >
                            {t('content_library.clear_selection')}
                        </Button>
                    </div>
                ) : page === null ? (
                    <span />
                ) : (
                    <GroupTabs
                        counts={page.counts}
                        group={group}
                        onChoose={choose}
                    />
                )}
                {savable.length > 0 && (
                    <div className="flex items-center gap-3 max-sm:w-full max-sm:justify-between">
                        <label className="flex items-center gap-2 text-xs">
                            <Checkbox
                                checked={allChosen}
                                onCheckedChange={() =>
                                    setChosen(
                                        allChosen
                                            ? new Set()
                                            : new Set(
                                                  savable.map((row) => row.id),
                                              ),
                                    )
                                }
                            />
                            {t('content_library.select_all')}
                        </label>
                        {group !== 'links' && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={zip.busy}
                                onClick={() =>
                                    void zip.ask(isFile(group) ? { group } : {})
                                }
                            >
                                <Download aria-hidden="true" />
                                {isFile(group)
                                    ? t(
                                          'content_library.partner.download_group',
                                          {
                                              group: t(
                                                  `content_library.groups.${group}`,
                                              ).toLowerCase(),
                                          },
                                      )
                                    : t('content_library.partner.download_all')}
                            </Button>
                        )}
                    </div>
                )}
            </div>

            <ArchiveLine zip={zip} />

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
                            className={cn(
                                'flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2 sm:min-h-14 sm:flex-nowrap sm:px-4',
                                release === row.release && 'bg-primary/5',
                            )}
                        >
                            <Checkbox
                                checked={chosen.has(row.id)}
                                disabled={row.kind === 'link'}
                                onCheckedChange={() => toggle(row.id)}
                                aria-label={t('content_library.select', {
                                    name: row.name,
                                })}
                            />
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
                            <div className="min-w-0 flex-1">
                                <p className="flex items-center gap-2 text-sm font-medium">
                                    <span className="truncate">{row.name}</span>
                                    {row.is_new && (
                                        <StatusPill
                                            tone="info"
                                            label={t('content_library.new')}
                                        />
                                    )}
                                </p>
                                {(row.excerpt ?? row.label) && (
                                    <p className="text-muted-foreground truncate text-xs">
                                        {row.excerpt ?? row.label}
                                    </p>
                                )}
                                <p className="text-muted-foreground text-xs sm:hidden">
                                    {[
                                        row.format,
                                        row.size && formatBytes(row.size),
                                        row.published_at &&
                                            dateLabel(row.published_at, locale),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                            </div>
                            <span className="w-14 shrink-0 max-sm:hidden">
                                {row.format && (
                                    <span className="text-muted-foreground bg-muted rounded px-1.5 py-0.5 text-xs font-medium">
                                        {row.format}
                                    </span>
                                )}
                            </span>
                            <span className="text-muted-foreground w-18 shrink-0 text-right text-xs tabular-nums max-sm:hidden">
                                {row.size && formatBytes(row.size)}
                            </span>
                            <span className="text-muted-foreground w-24 shrink-0 text-right text-xs max-md:hidden">
                                {row.published_at &&
                                    dateLabel(row.published_at, locale)}
                            </span>
                            <div className="flex shrink-0 justify-end gap-1 max-sm:w-full max-sm:*:h-9 max-sm:*:flex-1 sm:w-60">
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => setPreviewing(row.id)}
                                >
                                    <Eye aria-hidden="true" />
                                    {t('content_library.actions.preview')}
                                </Button>
                                <RowAction
                                    row={row}
                                    onSave={() => save(row.id)}
                                    onCopy={() => void copyText(row)}
                                    onOpen={() => used(row.id)}
                                />
                            </div>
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
                load={async (id) => {
                    const item = await askServer<ContentPreview>(
                        itemShow.url(id),
                    );
                    used(id, false);

                    return item;
                }}
                downloadUrl={(id) => itemDownload.url(id)}
            />
        </div>
    );
}

/** The one thing a row is mostly for: saving a file, copying words, opening a link. */
function RowAction({
    row,
    onSave,
    onCopy,
    onOpen,
}: {
    row: ContentRow;
    onSave: () => void;
    onCopy: () => void;
    onOpen: () => void;
}) {
    const { t } = useTranslation();

    if (row.link !== null) {
        return (
            <Button size="sm" variant="outline" asChild>
                <a
                    href={row.link}
                    target="_blank"
                    rel="noopener noreferrer"
                    onClick={onOpen}
                >
                    <ExternalLink aria-hidden="true" />
                    {t('content_library.actions.open')}
                </a>
            </Button>
        );
    }

    if (row.kind === 'text') {
        return (
            <Button size="sm" variant="outline" onClick={onCopy}>
                <Copy aria-hidden="true" />
                {t('content_library.actions.copy')}
            </Button>
        );
    }

    return (
        <Button size="sm" variant="outline" onClick={onSave}>
            <Download aria-hidden="true" />
            {t('content_library.actions.download')}
        </Button>
    );
}

/** A ZIP asked for: followed until it is ready, then saved without being asked again. */
function useArchive(
    slug: string,
    onSaving: (what: { group?: string; ids?: string[] }) => void,
) {
    const { t } = useTranslation();
    const [state, setState] = useState<ContentArchive | null>(null);
    const [asking, setAsking] = useState(false);
    const last = useRef<{ group?: string; ids?: string[] }>({});
    const underway =
        state?.status === 'pending' || state?.status === 'preparing';

    const take = (next: ContentArchive) => {
        setState(next);

        if (next.status === 'ready') {
            startDownload(archiveDownload.url(next.id));
            onSaving(last.current);
        }
    };
    const taking = useRef(take);

    useEffect(() => {
        taking.current = take;
    });

    useEffect(() => {
        if (state === null || !underway) {
            return;
        }

        let left = false;
        const timer = setTimeout(() => {
            askServer<ContentArchive>(archiveState.url(state.id)).then(
                (next) => !left && taking.current(next),
                (failure) => {
                    if (left) {
                        return;
                    }

                    // Not there any more; anything else may be a moment's trouble.
                    setState(
                        failure instanceof Refused && failure.status === 404
                            ? { ...state, status: 'failed', failure: null }
                            : { ...state },
                    );
                },
            );
        }, ASK_AGAIN_MS);

        return () => {
            left = true;
            clearTimeout(timer);
        };
    }, [state, underway]);

    const ask = async (what: { group?: string; ids?: string[] }) => {
        last.current = what;
        setAsking(true);

        try {
            take(
                await askServer<ContentArchive>(askForArchive.url(slug), {
                    method: 'POST',
                    body: what,
                }),
            );
        } catch (failure) {
            toast.error(
                (failure instanceof Refused && failure.message) ||
                    t('content_library.errors.failed'),
            );
        } finally {
            setAsking(false);
        }
    };

    return {
        state,
        busy: asking || underway,
        ask,
        again: () => void ask(last.current),
        close: () => setState(null),
    };
}

function ArchiveLine({ zip }: { zip: ReturnType<typeof useArchive> }) {
    const { t } = useTranslation();
    const { state } = zip;

    if (state === null) {
        return null;
    }

    const done = state.status === 'ready' || state.status === 'failed';

    return (
        <div
            role="status"
            className="bg-muted/50 flex flex-wrap items-center gap-x-3 gap-y-2 border-t px-3 py-2 text-sm sm:px-4"
        >
            <div className="min-w-0 flex-1">
                {state.status === 'ready' ? (
                    <>
                        {t('content_library.archive.ready')}
                        {state.skipped.length > 0 && (
                            <span className="text-warning block text-xs">
                                {t('content_library.archive.skipped', {
                                    count: state.skipped.length,
                                    names: state.skipped.join(', '),
                                })}
                            </span>
                        )}
                    </>
                ) : state.status === 'failed' ? (
                    <span className="text-danger">
                        {state.failure ?? t('content_library.archive.failed')}
                    </span>
                ) : (
                    <>
                        {t('content_library.archive.preparing', {
                            count: t('content_library.counted.files', {
                                count: state.files,
                            }),
                            percent: state.percent,
                        })}
                        <span className="bg-border mt-1.5 block h-1 max-w-sm overflow-hidden rounded-full">
                            <span
                                className="bg-primary block h-full origin-left transition-transform duration-500"
                                style={{
                                    transform: `scaleX(${state.percent / 100})`,
                                }}
                            />
                        </span>
                    </>
                )}
            </div>
            {state.status === 'ready' && (
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => startDownload(archiveDownload.url(state.id))}
                >
                    <Download aria-hidden="true" />
                    {t('content_library.archive.again')}
                </Button>
            )}
            {state.status === 'failed' && (
                <Button size="sm" variant="outline" onClick={zip.again}>
                    {t('content_library.try_again')}
                </Button>
            )}
            {done && (
                <Button
                    size="icon"
                    variant="ghost"
                    className="size-8"
                    onClick={zip.close}
                    aria-label={t('content_library.form.cancel')}
                >
                    <X />
                </Button>
            )}
        </div>
    );
}
