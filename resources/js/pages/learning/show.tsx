import { Head, Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useCallback, useState } from 'react';
import DetailList, { DetailItem } from '@/components/detail-list';
import { formatDuration } from '@/components/learning/format';
import VideoCard, { VideoGrid } from '@/components/learning/video-card';
import VideoPlayer from '@/components/learning/video-player';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import { index as learningIndex } from '@/routes/learning';
import type { LearningVideoDetail } from '@/types/learning';

type Props = {
    video: LearningVideoDetail;
    progress_url: string;
    /** The Learning Center this video belongs to: the partner's, or the vendor panel's (D112). */
    index_url: string;
};

type Progress = LearningVideoDetail['progress'];

/**
 * One learning video (decided 2026-12-14), laid out as Banij's other detail
 * pages are: the header with its status, the player and what the video is
 * about in the main column, and beside it the person's progress, the
 * video's details and the one before and after it in its category. Related
 * videos follow.
 */
export default function LearningVideo({
    video,
    progress_url,
    index_url,
}: Props) {
    const { t, locale } = useTranslation();
    const [progress, setProgress] = useState<Progress>(video.progress);
    const onProgress = useCallback(
        (answer: NonNullable<Progress>) => setProgress(answer),
        [],
    );

    const status = watchStatus(progress);
    const published = video.published_at
        ? new Date(video.published_at).toLocaleDateString(locale, {
              dateStyle: 'medium',
          })
        : null;
    const duration = formatDuration(video.duration_seconds);

    return (
        <>
            <Head title={video.title} />

            <PageContainer>
                <PageHeader
                    title={video.title}
                    back={{
                        href: index_url,
                        label: t('learning.show.back'),
                    }}
                    meta={
                        <>
                            <span className="text-muted-foreground text-sm">
                                {video.category.name}
                            </span>
                            <StatusPill
                                tone={status.tone}
                                label={t(`learning.show.status.${status.key}`)}
                            />
                        </>
                    }
                />

                <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_20rem] xl:grid-cols-[minmax(0,1fr)_22rem]">
                    <div className="grid min-w-0 content-start gap-4 sm:gap-6">
                        <SectionCard contentClassName="p-0">
                            <VideoPlayer
                                video={video}
                                progressUrl={progress_url}
                                onProgress={onProgress}
                            />
                        </SectionCard>

                        {video.description && (
                            <SectionCard title={t('learning.show.about')}>
                                <p className="text-sm leading-relaxed text-pretty whitespace-pre-line">
                                    {video.description}
                                </p>
                            </SectionCard>
                        )}
                    </div>

                    <aside className="grid min-w-0 content-start gap-4 sm:gap-6">
                        <SectionCard title={t('learning.show.your_progress')}>
                            <ProgressSummary
                                progress={progress}
                                tone={status.tone}
                            />
                        </SectionCard>

                        <SectionCard title={t('learning.show.details')}>
                            <DetailList columns={1}>
                                <DetailItem label={t('learning.show.category')}>
                                    {video.category.name}
                                </DetailItem>
                                {published && (
                                    <DetailItem
                                        label={t('learning.show.published')}
                                    >
                                        {published}
                                    </DetailItem>
                                )}
                                {duration && (
                                    <DetailItem
                                        label={t('learning.show.duration')}
                                    >
                                        <span className="tabular-nums">
                                            {duration}
                                        </span>
                                    </DetailItem>
                                )}
                            </DetailList>
                        </SectionCard>

                        {(video.previous || video.next) && (
                            <SectionCard
                                title={t('learning.show.in_category')}
                                description={video.category.name}
                                contentClassName="p-2"
                            >
                                <ul className="grid gap-1">
                                    {video.previous && (
                                        <li>
                                            <Neighbour
                                                direction="previous"
                                                video={video.previous}
                                            />
                                        </li>
                                    )}
                                    {video.next && (
                                        <li>
                                            <Neighbour
                                                direction="next"
                                                video={video.next}
                                            />
                                        </li>
                                    )}
                                </ul>
                            </SectionCard>
                        )}
                    </aside>
                </div>

                {video.related.length > 0 && (
                    <SectionCard
                        title={t('learning.show.related')}
                        contentClassName="p-4"
                    >
                        <VideoGrid>
                            {video.related.map((related) => (
                                <VideoCard key={related.id} video={related} />
                            ))}
                        </VideoGrid>
                    </SectionCard>
                )}
            </PageContainer>
        </>
    );
}

LearningVideo.layout = {
    breadcrumbs: [{ title: 'nav.learning_center', href: learningIndex() }],
};

/** Where the person is with this video, as a status everyone reads the same way. */
function watchStatus(progress: Progress): {
    key: 'completed' | 'in_progress' | 'not_started';
    tone: StatusTone;
} {
    if (progress?.completed) {
        return { key: 'completed', tone: 'success' };
    }

    if (progress && progress.percent > 0) {
        return { key: 'in_progress', tone: 'info' };
    }

    return { key: 'not_started', tone: 'neutral' };
}

function ProgressSummary({
    progress,
    tone,
}: {
    progress: Progress;
    tone: StatusTone;
}) {
    const { t } = useTranslation();
    const percent = Math.min(100, progress?.percent ?? 0);
    const stoppedAt =
        progress && !progress.completed && progress.position_seconds > 0
            ? formatDuration(progress.position_seconds)
            : null;

    return (
        <div className="space-y-3">
            <p className="text-xl font-semibold tracking-tight tabular-nums sm:text-2xl">
                {t('learning.show.progress', { percent: String(percent) })}
            </p>
            <div
                className="bg-muted h-1.5 overflow-hidden rounded-full"
                role="progressbar"
                aria-valuenow={percent}
                aria-valuemin={0}
                aria-valuemax={100}
                aria-label={t('learning.show.your_progress')}
            >
                <div
                    className={cn(
                        'h-full transition-[width] duration-300',
                        tone === 'success' ? 'bg-success' : 'bg-brand',
                    )}
                    style={{ width: `${percent}%` }}
                />
            </div>
            <p className="text-muted-foreground text-sm">
                {progress?.completed
                    ? t('learning.show.completed')
                    : stoppedAt
                      ? t('learning.show.stopped_at', { time: stoppedAt })
                      : t('learning.show.progress_hint')}
            </p>
        </div>
    );
}

/** The video before or after this one in its category. */
function Neighbour({
    direction,
    video,
}: {
    direction: 'previous' | 'next';
    video: { id: string; title: string; url: string };
}) {
    const { t } = useTranslation();
    const Icon = direction === 'previous' ? ChevronLeft : ChevronRight;

    return (
        <Link
            href={video.url}
            className="hover:bg-muted/60 focus-visible:ring-ring/50 flex items-center gap-3 rounded-lg px-3 py-2.5 transition-colors outline-none focus-visible:ring-3"
        >
            <span className="bg-muted text-muted-foreground flex size-8 shrink-0 items-center justify-center rounded-md">
                <Icon className="size-4" aria-hidden="true" />
            </span>
            <span className="grid min-w-0">
                <span className="text-muted-foreground text-xs">
                    {t(`learning.show.${direction}`)}
                </span>
                <span className="truncate text-sm font-medium">
                    {video.title}
                </span>
            </span>
        </Link>
    );
}
