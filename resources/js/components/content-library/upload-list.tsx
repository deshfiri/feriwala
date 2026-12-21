import {
    AlertCircle,
    CheckCircle2,
    Eye,
    GripVertical,
    Pencil,
    RotateCw,
    Trash2,
    X,
} from 'lucide-react';
import { useState } from 'react';
import ContentThumb from '@/components/content-library/content-thumb';
import NativeSelect from '@/components/forms/native-select';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import type { Entry } from '@/hooks/use-content-uploads';
import { useTranslation } from '@/hooks/use-translation';
import { formatBytes } from '@/lib/content-library';
import { cn } from '@/lib/utils';
import type { ContentTypes } from '@/types/content-library';

type Props = {
    entries: Entry[];
    /** What each will be called, in the same order. */
    names: string[];
    types: ContentTypes;
    onType: (keys: string[], type: string) => void;
    onRemove: (keys: string[]) => void;
    onRetry: (keys?: string[]) => void;
    onMove: (key: string, to: number) => void;
    onPreview: (key: string) => void;
    onEdit: (entry: Entry) => void;
};

/** What was added, one line each: its name, its type and how far it is. */
export default function UploadList({
    entries,
    names,
    types,
    onType,
    onRemove,
    onRetry,
    onMove,
    onPreview,
    onEdit,
}: Props) {
    const { t } = useTranslation();
    const [picked, setPicked] = useState<Set<string>>(new Set());
    const [dragged, setDragged] = useState<string | null>(null);

    // What was removed since is no longer picked.
    const chosen = entries.filter((entry) => picked.has(entry.key));
    const keys = chosen.map((entry) => entry.key);
    const failed = entries.filter((entry) => entry.state === 'failed');
    const all = chosen.length === entries.length;
    // The types every one of them can be.
    const shared =
        chosen.length === 0
            ? []
            : types[chosen[0].kind].filter((type) =>
                  chosen.every((entry) => types[entry.kind].includes(type)),
              );

    const toggle = (key: string) => {
        const next = new Set(keys);

        if (!next.delete(key)) {
            next.add(key);
        }

        setPicked(next);
    };

    return (
        <div className="rounded-lg border">
            <div className="flex min-h-12 flex-wrap items-center gap-2 border-b px-3 py-2 text-sm">
                <label className="flex items-center gap-2 pr-1">
                    <Checkbox
                        checked={
                            all ? true : chosen.length > 0 && 'indeterminate'
                        }
                        onCheckedChange={() =>
                            setPicked(
                                all
                                    ? new Set()
                                    : new Set(entries.map((one) => one.key)),
                            )
                        }
                    />
                    {chosen.length > 0
                        ? t('content_library.selected', {
                              count: chosen.length,
                          })
                        : t('content_library.select_all')}
                </label>
                {chosen.length > 0 && (
                    <>
                        {shared.length > 0 && (
                            <NativeSelect
                                size="sm"
                                className="w-auto"
                                value=""
                                onChange={(event) =>
                                    onType(keys, event.target.value)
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
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => onRemove(keys)}
                        >
                            <Trash2 aria-hidden="true" />
                            {t('content_library.form.remove_selected')}
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            onClick={() => setPicked(new Set())}
                        >
                            {t('content_library.clear_selection')}
                        </Button>
                    </>
                )}
                {failed.length > 0 && (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="ml-auto"
                        onClick={() => onRetry()}
                    >
                        <RotateCw aria-hidden="true" />
                        {t('content_library.form.retry_failed')}
                    </Button>
                )}
            </div>
            <ul className="divide-y">
                {entries.map((entry, index) => (
                    <li
                        key={entry.key}
                        onDragOver={(event) => {
                            if (dragged !== null) {
                                event.preventDefault();

                                if (dragged !== entry.key) {
                                    onMove(dragged, index);
                                }
                            }
                        }}
                        onDrop={(event) => {
                            if (dragged !== null) {
                                event.preventDefault();
                                event.stopPropagation();
                                setDragged(null);
                            }
                        }}
                        className={cn(
                            'flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2 lg:min-h-14 lg:flex-nowrap',
                            dragged === entry.key && 'bg-muted opacity-60',
                        )}
                    >
                        <button
                            type="button"
                            draggable
                            onDragStart={(event) => {
                                event.dataTransfer.effectAllowed = 'move';
                                event.dataTransfer.setData('text/plain', '');
                                setDragged(entry.key);
                            }}
                            onDragEnd={() => setDragged(null)}
                            onKeyDown={(event) => {
                                const by =
                                    event.key === 'ArrowUp'
                                        ? -1
                                        : event.key === 'ArrowDown'
                                          ? 1
                                          : 0;

                                if (by !== 0) {
                                    event.preventDefault();
                                    onMove(entry.key, index + by);
                                }
                            }}
                            aria-label={t('content_library.form.move', {
                                name: names[index],
                            })}
                            className="text-muted-foreground focus-visible:ring-ring -mx-1 cursor-grab rounded p-1 outline-none focus-visible:ring-2 max-md:hidden"
                        >
                            <GripVertical
                                className="size-4"
                                aria-hidden="true"
                            />
                        </button>
                        <Checkbox
                            checked={picked.has(entry.key)}
                            onCheckedChange={() => toggle(entry.key)}
                            aria-label={t('content_library.select', {
                                name: names[index],
                            })}
                        />
                        <ContentThumb kind={entry.kind} src={entry.picture} />
                        <div className="min-w-0 flex-1">
                            <p
                                className="truncate text-sm font-medium"
                                title={
                                    entry.name === ''
                                        ? undefined
                                        : t(
                                              'content_library.form.original_name',
                                              { name: entry.name },
                                          )
                                }
                            >
                                {names[index]}
                            </p>
                            <p
                                className={cn(
                                    'text-muted-foreground truncate text-xs',
                                    entry.error !== undefined && 'text-danger',
                                    entry.same_as && 'text-warning',
                                )}
                            >
                                {entry.error ??
                                    (entry.same_as
                                        ? t('content_library.form.same_as', {
                                              name: entry.same_as,
                                          })
                                        : (entry.body ??
                                          entry.label ??
                                          entry.link ??
                                          entry.name))}
                            </p>
                        </div>
                        <NativeSelect
                            size="sm"
                            className="w-40! max-lg:order-last max-lg:w-auto! max-lg:flex-1"
                            value={entry.type}
                            disabled={types[entry.kind].length < 2}
                            onChange={(event) =>
                                onType([entry.key], event.target.value)
                            }
                            aria-label={`${t('content_library.columns.type')}: ${names[index]}`}
                        >
                            {types[entry.kind].map((type) => (
                                <option key={type} value={type}>
                                    {t(`content_library.types.${type}`)}
                                </option>
                            ))}
                        </NativeSelect>
                        <span className="text-muted-foreground w-24 shrink-0 text-right text-xs tabular-nums max-lg:order-last max-lg:w-auto">
                            {[
                                entry.name.includes('.') &&
                                    entry.name.split('.').pop()?.toUpperCase(),
                                entry.size > 0 && formatBytes(entry.size),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                        <State entry={entry} />
                        <div className="flex shrink-0 justify-end gap-0.5 lg:w-26">
                            {entry.state === 'failed' && (
                                <IconButton
                                    label={t('content_library.form.retry')}
                                    onClick={() => onRetry([entry.key])}
                                    icon={RotateCw}
                                />
                            )}
                            {(entry.kind === 'text' ||
                                entry.kind === 'link') && (
                                <IconButton
                                    label={t(
                                        `content_library.form.${entry.kind}_edit`,
                                    )}
                                    onClick={() => onEdit(entry)}
                                    icon={Pencil}
                                />
                            )}
                            <IconButton
                                label={`${t('content_library.form.preview')}: ${names[index]}`}
                                onClick={() => onPreview(entry.key)}
                                icon={Eye}
                            />
                            <IconButton
                                label={`${t(
                                    entry.state === 'uploading'
                                        ? 'content_library.form.cancel_upload'
                                        : 'content_library.form.remove',
                                )}: ${names[index]}`}
                                onClick={() => onRemove([entry.key])}
                                icon={entry.state === 'uploading' ? X : Trash2}
                            />
                        </div>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function IconButton({
    label,
    onClick,
    icon: Icon,
}: {
    label: string;
    onClick: () => void;
    icon: typeof Eye;
}) {
    return (
        <Button
            type="button"
            size="icon"
            variant="ghost"
            className="size-8"
            title={label.split(':')[0]}
            aria-label={label}
            onClick={onClick}
        >
            <Icon aria-hidden="true" />
        </Button>
    );
}

function State({ entry }: { entry: Entry }) {
    const { t } = useTranslation();
    const label = t(`content_library.form.state.${entry.state}`);
    const percent =
        entry.size > 0
            ? Math.min(99, Math.floor((entry.sent / entry.size) * 100))
            : 0;

    return (
        <span
            className={cn(
                'flex w-24 shrink-0 items-center gap-1.5 text-xs max-lg:w-auto',
                entry.state === 'ready' && 'text-success',
                entry.state === 'failed' && 'text-danger',
            )}
        >
            {entry.state === 'ready' && (
                <CheckCircle2 className="size-3.5" aria-hidden="true" />
            )}
            {entry.state === 'failed' && (
                <AlertCircle className="size-3.5" aria-hidden="true" />
            )}
            {entry.state === 'uploading' ? (
                <span
                    role="progressbar"
                    aria-label={label}
                    aria-valuenow={percent}
                    className="flex w-20 items-center gap-1.5 tabular-nums"
                >
                    <span className="bg-muted h-1.5 flex-1 overflow-hidden rounded-full">
                        <span
                            className="bg-primary block h-full origin-left transition-transform"
                            style={{ transform: `scaleX(${percent / 100})` }}
                        />
                    </span>
                    {percent}%
                </span>
            ) : (
                label
            )}
        </span>
    );
}
