import { useCallback, useEffect, useRef, useState } from 'react';
import type { KeyboardEvent, TouchEvent } from 'react';
import { toast } from 'sonner';
import {
    ChevronLeft,
    ChevronRight,
    Copy,
    Download,
    ExternalLink,
    Maximize,
    ZoomIn,
    ZoomOut,
} from '@/components/icons';
import ContentAbout from '@/components/content-library/content-about';
import ContentThumb from '@/components/content-library/content-thumb';
import NativeSelect from '@/components/forms/native-select';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslation } from '@/hooks/use-translation';
import {
    formatBytes,
    startDownload,
    type LoadPreview,
} from '@/lib/content-library';
import type { ContentPreview as Preview } from '@/types/content-library';

const SPEEDS = [0.5, 1, 1.25, 1.5, 2];
const ZOOMS = [1, 1.5, 2, 3];

/** The words a post is made of, as a social network takes them. */
const about = (item: Preview) =>
    [item.title, item.description_text].filter(Boolean).join('\n\n');

/**
 * Copied twice over: plain for a social network, which has no headings or tables,
 * and laid out for an email or a document. False where the browser cannot.
 */
async function copyLaidOut(
    text: string,
    { title, description }: Preview,
): Promise<boolean> {
    try {
        const heading = document.createElement('p');
        heading.textContent = title ?? '';
        const html = (title ? heading.outerHTML : '') + (description ?? '');
        await navigator.clipboard.write([
            new ClipboardItem({
                'text/plain': new Blob([text], { type: 'text/plain' }),
                'text/html': new Blob([html], { type: 'text/html' }),
            }),
        ]);

        return true;
    } catch {
        return false;
    }
}

/** How far a finger goes before it means the next one. */
const SWIPE = 60;

/**
 * One item opened over the list, with the ones before and after it a key, a
 * press or a swipe away. Only the item that is open is ever loaded, and closing
 * or moving on takes a playing video with it.
 */
export default function ContentPreviewDialog({
    ids,
    open,
    onOpen,
    load,
    downloadUrl,
    onUsed,
}: {
    /** What can be stepped through, in the order of the list. */
    ids: string[];
    /** The one that is open, or null. */
    open: string | null;
    onOpen: (id: string | null) => void;
    load: LoadPreview;
    /** Where one is saved from; absent while files are still being uploaded. */
    downloadUrl?: (id: string) => string;
    /** Copied or opened elsewhere from here. */
    onUsed?: (id: string) => void;
}) {
    const { t } = useTranslation();
    const [shown, setShown] = useState<{
        id: string;
        item: Preview | null;
        failed: boolean;
    } | null>(null);
    const [zoom, setZoom] = useState(0);
    const [, copy] = useClipboard();
    const stage = useRef<HTMLDivElement>(null);
    const touch = useRef<number | null>(null);
    const loading = useRef(load);

    useEffect(() => {
        loading.current = load;
    });

    useEffect(() => {
        if (open === null) {
            return;
        }

        let left = false;
        setZoom(0);
        setShown({ id: open, item: null, failed: false });
        loading.current(open).then(
            (item) => !left && setShown({ id: open, item, failed: false }),
            () => !left && setShown({ id: open, item: null, failed: true }),
        );

        return () => {
            left = true;
        };
    }, [open]);

    const place = open === null ? -1 : ids.indexOf(open);
    const step = useCallback(
        (by: number) => {
            const next = ids[place + by];

            if (place !== -1 && next !== undefined) {
                onOpen(next);
            }
        },
        [ids, place, onOpen],
    );

    const item = shown !== null && shown.id === open ? shown.item : null;

    const onKeyDown = (event: KeyboardEvent) => {
        // A player's own arrows seek, and a select's own choose.
        if (
            event.target instanceof HTMLVideoElement ||
            event.target instanceof HTMLSelectElement
        ) {
            return;
        }

        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            step(event.key === 'ArrowLeft' ? -1 : 1);
        }
    };

    const swipe = {
        onTouchStart: (event: TouchEvent) => {
            touch.current =
                event.touches.length === 1 && zoom === 0
                    ? event.touches[0].clientX
                    : null;
        },
        onTouchEnd: (event: TouchEvent) => {
            const from = touch.current;
            touch.current = null;

            if (from !== null) {
                const by = event.changedTouches[0].clientX - from;

                if (Math.abs(by) > SWIPE) {
                    step(by > 0 ? -1 : 1);
                }
            }
        },
    };

    const say = async (text: string, message: string, laidOut?: Preview) => {
        if (
            (laidOut !== undefined && (await copyLaidOut(text, laidOut))) ||
            (await copy(text))
        ) {
            toast.success(message);

            if (open !== null) {
                onUsed?.(open);
            }
        }
    };

    return (
        <Dialog
            open={open !== null}
            onOpenChange={(next) => !next && onOpen(null)}
        >
            <DialogContent
                className="flex max-h-[92dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-4xl"
                onKeyDown={onKeyDown}
                data-test="content-preview"
            >
                <header className="flex items-center gap-3 border-b px-4 py-3 pr-12">
                    <div className="min-w-0 flex-1">
                        <DialogTitle className="truncate text-sm leading-5">
                            {item?.name ?? t('content_library.actions.preview')}
                        </DialogTitle>
                        <DialogDescription className="truncate text-xs">
                            {[
                                item?.product,
                                item?.format,
                                item?.size ? formatBytes(item.size) : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </DialogDescription>
                    </div>
                </header>

                <div
                    ref={stage}
                    className="bg-muted/40 relative flex min-h-56 flex-1 items-center justify-center overflow-hidden"
                    {...swipe}
                >
                    {shown?.failed ? (
                        <p
                            role="alert"
                            className="text-muted-foreground p-8 text-sm"
                        >
                            {t('content_library.preview.failed')}
                        </p>
                    ) : item === null ? (
                        <Spinner className="size-6" />
                    ) : (
                        <Body item={item} zoom={ZOOMS[zoom]} />
                    )}

                    {ids.length > 1 && (
                        <>
                            <Button
                                variant="outline"
                                size="icon"
                                className="absolute top-1/2 left-2 -translate-y-1/2 rounded-full"
                                disabled={place <= 0}
                                onClick={() => step(-1)}
                                aria-label={t(
                                    'content_library.preview.previous',
                                )}
                            >
                                <ChevronLeft />
                            </Button>
                            <Button
                                variant="outline"
                                size="icon"
                                className="absolute top-1/2 right-2 -translate-y-1/2 rounded-full"
                                disabled={place === ids.length - 1}
                                onClick={() => step(1)}
                                aria-label={t('content_library.preview.next')}
                            >
                                <ChevronRight />
                            </Button>
                        </>
                    )}
                </div>

                <footer className="flex flex-wrap items-center gap-2 border-t px-4 py-3">
                    {item !== null && (item.title || item.description) && (
                        <div
                            tabIndex={0}
                            className="max-h-[30dvh] w-full overflow-y-auto outline-none"
                        >
                            <ContentAbout
                                title={item.title}
                                html={item.description}
                            />
                        </div>
                    )}
                    {item?.kind === 'image' && (
                        <>
                            <Button
                                variant="outline"
                                size="icon"
                                className="size-8"
                                disabled={zoom === 0}
                                onClick={() => setZoom(zoom - 1)}
                                aria-label={t(
                                    'content_library.preview.zoom_out',
                                )}
                            >
                                <ZoomOut />
                            </Button>
                            <Button
                                variant="outline"
                                size="icon"
                                className="size-8"
                                disabled={zoom === ZOOMS.length - 1}
                                onClick={() => setZoom(zoom + 1)}
                                aria-label={t(
                                    'content_library.preview.zoom_in',
                                )}
                            >
                                <ZoomIn />
                            </Button>
                            <Button
                                variant="outline"
                                size="icon"
                                className="size-8 max-sm:hidden"
                                onClick={() =>
                                    void stage.current?.requestFullscreen?.()
                                }
                                aria-label={t(
                                    'content_library.preview.fullscreen',
                                )}
                            >
                                <Maximize />
                            </Button>
                        </>
                    )}
                    {item?.kind === 'video' && item.url !== null && (
                        <NativeSelect
                            size="sm"
                            className="w-auto"
                            defaultValue="1"
                            key={item.id}
                            aria-label={t('content_library.preview.speed')}
                            onChange={(event) => {
                                const player =
                                    stage.current?.querySelector('video');

                                if (player) {
                                    player.playbackRate = Number(
                                        event.target.value,
                                    );
                                }
                            }}
                        >
                            {SPEEDS.map((speed) => (
                                <option key={speed} value={speed}>
                                    {speed}×
                                </option>
                            ))}
                        </NativeSelect>
                    )}

                    {item !== null && open !== null && (
                        <div className="ml-auto flex flex-wrap justify-end gap-2">
                            {about(item) !== '' && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        void say(
                                            about(item),
                                            t('content_library.actions.copied'),
                                            item,
                                        )
                                    }
                                >
                                    <Copy aria-hidden="true" />
                                    {t('content_library.actions.copy_about')}
                                </Button>
                            )}
                            {item.kind === 'text' && item.text !== null && (
                                <Button
                                    size="sm"
                                    onClick={() =>
                                        void say(
                                            item.text ?? '',
                                            t('content_library.actions.copied'),
                                        )
                                    }
                                >
                                    <Copy aria-hidden="true" />
                                    {t('content_library.actions.copy')}
                                </Button>
                            )}
                            {item.kind === 'link' && item.url !== null && (
                                <>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            void say(
                                                item.url ?? '',
                                                t(
                                                    'content_library.actions.copied',
                                                ),
                                            )
                                        }
                                    >
                                        <Copy aria-hidden="true" />
                                        {t('content_library.actions.copy_link')}
                                    </Button>
                                    <Button size="sm" asChild>
                                        <a
                                            href={item.url}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            onClick={() => onUsed?.(open)}
                                        >
                                            <ExternalLink aria-hidden="true" />
                                            {t('content_library.actions.open')}
                                        </a>
                                    </Button>
                                </>
                            )}
                            {item.kind !== 'link' && downloadUrl && (
                                <Button
                                    size="sm"
                                    variant={
                                        item.kind === 'text'
                                            ? 'outline'
                                            : 'default'
                                    }
                                    onClick={() =>
                                        startDownload(downloadUrl(open))
                                    }
                                >
                                    <Download aria-hidden="true" />
                                    {t(
                                        item.kind === 'text'
                                            ? 'content_library.actions.download_txt'
                                            : 'content_library.actions.download',
                                    )}
                                </Button>
                            )}
                        </div>
                    )}
                </footer>
            </DialogContent>
        </Dialog>
    );
}

function Body({ item, zoom }: { item: Preview; zoom: number }) {
    const { t } = useTranslation();
    // Some kinds are for programs, not browsers: said so, and still saved.
    const [unseen, setUnseen] = useState<string | null>(null);

    if (item.kind === 'video' && item.url !== null && unseen !== item.id) {
        return (
            <video
                key={item.id}
                src={item.url}
                controls
                autoPlay
                playsInline
                controlsList="nodownload"
                onError={() => setUnseen(item.id)}
                className="max-h-[68dvh] w-full bg-black"
            />
        );
    }

    if (item.kind === 'image' && item.url !== null && unseen !== item.id) {
        return (
            <div className="h-[68dvh] w-full overflow-auto overscroll-contain">
                <img
                    key={item.id}
                    src={item.url}
                    alt={item.title ?? item.name}
                    // Shown from the other website, which is told nothing of Banij (D123).
                    referrerPolicy={item.by_link ? 'no-referrer' : undefined}
                    onError={() => setUnseen(item.id)}
                    className="object-contain"
                    style={{
                        width: `${zoom * 100}%`,
                        height: `${zoom * 100}%`,
                        maxWidth: 'none',
                    }}
                />
            </div>
        );
    }

    if (item.kind === 'text') {
        return (
            <p
                tabIndex={0}
                className="bg-background max-h-[68dvh] w-full self-stretch overflow-y-auto px-6 py-5 text-sm leading-7 break-words whitespace-pre-wrap outline-none sm:px-14"
            >
                {item.text}
            </p>
        );
    }

    if (item.kind === 'link' && item.embed_url !== null) {
        return (
            <iframe
                key={item.id}
                src={item.embed_url}
                title={item.name}
                allowFullScreen
                referrerPolicy="strict-origin-when-cross-origin"
                className="aspect-video w-full"
            />
        );
    }

    return (
        <div className="flex flex-col items-center gap-3 p-10 text-center">
            <ContentThumb kind={item.kind} className="size-14" />
            <p className="text-muted-foreground max-w-md text-sm break-all">
                {item.kind === 'link'
                    ? item.url
                    : t(
                          item.kind === 'image' && item.by_link
                              ? 'content_library.preview.link_broken'
                              : 'content_library.preview.no_preview',
                      )}
            </p>
        </div>
    );
}
