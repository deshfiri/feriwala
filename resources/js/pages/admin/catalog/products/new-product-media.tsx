import { useEffect, useMemo, useRef, useState } from 'react';
import { ImagePlus, Star, X } from '@/components/icons';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { MediaLimits } from '@/types';

type Props = {
    files: File[];
    onChange: (files: File[]) => void;
    limits: MediaLimits;
    errors: Record<string, string>;
};

/**
 * Photos and videos picked for a product that does not exist yet (D66). Kept
 * in the browser and sent with the product's first save, so adding a product
 * is one step rather than save, come back, upload.
 *
 * Several at once, by picking or dragging; the first is the main photo, and
 * any other can be made the main one. Each is still checked by the server
 * exactly as an upload on the saved product is.
 */
export default function NewProductMedia({
    files,
    onChange,
    limits,
    errors,
}: Props) {
    const { t } = useTranslation();
    const input = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);
    const accepted = [...limits.image_types, ...limits.video_types];

    const previews = useMemo(
        () =>
            files.map((file) => ({
                file,
                url: URL.createObjectURL(file),
                video: file.type.startsWith('video/'),
            })),
        [files],
    );

    useEffect(
        () => () => previews.forEach(({ url }) => URL.revokeObjectURL(url)),
        [previews],
    );

    const add = (picked: FileList | null) => {
        const usable = Array.from(picked ?? []).filter((file) =>
            accepted.includes(file.type),
        );

        onChange([...files, ...usable].slice(0, limits.max_items));
    };

    const fileErrors = Object.entries(errors)
        .filter(([key]) => key === 'media' || key.startsWith('media.'))
        .map(([key, message]) => {
            const index = Number(key.split('.')[1]);

            return Number.isInteger(index) && files[index]
                ? `${files[index].name}: ${message}`
                : message;
        });

    return (
        <div className="space-y-4">
            <div
                role="button"
                tabIndex={0}
                aria-label={t('catalog.media.new_drop')}
                onClick={() => input.current?.click()}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        input.current?.click();
                    }
                }}
                onDragOver={(event) => {
                    event.preventDefault();
                    setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={(event) => {
                    event.preventDefault();
                    setDragging(false);
                    add(event.dataTransfer.files);
                }}
                className={cn(
                    'text-muted-foreground hover:bg-muted/50 focus-visible:ring-ring flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed px-4 py-8 text-center text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none',
                    dragging && 'border-brand bg-brand/5',
                )}
            >
                <ImagePlus className="size-6" aria-hidden="true" />
                <span>{t('catalog.media.new_drop')}</span>
                <span className="text-xs">
                    {t('catalog.media.file_help', {
                        image: limits.image_max_mb,
                        video: limits.video_max_mb,
                    })}
                </span>
                <input
                    ref={input}
                    type="file"
                    multiple
                    accept={accepted.join(',')}
                    className="sr-only"
                    data-test="new-product-media-input"
                    onChange={(event) => {
                        add(event.target.files);
                        event.target.value = '';
                    }}
                />
            </div>

            {previews.length > 0 && (
                <>
                    <p className="text-muted-foreground text-xs">
                        {t('catalog.media.new_count', {
                            count: String(files.length),
                            max: String(limits.max_items),
                        })}
                    </p>
                    <ol className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        {previews.map(({ file, url, video }, index) => (
                            <li
                                key={url}
                                className={cn(
                                    'bg-muted relative overflow-hidden rounded-lg border',
                                    index === 0 && 'ring-brand ring-2',
                                )}
                            >
                                {video ? (
                                    <video
                                        src={url}
                                        className="aspect-square w-full object-cover"
                                        muted
                                    />
                                ) : (
                                    <img
                                        src={url}
                                        alt=""
                                        className="aspect-square w-full object-cover"
                                    />
                                )}

                                {index === 0 && (
                                    <span className="bg-brand text-brand-foreground absolute bottom-1 left-1 rounded px-1.5 py-0.5 text-xs font-medium">
                                        {t('catalog.media.new_main')}
                                    </span>
                                )}

                                <div className="absolute top-1 right-1 flex gap-1">
                                    {index > 0 && !video && (
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="secondary"
                                            className="size-7"
                                            aria-label={t(
                                                'catalog.media.new_make_main',
                                                { name: file.name },
                                            )}
                                            onClick={() =>
                                                onChange([
                                                    file,
                                                    ...files.filter(
                                                        (_, i) => i !== index,
                                                    ),
                                                ])
                                            }
                                        >
                                            <Star
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                        </Button>
                                    )}
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="secondary"
                                        className="size-7"
                                        aria-label={t(
                                            'catalog.media.new_remove',
                                            { name: file.name },
                                        )}
                                        onClick={() =>
                                            onChange(
                                                files.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            )
                                        }
                                    >
                                        <X
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </Button>
                                </div>

                                <p className="bg-background/80 truncate px-2 py-1 text-xs">
                                    {file.name}
                                </p>
                            </li>
                        ))}
                    </ol>
                </>
            )}

            {fileErrors.map((message) => (
                <InputError key={message} message={message} />
            ))}
        </div>
    );
}
