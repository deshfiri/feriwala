import { Copy, Download, ExternalLink, Eye, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    byRelease,
    GroupTabs,
    LoadMore,
    ReleaseCard,
    RowsFailed,
} from '@/components/content-library/collection-parts';
import {
    ContentItemRow,
    ContentItemsBar,
} from '@/components/content-library/content-item-row';
import ContentPreviewDialog from '@/components/content-library/content-preview';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';
import { useContentPage } from '@/hooks/use-content-page';
import { useTranslation } from '@/hooks/use-translation';
import {
    askServer,
    libraryChanged,
    momentLabel,
    Refused,
    serialOf,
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

/** The words on a computer, the picture alone on a phone. */
const ROW_ACTION = 'max-sm:size-10 sm:w-29';

/** What a ZIP is asked for: everything, one type, one release, or the ones chosen. */
type Wanted = { group?: string; release?: string; ids?: string[] };

/**
 * Everything one product has, for a Partner, release by release: seen, saved,
 * copied or opened from its own line, or together as a ZIP. What is used stops
 * being new.
 */
export default function PartnerReleases({
    slug,
    contents,
    release,
    onSeen,
}: {
    slug: string;
    contents: ContentPage;
    /** The release a notification pointed at. */
    release: string | null;
    /** Told how many new ones have just been used. */
    onSeen: (many: number) => void;
}) {
    const { t, locale } = useTranslation();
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
    } = useContentPage<ContentRow, ContentPage>({
        url: (query) => productItems.url(slug, { query }),
        initial: contents,
    });
    const [chosen, setChosen] = useState<Set<string>>(new Set());
    const [previewing, setPreviewing] = useState<string | null>(null);
    const [, copy] = useClipboard();
    const rows = page.data;
    const zip = useArchive(slug, (what) => {
        const fresh = rows.filter(
            (row) =>
                row.is_new &&
                row.kind !== 'link' &&
                (what.ids?.includes(row.id) ??
                    ((what.release ?? row.release) === row.release &&
                        (what.group ?? row.group) === row.group)),
        );
        fresh.forEach((row) => change(row.id, { is_new: false }));
        libraryChanged();
        onSeen(fresh.length);
    });

    // A notification leads to its release, wherever it stands on the page.
    useEffect(() => {
        if (release !== null) {
            document
                .getElementById(`release-${release}`)
                ?.scrollIntoView({ block: 'start' });
        }
    }, [release]);

    const savable = rows.filter((row) => row.kind !== 'link');
    const allChosen =
        savable.length > 0 && savable.every((row) => chosen.has(row.id));

    /** `tell` is false when the server knows already, from the request itself. */
    const used = (id: string, tell = true) => {
        if (rows.find((row) => row.id === id)?.is_new) {
            change(id, { is_new: false });
            libraryChanged();
            onSeen(1);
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
        <div className="space-y-4" data-test="content-collection">
            <div className="bg-card overflow-hidden rounded-xl border shadow-xs">
                <ContentItemsBar
                    count={chosen.size}
                    all={allChosen}
                    onAll={
                        savable.length === 0
                            ? undefined
                            : () =>
                                  setChosen(
                                      allChosen
                                          ? new Set()
                                          : new Set(
                                                savable.map((row) => row.id),
                                            ),
                                  )
                    }
                    onClear={
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => setChosen(new Set())}
                        >
                            {t('content_library.clear_selection')}
                        </Button>
                    }
                    tabs={
                        <GroupTabs
                            counts={page.counts}
                            group={group}
                            onChoose={(next) => {
                                setChosen(new Set());
                                choose(next);
                            }}
                        />
                    }
                    actions={
                        <Button
                            size="sm"
                            disabled={zip.busy}
                            onClick={saveChosen}
                        >
                            <Download aria-hidden="true" />
                            {t('content_library.partner.download_selected')}
                        </Button>
                    }
                    aside={
                        savable.length > 0 && (
                            <Button
                                size="sm"
                                className="max-sm:w-full"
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
                        )
                    }
                />

                <ArchiveLine zip={zip} />
            </div>

            {failed ? (
                <RowsFailed onRetry={() => void reload()} />
            ) : (
                <div
                    aria-busy={loading}
                    className={cn(
                        'space-y-4 transition-opacity',
                        loading && 'opacity-60',
                    )}
                >
                    {byRelease(rows).map(([id, items]) => {
                        const info = page.releases[id];

                        return (
                            <ReleaseCard
                                key={id}
                                id={id}
                                marked={id === release}
                                name={
                                    info.title ??
                                    t('content_library.release_name', {
                                        number: serialOf(info.number),
                                    })
                                }
                                when={momentLabel(info.at, locale)}
                                about={info.contents}
                                badges={
                                    info.latest && (
                                        <StatusPill
                                            tone="success"
                                            label={t('content_library.latest')}
                                        />
                                    )
                                }
                                actions={
                                    items.some(
                                        (row) => row.kind !== 'link',
                                    ) && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={zip.busy}
                                            onClick={() =>
                                                void zip.ask({ release: id })
                                            }
                                        >
                                            <Download aria-hidden="true" />
                                            {t(
                                                'content_library.partner.download_release',
                                            )}
                                        </Button>
                                    )
                                }
                            >
                                {items.map((row) => (
                                    <ContentItemRow
                                        key={row.id}
                                        row={row}
                                        selected={chosen.has(row.id)}
                                        selectable={row.kind !== 'link'}
                                        onSelect={() => toggle(row.id)}
                                        onPreview={() => setPreviewing(row.id)}
                                        badge={
                                            row.is_new && (
                                                <StatusPill
                                                    tone="info"
                                                    label={t(
                                                        'content_library.new',
                                                    )}
                                                />
                                            )
                                        }
                                    >
                                        <div className="flex shrink-0 justify-end gap-1 sm:w-60">
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                // On a phone the row itself opens it.
                                                className="max-sm:hidden"
                                                onClick={() =>
                                                    setPreviewing(row.id)
                                                }
                                            >
                                                <Eye aria-hidden="true" />
                                                {t(
                                                    'content_library.actions.preview',
                                                )}
                                            </Button>
                                            <RowAction
                                                row={row}
                                                onSave={() => save(row.id)}
                                                onCopy={() =>
                                                    void copyText(row)
                                                }
                                                onOpen={() => used(row.id)}
                                            />
                                        </div>
                                    </ContentItemRow>
                                ))}
                            </ReleaseCard>
                        );
                    })}
                    {page.next !== null && (
                        <LoadMore
                            busy={loadingMore}
                            onClick={() => void more()}
                        />
                    )}
                </div>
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
            <Button size="sm" variant="outline" className={ROW_ACTION} asChild>
                <a
                    href={row.link}
                    target="_blank"
                    rel="noopener noreferrer"
                    onClick={onOpen}
                >
                    <ExternalLink aria-hidden="true" />
                    <span className="max-sm:sr-only">
                        {t('content_library.actions.open')}
                    </span>
                </a>
            </Button>
        );
    }

    if (row.kind === 'text') {
        return (
            <Button
                size="sm"
                variant="outline"
                className={ROW_ACTION}
                onClick={onCopy}
            >
                <Copy aria-hidden="true" />
                <span className="max-sm:sr-only">
                    {t('content_library.actions.copy')}
                </span>
            </Button>
        );
    }

    return (
        <Button
            size="sm"
            variant="outline"
            className={ROW_ACTION}
            onClick={onSave}
        >
            <Download aria-hidden="true" />
            <span className="max-sm:sr-only">
                {t('content_library.actions.download')}
            </span>
        </Button>
    );
}

/** A ZIP asked for: followed until it is ready, then saved without being asked again. */
function useArchive(slug: string, onSaving: (what: Wanted) => void) {
    const { t } = useTranslation();
    const [state, setState] = useState<ContentArchive | null>(null);
    const [asking, setAsking] = useState(false);
    const last = useRef<Wanted>({});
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

    const ask = async (what: Wanted) => {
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
