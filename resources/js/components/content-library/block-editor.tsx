import {
    ArrowDown,
    ArrowUp,
    Image as ImageIcon,
    Link2,
    Trash2,
    Type,
    Video,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import Textarea from '@/components/forms/textarea';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { Refused } from '@/lib/content-library';
import { thumbnailOf } from '@/lib/content-thumbnail';
import { uploadContentFile } from '@/lib/content-upload';
import { cn } from '@/lib/utils';
import type { EditorBlock, LibraryLimits } from '@/types/content-library';

type Props = {
    blocks: EditorBlock[];
    onChange: (next: EditorBlock[]) => void;
    limits: LibraryLimits;
    /** One more file on its way, or one fewer. */
    onBusy: (by: 1 | -1) => void;
    error?: string;
};

const newKey = () => Math.random().toString(36).slice(2, 10);

/**
 * The content editor: an ordered stack of blocks — text, image, video, link —
 * added from one toolbar, reordered with the arrows and removed in place.
 *
 * Blocks are data, not HTML. What is typed here is stored and shown as plain
 * text, an image or video is an uploaded managed file (stored the moment it is
 * chosen, so it previews straight away), and a link is a full http(s) address.
 */
export default function BlockEditor({
    blocks,
    onChange,
    limits,
    onBusy,
    error,
}: Props) {
    const { t } = useTranslation();
    const [uploading, setUploading] = useState<Record<string, number>>({});
    const [uploadErrors, setUploadErrors] = useState<Record<string, string>>(
        {},
    );

    const add = (type: EditorBlock['type']) => {
        const key = newKey();

        const block: EditorBlock =
            type === 'text'
                ? { key, type, text: '' }
                : type === 'image'
                  ? {
                        key,
                        type,
                        file_id: '',
                        thumbnail_id: null,
                        url: '',
                        alt: '',
                        caption: '',
                    }
                  : type === 'video'
                    ? {
                          key,
                          type,
                          file_id: '',
                          thumbnail_id: null,
                          url: '',
                          source: 'upload',
                          caption: '',
                      }
                    : { key, type, url: '', label: '', description: '' };

        onChange([...blocks, block]);
    };

    const patch = (key: string, changes: Partial<EditorBlock>) =>
        onChange(
            blocks.map((block) =>
                block.key === key
                    ? ({ ...block, ...changes } as EditorBlock)
                    : block,
            ),
        );

    // An upload ends long after it began: it changes the blocks as they are then,
    // not as they were when the file was chosen.
    const latest = useRef(patch);

    useEffect(() => {
        latest.current = patch;
    });

    const move = (index: number, direction: -1 | 1) => {
        const target = index + direction;

        if (target < 0 || target >= blocks.length) {
            return;
        }

        const next = [...blocks];
        [next[index], next[target]] = [next[target], next[index]];
        onChange(next);
    };

    const upload = async (
        key: string,
        kind: 'image' | 'video',
        file: File | undefined,
    ) => {
        if (!file) {
            return;
        }

        setUploading((current) => ({ ...current, [key]: 0 }));
        setUploadErrors(({ [key]: _dropped, ...rest }) => rest);
        onBusy(1);

        try {
            const small = await thumbnailOf(file);
            // Straight to Cloudflare R2 (D73), as it is: partners get the original.
            const kept = await uploadContentFile(file, {
                product: null,
                thumbnail: small,
                partsFrom: limits.parts_from_bytes,
                onProgress: (sent) =>
                    setUploading((current) => ({
                        ...current,
                        [key]: Math.min(
                            99,
                            Math.floor((sent / file.size) * 100),
                        ),
                    })),
                signal: new AbortController().signal,
            });

            latest.current(key, {
                file_id: kept.id,
                thumbnail_id: kept.thumbnail_id,
                url: kept.url ?? '',
            });
        } catch (failure) {
            setUploadErrors((current) => ({
                ...current,
                [key]:
                    (failure instanceof Refused && failure.message) ||
                    t('content_library.editor.upload_failed'),
            }));
        } finally {
            setUploading(({ [key]: _done, ...rest }) => rest);
            onBusy(-1);
        }
    };

    return (
        <div className="space-y-3">
            <div
                role="toolbar"
                aria-label={t('content_library.editor.toolbar')}
                className="bg-muted/40 flex items-center gap-2 overflow-x-auto rounded-lg border p-2 max-sm:scrollbar-none sm:flex-wrap sm:overflow-visible lg:sticky lg:top-0 lg:z-10 [&>*]:shrink-0"
            >
                <span className="text-muted-foreground px-1 text-xs font-medium">
                    {t('content_library.editor.add')}
                </span>
                {(
                    [
                        ['text', Type],
                        ['image', ImageIcon],
                        ['video', Video],
                        ['link', Link2],
                    ] as const
                ).map(([type, Icon]) => (
                    <Button
                        key={type}
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => add(type)}
                    >
                        <Icon className="size-4" aria-hidden="true" />
                        {t(`content_library.editor.type.${type}`)}
                    </Button>
                ))}
                <span className="text-muted-foreground ms-auto px-1 text-xs tabular-nums">
                    {blocks.length}
                </span>
            </div>

            {error && (
                <p role="alert" className="text-danger text-sm">
                    {error}
                </p>
            )}

            {blocks.length === 0 && (
                <p className="text-muted-foreground rounded-lg border border-dashed p-6 text-center text-sm">
                    {t('content_library.editor.empty')}
                </p>
            )}

            <ol className="space-y-3">
                {blocks.map((block, index) => (
                    <li
                        key={block.key}
                        className="bg-card space-y-3 rounded-lg border p-3"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <span className="flex items-center gap-2 text-sm font-medium">
                                <BlockIcon type={block.type} />
                                {index + 1}.{' '}
                                {t(`content_library.editor.type.${block.type}`)}
                            </span>
                            <span className="flex items-center gap-1">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                    disabled={index === 0}
                                    onClick={() => move(index, -1)}
                                    aria-label={t(
                                        'content_library.editor.move_up',
                                    )}
                                >
                                    <ArrowUp className="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                    disabled={index === blocks.length - 1}
                                    onClick={() => move(index, 1)}
                                    aria-label={t(
                                        'content_library.editor.move_down',
                                    )}
                                >
                                    <ArrowDown className="size-4" />
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-8"
                                    onClick={() =>
                                        onChange(
                                            blocks.filter(
                                                (candidate) =>
                                                    candidate.key !== block.key,
                                            ),
                                        )
                                    }
                                    aria-label={t(
                                        'content_library.editor.remove',
                                    )}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </span>
                        </div>

                        {block.type === 'text' && (
                            <div className="grid gap-1.5">
                                <Textarea
                                    value={block.text}
                                    onChange={(event) =>
                                        patch(block.key, {
                                            text: event.target.value,
                                        })
                                    }
                                    rows={5}
                                    placeholder={t(
                                        'content_library.editor.text_placeholder',
                                    )}
                                    aria-label={t(
                                        'content_library.editor.type.text',
                                    )}
                                    className="leading-6"
                                />
                            </div>
                        )}

                        {block.type === 'image' && (
                            <div className="space-y-3">
                                <MediaPicker
                                    kind="image"
                                    url={block.url}
                                    busy={uploading[block.key] !== undefined}
                                    percent={uploading[block.key] ?? 0}
                                    error={uploadErrors[block.key]}
                                    accept={limits.image_types.join(',')}
                                    hint={t(
                                        'content_library.editor.image_hint',
                                    )}
                                    onFile={(file) =>
                                        void upload(block.key, 'image', file)
                                    }
                                />
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`alt-${block.key}`}>
                                            {t('content_library.editor.alt')}
                                        </Label>
                                        <Input
                                            id={`alt-${block.key}`}
                                            value={block.alt}
                                            onChange={(event) =>
                                                patch(block.key, {
                                                    alt: event.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`cap-${block.key}`}>
                                            {t(
                                                'content_library.editor.caption',
                                            )}
                                        </Label>
                                        <Input
                                            id={`cap-${block.key}`}
                                            value={block.caption}
                                            onChange={(event) =>
                                                patch(block.key, {
                                                    caption: event.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                </div>
                            </div>
                        )}

                        {block.type === 'video' && (
                            <div className="space-y-3">
                                <div
                                    role="radiogroup"
                                    className="flex flex-wrap gap-4 text-sm"
                                >
                                    {(['upload', 'link'] as const).map(
                                        (source) => (
                                            <label
                                                key={source}
                                                className="flex items-center gap-2"
                                            >
                                                <input
                                                    type="radio"
                                                    name={`source-${block.key}`}
                                                    checked={
                                                        block.source === source
                                                    }
                                                    onChange={() =>
                                                        patch(block.key, {
                                                            source,
                                                            file_id: '',
                                                            thumbnail_id: null,
                                                            url: '',
                                                        })
                                                    }
                                                    className="accent-brand"
                                                />
                                                {t(
                                                    `content_library.editor.video_${source}`,
                                                )}
                                            </label>
                                        ),
                                    )}
                                </div>

                                {block.source === 'upload' ? (
                                    <MediaPicker
                                        kind="video"
                                        url={block.url}
                                        busy={
                                            uploading[block.key] !== undefined
                                        }
                                        percent={uploading[block.key] ?? 0}
                                        error={uploadErrors[block.key]}
                                        accept={limits.video_types.join(',')}
                                        hint={t(
                                            'content_library.editor.video_hint',
                                        )}
                                        onFile={(file) =>
                                            void upload(
                                                block.key,
                                                'video',
                                                file,
                                            )
                                        }
                                    />
                                ) : (
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`vurl-${block.key}`}>
                                            {t(
                                                'content_library.editor.video_url',
                                            )}
                                        </Label>
                                        <Input
                                            id={`vurl-${block.key}`}
                                            type="url"
                                            inputMode="url"
                                            placeholder="https://www.youtube.com/watch?v=…"
                                            value={block.url}
                                            onChange={(event) =>
                                                patch(block.key, {
                                                    url: event.target.value,
                                                })
                                            }
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'content_library.editor.video_url_hint',
                                            )}
                                        </p>
                                    </div>
                                )}

                                <div className="grid gap-1.5">
                                    <Label htmlFor={`vcap-${block.key}`}>
                                        {t('content_library.editor.caption')}
                                    </Label>
                                    <Input
                                        id={`vcap-${block.key}`}
                                        value={block.caption}
                                        onChange={(event) =>
                                            patch(block.key, {
                                                caption: event.target.value,
                                            })
                                        }
                                    />
                                </div>
                            </div>
                        )}

                        {block.type === 'link' && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="grid gap-1.5 sm:col-span-2">
                                    <Label htmlFor={`url-${block.key}`}>
                                        {t('content_library.editor.link_url')}
                                    </Label>
                                    <Input
                                        id={`url-${block.key}`}
                                        type="url"
                                        inputMode="url"
                                        placeholder="https://"
                                        value={block.url}
                                        onChange={(event) =>
                                            patch(block.key, {
                                                url: event.target.value,
                                            })
                                        }
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor={`label-${block.key}`}>
                                        {t('content_library.editor.link_label')}
                                    </Label>
                                    <Input
                                        id={`label-${block.key}`}
                                        value={block.label}
                                        onChange={(event) =>
                                            patch(block.key, {
                                                label: event.target.value,
                                            })
                                        }
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor={`desc-${block.key}`}>
                                        {t(
                                            'content_library.editor.link_description',
                                        )}
                                    </Label>
                                    <Input
                                        id={`desc-${block.key}`}
                                        value={block.description}
                                        onChange={(event) =>
                                            patch(block.key, {
                                                description: event.target.value,
                                            })
                                        }
                                    />
                                </div>
                            </div>
                        )}
                    </li>
                ))}
            </ol>
        </div>
    );
}

const BLOCK_ICONS = {
    text: Type,
    image: ImageIcon,
    video: Video,
    link: Link2,
};

function BlockIcon({ type }: { type: EditorBlock['type'] }) {
    const Icon = BLOCK_ICONS[type];

    return <Icon className="text-muted-foreground size-4" aria-hidden="true" />;
}

/** A file chosen or dropped, shown once it is there; another takes its place. */
function MediaPicker({
    kind,
    url,
    busy,
    percent,
    error,
    accept,
    hint,
    onFile,
}: {
    kind: 'image' | 'video';
    url: string;
    busy: boolean;
    percent: number;
    error?: string;
    accept: string;
    hint: string;
    onFile: (file: File | undefined) => void;
}) {
    const { t } = useTranslation();
    const input = useRef<HTMLInputElement>(null);
    const [over, setOver] = useState(false);
    const Icon = kind === 'image' ? ImageIcon : Video;

    return (
        <div className="space-y-2">
            {url !== '' && (
                <div className="bg-muted/40 flex justify-center overflow-hidden rounded-lg border">
                    {kind === 'image' ? (
                        <img
                            src={url}
                            alt=""
                            className="max-h-64 object-contain"
                        />
                    ) : (
                        <video
                            src={url}
                            controls
                            preload="metadata"
                            className="max-h-64 bg-black"
                        />
                    )}
                </div>
            )}

            <div
                onDragOver={(event) => {
                    event.preventDefault();
                    setOver(!busy);
                }}
                onDragLeave={() => setOver(false)}
                onDrop={(event) => {
                    event.preventDefault();
                    setOver(false);

                    if (!busy) {
                        onFile(event.dataTransfer.files[0]);
                    }
                }}
                className={cn(
                    'flex items-center gap-3 rounded-lg border border-dashed px-3 py-3 max-sm:flex-wrap',
                    over && 'border-primary bg-primary/5',
                )}
            >
                <span className="bg-muted text-muted-foreground flex size-10 shrink-0 items-center justify-center rounded-md">
                    {busy ? (
                        <Spinner className="size-4" />
                    ) : (
                        <Icon className="size-4" aria-hidden="true" />
                    )}
                </span>
                <span className="min-w-0 flex-1" aria-live="polite">
                    <span className="block text-sm font-medium">
                        {busy
                            ? `${t('content_library.editor.uploading')} ${percent}%`
                            : t(
                                  url === ''
                                      ? `content_library.editor.choose_${kind}`
                                      : `content_library.editor.change_${kind}`,
                              )}
                    </span>
                    {busy ? (
                        <span className="bg-muted mt-2 block h-1 overflow-hidden rounded-full">
                            <span
                                className="bg-primary block h-full origin-left transition-transform"
                                style={{
                                    transform: `scaleX(${percent / 100})`,
                                }}
                            />
                        </span>
                    ) : (
                        <span className="text-muted-foreground block text-xs">
                            {hint}
                        </span>
                    )}
                </span>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className="max-sm:w-full"
                    disabled={busy}
                    onClick={() => input.current?.click()}
                >
                    {t('content_library.editor.browse')}
                </Button>
            </div>
            <input
                ref={input}
                type="file"
                accept={accept}
                disabled={busy}
                className="sr-only"
                tabIndex={-1}
                aria-label={t(`content_library.editor.choose_${kind}`)}
                onChange={(event) => {
                    onFile(event.target.files?.[0]);
                    event.target.value = '';
                }}
            />

            {error && (
                <p role="alert" className="text-danger text-sm">
                    {error}
                </p>
            )}
        </div>
    );
}
