import { useState } from 'react';
import {
    FileText,
    Film,
    Image as ImageIcon,
    Link2,
    Play,
    Type,
} from '@/components/icons';
import { cn } from '@/lib/utils';
import type { ContentKind } from '@/types/content-library';

const ICONS = {
    video: Film,
    image: ImageIcon,
    document: FileText,
    text: Type,
    link: Link2,
};

/** The small picture of an item, or an icon of what it is. Never an original. */
export default function ContentThumb({
    kind,
    src,
    className,
}: {
    kind: ContentKind;
    src?: string | null;
    className?: string;
}) {
    const [failed, setFailed] = useState<string | null>(null);
    const Icon = ICONS[kind];
    const shown = src && failed !== src ? src : null;

    return (
        <span
            className={cn(
                'bg-muted text-muted-foreground relative flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-md border',
                className,
            )}
        >
            {shown ? (
                <img
                    src={shown}
                    alt=""
                    loading="lazy"
                    className="size-full object-cover"
                    onError={() => setFailed(shown)}
                />
            ) : (
                <Icon className="size-4" aria-hidden="true" />
            )}
            {shown && kind === 'video' && (
                <span className="absolute inset-0 flex items-center justify-center">
                    <span className="flex size-5 items-center justify-center rounded-full bg-black/60 text-white">
                        <Play
                            className="size-2.5 fill-current"
                            aria-hidden="true"
                        />
                    </span>
                </span>
            )}
        </span>
    );
}
