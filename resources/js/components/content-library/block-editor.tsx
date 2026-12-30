import { useRef, useState } from 'react';
import type { ReactNode } from 'react';
import {
    AlertCircle,
    ArrowDown,
    ArrowUp,
    Image as ImageIcon,
    Link2,
    Plus,
    RotateCw,
    Trash2,
    Type,
    Video,
} from '@/components/icons';
import DescriptionEditor from '@/components/forms/description-editor';
import NativeSelect from '@/components/forms/native-select';
import Textarea from '@/components/forms/textarea';
import InfoTip from '@/components/info-tip';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    acceptFor,
    isAddress,
    typeOf,
    type BlockKind,
    type Entry,
} from '@/hooks/use-content-uploads';
import { arriving } from '@/hooks/use-page-arrival';
import { useTranslation } from '@/hooks/use-translation';
import { formatBytes } from '@/lib/content-library';
import { cn } from '@/lib/utils';
import type { ContentTypes, UploadLimits } from '@/types/content-library';

const ICONS = {
    text: Type,
    image: ImageIcon,
    video: Video,
    link: Link2,
    document: ImageIcon,
};

const ADDED: BlockKind[] = ['text', 'image', 'video', 'link'];

/**
 * How a picture or a video is given, in the order offered: most videos are a
 * link to one, most pictures a file (D123).
 */
const WAYS = {
    image: ['upload', 'link'],
    video: ['link', 'upload'],
} as const;

type Props = {
    entries: Entry[];
    /** What each will be called, in the same order. */
    names: string[];
    types: ContentTypes;
    limits: UploadLimits;
    onAdd: (kind: BlockKind) => void;
    onChange: (key: string, values: Partial<Entry>) => void;
    /** Files for a block: the first is its own, each other gets a block after it. */
    onFiles: (key: string, files: File[]) => void;
    onRemove: (key: string) => void;
    onRetry: (key: string) => void;
    onMove: (key: string, to: number) => void;
};

/**
 * The content of a release: an ordered stack of blocks — text, image, video,
 * link — added from one toolbar, reordered with the arrows and removed in place.
 *
 * Nobody types a name: each block is called by its type and the number it will
 * get. Several pictures or videos chosen in one block become a block each.
 */
export default function BlockEditor({
    entries,
    names,
    types,
    limits,
    onAdd,
    onChange,
    onFiles,
    onRemove,
    onRetry,
    onMove,
}: Props) {
    const { t } = useTranslation();

    return (
        <div className="space-y-3">
            <div
                role="toolbar"
                aria-label={t('content_library.editor.toolbar')}
                className="bg-muted/40 grid grid-cols-2 items-center gap-2 rounded-lg border p-2 sm:flex sm:flex-wrap"
            >
                <span className="text-muted-foreground px-1 text-xs max-sm:hidden">
                    {t('content_library.editor.add')}
                </span>
                {ADDED.map((kind) => {
                    const Icon = ICONS[kind];

                    return (
                        <Button
                            key={kind}
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => onAdd(kind)}
                        >
                            <Icon aria-hidden="true" />
                            {t(`content_library.editor.type.${kind}`)}
                        </Button>
                    );
                })}
                <span className="text-muted-foreground ms-auto px-1 text-xs tabular-nums max-sm:hidden">
                    {entries.length}
                </span>
            </div>

            {entries.length === 0 && (
                <p className="text-muted-foreground rounded-lg border p-6 text-center text-sm">
                    {t('content_library.editor.empty')}
                </p>
            )}

            <ol className="space-y-3">
                {entries.map((entry, index) => (
                    <li
                        key={entry.key}
                        ref={arriving}
                        data-test="block"
                        className="bg-card space-y-3 rounded-lg border p-3"
                    >
                        <Heading
                            entry={entry}
                            name={names[index]}
                            types={types}
                            onType={(type) => onChange(entry.key, { type })}
                        >
                            <Tool
                                label={t('content_library.editor.move_up')}
                                name={names[index]}
                                disabled={index === 0}
                                onClick={() => onMove(entry.key, index - 1)}
                                icon={ArrowUp}
                            />
                            <Tool
                                label={t('content_library.editor.move_down')}
                                name={names[index]}
                                disabled={index === entries.length - 1}
                                onClick={() => onMove(entry.key, index + 1)}
                                icon={ArrowDown}
                            />
                            <Tool
                                label={t('content_library.editor.remove')}
                                name={names[index]}
                                onClick={() => onRemove(entry.key)}
                                icon={Trash2}
                            />
                        </Heading>

                        {entry.kind === 'text' && (
                            <Textarea
                                value={entry.body ?? ''}
                                onChange={(event) =>
                                    onChange(entry.key, {
                                        body: event.target.value,
                                    })
                                }
                                rows={5}
                                placeholder={t(
                                    'content_library.editor.text_placeholder',
                                )}
                                aria-label={names[index]}
                                className="leading-6"
                            />
                        )}

                        {(entry.kind === 'video' || entry.kind === 'image') && (
                            <div
                                role="radiogroup"
                                aria-label={names[index]}
                                className="flex flex-wrap gap-4 text-sm"
                            >
                                {WAYS[entry.kind].map((way) => (
                                    <label
                                        key={way}
                                        className="flex items-center gap-2"
                                    >
                                        <input
                                            type="radio"
                                            name={`way-${entry.key}`}
                                            checked={
                                                (entry.linked ?? false) ===
                                                (way === 'link')
                                            }
                                            onChange={() =>
                                                onChange(entry.key, {
                                                    linked: way === 'link',
                                                })
                                            }
                                            className="accent-brand"
                                        />
                                        {t(
                                            `content_library.editor.${entry.kind}_${way}`,
                                        )}
                                    </label>
                                ))}
                            </div>
                        )}

                        {entry.kind === 'video' && entry.linked && (
                            <Field
                                id={`video-${entry.key}`}
                                label={t('content_library.editor.video_url')}
                                info={t(
                                    'content_library.editor.video_url_hint',
                                )}
                                url
                                value={entry.link}
                                onChange={(link) =>
                                    onChange(entry.key, { link })
                                }
                            />
                        )}

                        {entry.kind === 'image' && entry.linked && (
                            <>
                                <Field
                                    id={`image-${entry.key}`}
                                    label={t(
                                        'content_library.editor.image_url',
                                    )}
                                    hint={t(
                                        'content_library.editor.image_url_hint',
                                        {
                                            size: formatBytes(
                                                limits.link_max_bytes,
                                            ),
                                        },
                                    )}
                                    url
                                    value={entry.link}
                                    onChange={(link) =>
                                        onChange(entry.key, { link })
                                    }
                                />
                                <LinkedPicture link={entry.link} />
                            </>
                        )}

                        {((entry.kind === 'image' && !entry.linked) ||
                            entry.kind === 'document' ||
                            (entry.kind === 'video' && !entry.linked)) && (
                            <MediaPicker
                                entry={entry}
                                limits={limits}
                                onFiles={(files) => onFiles(entry.key, files)}
                                onRetry={() => onRetry(entry.key)}
                            />
                        )}

                        {entry.kind === 'link' && (
                            <Field
                                id={`url-${entry.key}`}
                                label={t('content_library.editor.link_url')}
                                url
                                value={entry.link}
                                onChange={(link) =>
                                    onChange(entry.key, { link })
                                }
                            />
                        )}

                        {entry.kind !== 'text' && (
                            <About
                                entry={entry}
                                name={names[index]}
                                onChange={(values) =>
                                    onChange(entry.key, values)
                                }
                            />
                        )}
                    </li>
                ))}
            </ol>
        </div>
    );
}

/** What the block will be called, what it is for, and its place in the stack. */
function Heading({
    entry,
    name,
    types,
    onType,
    children,
}: {
    entry: Entry;
    name: string;
    types: ContentTypes;
    onType: (type: string) => void;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const Icon = ICONS[entry.kind];
    // A link is what it is; a video is a video, linked to or not, and a picture a picture.
    const choices =
        entry.kind === 'link'
            ? []
            : entry.linked && entry.kind === 'image'
              ? types.image_link
              : entry.linked
                ? types.video.filter((type) => types.link.includes(type))
                : types[entry.kind];

    return (
        <div className="flex flex-wrap items-center gap-2">
            <span className="flex min-w-0 flex-1 items-center gap-2 text-sm font-medium">
                <Icon
                    className="text-muted-foreground size-4 shrink-0"
                    aria-hidden="true"
                />
                <span className="truncate">{name}</span>
            </span>
            {choices.length > 1 && (
                <NativeSelect
                    size="sm"
                    className="max-sm:order-last sm:w-44!"
                    value={typeOf(entry)}
                    onChange={(event) => onType(event.target.value)}
                    aria-label={`${t('content_library.columns.type')}: ${name}`}
                >
                    {choices.map((type) => (
                        <option key={type} value={type}>
                            {t(`content_library.types.${type}`)}
                        </option>
                    ))}
                </NativeSelect>
            )}
            <span className="flex items-center gap-1">{children}</span>
        </div>
    );
}

function Tool({
    label,
    name,
    icon: Icon,
    ...button
}: {
    label: string;
    name: string;
    icon: typeof ArrowUp;
    disabled?: boolean;
    onClick: () => void;
}) {
    return (
        <Button
            type="button"
            variant="ghost"
            size="icon"
            className="size-8"
            aria-label={`${label}: ${name}`}
            title={label}
            {...button}
        >
            <Icon aria-hidden="true" />
        </Button>
    );
}

function Field({
    id,
    label,
    hint,
    info,
    url = false,
    value,
    onChange,
}: {
    id: string;
    label: string;
    hint?: string;
    /** A rule of this field, behind a mark beside its label. */
    info?: string;
    url?: boolean;
    value?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid content-start gap-2">
            <div className="flex items-center gap-1.5">
                <Label htmlFor={id}>{label}</Label>
                {info && <InfoTip text={info} />}
            </div>
            <Input
                id={id}
                type={url ? 'url' : 'text'}
                inputMode={url ? 'url' : undefined}
                placeholder={url ? 'https://' : undefined}
                value={value ?? ''}
                onChange={(event) => onChange(event.target.value)}
            />
            {hint && <p className="text-muted-foreground text-xs">{hint}</p>}
        </div>
    );
}

/**
 * What a Partner may post it with on social media, for those who want to give it:
 * one button until then, the same on a photo, a video and a link.
 */
function About({
    entry,
    name,
    onChange,
}: {
    entry: Entry;
    name: string;
    onChange: (values: Partial<Entry>) => void;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(!!(entry.label || entry.description));

    if (!open) {
        return (
            <Button
                type="button"
                size="sm"
                variant="outline"
                className="max-sm:w-full"
                onClick={() => setOpen(true)}
                aria-label={`${t('content_library.form.about')}: ${name}`}
            >
                <Plus aria-hidden="true" />
                {t('content_library.form.about')}
            </Button>
        );
    }

    return (
        <div ref={arriving} className="space-y-3">
            <div className="grid gap-1.5">
                <Label htmlFor={`title-${entry.key}`}>
                    {t('content_library.form.item_title')}
                </Label>
                <Input
                    id={`title-${entry.key}`}
                    autoFocus={!entry.label}
                    maxLength={255}
                    value={entry.label ?? ''}
                    onChange={(event) =>
                        onChange({ label: event.target.value })
                    }
                    placeholder={t('placeholder.headline')}
                />
            </div>
            <div className="grid min-w-0 gap-1.5">
                <span className="text-sm leading-none font-medium">
                    {t('content_library.form.item_description')}
                </span>
                <DescriptionEditor
                    name={`description-${entry.key}`}
                    label={t('content_library.form.item_description')}
                    defaultValue={entry.description}
                    onChange={(description) => onChange({ description })}
                    placeholder={t('placeholder.social_text')}
                />
            </div>
        </div>
    );
}

/**
 * The picture a link gives, as this browser opens it. Banij looks at it again
 * when it is saved: this is only so a wrong link is seen at once.
 */
function LinkedPicture({ link }: { link?: string }) {
    const { t } = useTranslation();
    const address = link?.trim() ?? '';
    // The address that did not open: another one is tried afresh.
    const [unseen, setUnseen] = useState<string>();

    if (!isAddress(address)) {
        return null;
    }

    if (unseen === address) {
        return (
            <p
                role="status"
                className="text-warning flex items-center gap-2 text-sm"
            >
                <AlertCircle className="size-4 shrink-0" aria-hidden="true" />
                {t('content_library.editor.image_unseen')}
            </p>
        );
    }

    return (
        <div className="bg-muted/40 flex justify-center overflow-hidden rounded-lg border">
            <img
                key={address}
                src={address}
                alt=""
                referrerPolicy="no-referrer"
                onError={() => setUnseen(address)}
                className="max-h-56 object-contain"
            />
        </div>
    );
}

/** Files chosen or dropped, shown once they are there; others take their place. */
function MediaPicker({
    entry,
    limits,
    onFiles,
    onRetry,
}: {
    entry: Entry;
    limits: UploadLimits;
    onFiles: (files: File[]) => void;
    onRetry: () => void;
}) {
    const { t } = useTranslation();
    const input = useRef<HTMLInputElement>(null);
    const [over, setOver] = useState(false);
    // Kept and downloaded as it is, though this browser cannot show it.
    const [unseen, setUnseen] = useState<string>();
    const kind = entry.kind === 'video' ? 'video' : 'image';
    const Icon = ICONS[kind];
    const busy = entry.state === 'waiting' || entry.state === 'uploading';
    const filled = entry.source !== undefined;
    const percent =
        entry.size > 0
            ? Math.min(99, Math.floor((entry.sent / entry.size) * 100))
            : 0;

    return (
        <div className="space-y-2">
            {filled &&
                entry.kind !== 'document' &&
                (entry.picture ?? entry.source) !== unseen && (
                    <div className="bg-muted/40 flex justify-center overflow-hidden rounded-lg border">
                        {kind === 'image' ? (
                            <img
                                // The small picture where there is one: a page of
                                // originals would be slow to open.
                                src={entry.picture ?? entry.source}
                                alt=""
                                onError={() =>
                                    setUnseen(entry.picture ?? entry.source)
                                }
                                className="max-h-56 object-contain"
                            />
                        ) : (
                            <video
                                src={entry.source}
                                poster={entry.picture}
                                controls
                                preload="none"
                                onError={() =>
                                    setUnseen(entry.picture ?? entry.source)
                                }
                                className="max-h-56 bg-black"
                            />
                        )}
                    </div>
                )}

            <div
                onDragOver={(event) => {
                    event.preventDefault();
                    setOver(true);
                }}
                onDragLeave={() => setOver(false)}
                onDrop={(event) => {
                    event.preventDefault();
                    setOver(false);
                    onFiles(Array.from(event.dataTransfer.files));
                }}
                className={cn(
                    'flex items-center gap-3 rounded-lg border px-3 py-3 max-sm:flex-wrap',
                    over && 'border-primary bg-primary/5',
                )}
            >
                <span className="bg-muted text-muted-foreground flex size-10 shrink-0 items-center justify-center rounded-md">
                    {busy ? (
                        <Spinner className="size-4" />
                    ) : entry.state === 'failed' ? (
                        <AlertCircle
                            className="text-danger size-4"
                            aria-hidden="true"
                        />
                    ) : (
                        <Icon className="size-4" aria-hidden="true" />
                    )}
                </span>
                <span
                    className="min-w-0 flex-1 max-sm:basis-48"
                    aria-live="polite"
                >
                    <span className="block truncate text-sm font-medium">
                        {entry.name !== ''
                            ? entry.name
                            : t(
                                  filled
                                      ? `content_library.editor.change_${kind}`
                                      : `content_library.editor.choose_${kind}`,
                              )}
                    </span>
                    {busy ? (
                        <span
                            role="progressbar"
                            aria-label={t('content_library.editor.uploading')}
                            aria-valuenow={percent}
                            className="mt-1 flex items-center gap-2 text-xs tabular-nums"
                        >
                            <span className="bg-muted h-1 flex-1 overflow-hidden rounded-full">
                                <span
                                    className="bg-primary block h-full origin-left transition-transform"
                                    style={{
                                        transform: `scaleX(${percent / 100})`,
                                    }}
                                />
                            </span>
                            {percent}%
                        </span>
                    ) : (
                        <span
                            className={cn(
                                'text-muted-foreground block text-xs',
                                entry.error && 'text-danger',
                                entry.same_as && 'text-warning',
                            )}
                        >
                            {entry.error ??
                                (entry.same_as
                                    ? t('content_library.form.same_as', {
                                          name: entry.same_as,
                                      })
                                    : filled
                                      ? formatBytes(entry.size)
                                      : t(
                                            `content_library.editor.${kind}_hint`,
                                            {
                                                size: formatBytes(
                                                    limits.max_bytes,
                                                ),
                                            },
                                        ))}
                        </span>
                    )}
                </span>
                {entry.state === 'failed' && (
                    <Button type="button" size="sm" onClick={onRetry}>
                        <RotateCw aria-hidden="true" />
                        {t('content_library.form.retry')}
                    </Button>
                )}
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className="max-sm:w-full"
                    disabled={busy}
                    onClick={() => input.current?.click()}
                >
                    {t(
                        filled
                            ? `content_library.editor.change_${kind}`
                            : 'content_library.editor.browse',
                    )}
                </Button>
            </div>
            <input
                ref={input}
                type="file"
                multiple
                accept={acceptFor(kind, limits.accepts)}
                className="sr-only"
                tabIndex={-1}
                aria-label={t(`content_library.editor.choose_${kind}`)}
                onChange={(event) => {
                    onFiles(Array.from(event.target.files ?? []));
                    event.target.value = '';
                }}
            />
        </div>
    );
}
