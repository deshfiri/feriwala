import { Link } from '@inertiajs/react';
import { CheckCircle2, PlayCircle } from 'lucide-react';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { LearningVideoCard } from '@/types/learning';
import { formatDuration, timeAgo } from './format';

/**
 * A learning video's 16:9 picture: lazily loaded, with its length and, when
 * this person has started it, how far they got. Nothing plays here — the
 * player loads only when the video is opened.
 */
export function VideoThumbnail({
    video,
    className,
    eager = false,
}: {
    video: LearningVideoCard;
    className?: string;
    eager?: boolean;
}) {
    const duration = formatDuration(video.duration_seconds);
    const progress = video.progress;

    return (
        <div
            className={cn(
                'bg-muted relative aspect-video overflow-hidden rounded-lg',
                className,
            )}
        >
            {video.thumbnail ? (
                <img
                    src={video.thumbnail}
                    alt=""
                    loading={eager ? 'eager' : 'lazy'}
                    decoding="async"
                    className="size-full object-cover transition-transform duration-300 group-hover:scale-[1.02]"
                />
            ) : (
                <div className="text-muted-foreground flex size-full items-center justify-center">
                    <PlayCircle className="size-10" aria-hidden="true" />
                </div>
            )}
            {duration && (
                <span className="absolute right-2 bottom-2 rounded-md bg-black/75 px-1.5 py-0.5 text-xs font-medium text-white tabular-nums">
                    {duration}
                </span>
            )}
            {progress?.completed && (
                <span className="bg-success absolute top-2 left-2 rounded-full p-0.5 text-white">
                    <CheckCircle2 className="size-4" aria-hidden="true" />
                </span>
            )}
            {progress && !progress.completed && progress.percent > 0 && (
                <span
                    className="absolute inset-x-0 bottom-0 h-1 bg-black/30"
                    aria-hidden="true"
                >
                    <span
                        className="bg-primary block h-full"
                        style={{ width: `${Math.min(100, progress.percent)}%` }}
                    />
                </span>
            )}
        </div>
    );
}

/** A learning video's card: picture, title, when it was published and how far this person got. */
export default function VideoCard({
    video,
    eager = false,
}: {
    video: LearningVideoCard;
    eager?: boolean;
}) {
    const { t, locale } = useTranslation();
    const progress = video.progress;

    return (
        <Link
            href={video.url}
            className="group bg-card focus-visible:ring-ring/50 flex flex-col gap-3 rounded-xl border p-3 shadow-xs transition-shadow hover:shadow-md focus-visible:ring-3 focus-visible:outline-none"
            aria-label={t('learning.card.play', { title: video.title })}
        >
            <VideoThumbnail video={video} eager={eager} />
            <div className="min-w-0 space-y-1 px-1 pb-1">
                <p className="text-muted-foreground flex flex-wrap items-center gap-x-2 text-xs">
                    <span className="truncate">{video.category.name}</span>
                    {video.published_at && (
                        <>
                            <span aria-hidden="true">·</span>
                            <time dateTime={video.published_at}>
                                {timeAgo(video.published_at, locale)}
                            </time>
                        </>
                    )}
                </p>
                <h3 className="line-clamp-2 text-sm leading-snug font-medium">
                    {video.title}
                </h3>
                {progress && (
                    <p
                        className={cn(
                            'text-xs',
                            progress.completed
                                ? 'text-success'
                                : 'text-muted-foreground',
                        )}
                    >
                        {progress.completed
                            ? t('learning.card.completed')
                            : t('learning.card.watched', {
                                  percent: progress.percent,
                              })}
                    </p>
                )}
            </div>
        </Link>
    );
}

/**
 * The grid every list of videos is laid out in: one to a row on a phone, two
 * on a tablet, three and then four on wider screens.
 */
export function VideoGrid({ children }: { children: React.ReactNode }) {
    return (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            {children}
        </div>
    );
}

/** Placeholders while videos load, in the grid's own shape. */
export function VideoGridSkeleton({ count = 4 }: { count?: number }) {
    return (
        <VideoGrid>
            {Array.from({ length: count }, (_, index) => (
                <div
                    key={index}
                    className="bg-card space-y-3 rounded-xl border p-3"
                    aria-hidden="true"
                >
                    <Skeleton className="aspect-video w-full rounded-lg" />
                    <Skeleton className="h-3 w-1/3" />
                    <Skeleton className="h-4 w-4/5" />
                </div>
            ))}
        </VideoGrid>
    );
}
