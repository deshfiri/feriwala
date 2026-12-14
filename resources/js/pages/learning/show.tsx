import { Head, Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useCallback, useState } from 'react';
import { formatDuration } from '@/components/learning/format';
import VideoCard, { VideoGrid } from '@/components/learning/video-card';
import VideoPlayer from '@/components/learning/video-player';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import {
    index as learningIndex,
    show as learningShow,
} from '@/routes/learning';
import type { LearningVideoDetail } from '@/types/learning';

type Props = {
    video: LearningVideoDetail;
    progress_url: string;
};

/**
 * One learning video (decided 2026-12-14): its player, what it is about, how
 * far this person got, the one before and after it in its category, and
 * related videos.
 */
export default function LearningVideo({ video, progress_url }: Props) {
    const { t, locale } = useTranslation();
    const [progress, setProgress] = useState(video.progress);
    const onProgress = useCallback(
        (answer: {
            percent: number;
            position_seconds: number;
            completed: boolean;
        }) => setProgress(answer),
        [],
    );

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
                        href: learningIndex().url,
                        label: t('learning.show.back'),
                    }}
                    meta={
                        <span className="text-muted-foreground text-sm">
                            {[video.category.name, published, duration]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                    }
                />

                <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]">
                    <div className="min-w-0 space-y-4">
                        <VideoPlayer
                            video={video}
                            progressUrl={progress_url}
                            onProgress={onProgress}
                        />

                        {progress?.completed ? (
                            <Notice tone="success" inset>
                                {t('learning.show.completed')}
                            </Notice>
                        ) : null}

                        <div className="flex flex-wrap items-center justify-between gap-3">
                            {video.previous ? (
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={
                                            learningShow(video.previous.id).url
                                        }
                                    >
                                        <ChevronLeft aria-hidden="true" />
                                        <span className="max-w-48 truncate">
                                            {t('learning.show.previous')}:{' '}
                                            {video.previous.title}
                                        </span>
                                    </Link>
                                </Button>
                            ) : (
                                <span />
                            )}
                            {video.next && (
                                <Button variant="outline" size="sm" asChild>
                                    <Link
                                        href={learningShow(video.next.id).url}
                                    >
                                        <span className="max-w-48 truncate">
                                            {t('learning.show.next')}:{' '}
                                            {video.next.title}
                                        </span>
                                        <ChevronRight aria-hidden="true" />
                                    </Link>
                                </Button>
                            )}
                        </div>

                        {video.description && (
                            <SectionCard>
                                <p className="text-sm leading-relaxed whitespace-pre-line">
                                    {video.description}
                                </p>
                            </SectionCard>
                        )}
                    </div>

                    <aside className="space-y-4">
                        <SectionCard title={t('learning.show.category')}>
                            <dl className="space-y-2 text-sm">
                                <div className="flex justify-between gap-3">
                                    <dt className="text-muted-foreground">
                                        {t('learning.show.category')}
                                    </dt>
                                    <dd className="text-right font-medium">
                                        {video.category.name}
                                    </dd>
                                </div>
                                {published && (
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-muted-foreground">
                                            {t('learning.show.published')}
                                        </dt>
                                        <dd className="text-right font-medium">
                                            {published}
                                        </dd>
                                    </div>
                                )}
                                {duration && (
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-muted-foreground">
                                            {t('learning.show.duration')}
                                        </dt>
                                        <dd className="text-right font-medium tabular-nums">
                                            {duration}
                                        </dd>
                                    </div>
                                )}
                                {progress && (
                                    <div className="space-y-1.5 pt-1">
                                        <div className="flex justify-between gap-3">
                                            <dt className="text-muted-foreground">
                                                {t('learning.show.progress', {
                                                    percent: progress.percent,
                                                })}
                                            </dt>
                                        </div>
                                        <div
                                            className="bg-muted h-1.5 overflow-hidden rounded-full"
                                            aria-hidden="true"
                                        >
                                            <div
                                                className={
                                                    progress.completed
                                                        ? 'bg-success h-full'
                                                        : 'bg-primary h-full'
                                                }
                                                style={{
                                                    width: `${Math.min(100, progress.percent)}%`,
                                                }}
                                            />
                                        </div>
                                    </div>
                                )}
                            </dl>
                        </SectionCard>
                    </aside>
                </div>

                {video.related.length > 0 && (
                    <section
                        className="space-y-3"
                        aria-labelledby="related-videos"
                    >
                        <h2
                            id="related-videos"
                            className="text-base font-semibold"
                        >
                            {t('learning.show.related')}
                        </h2>
                        <VideoGrid>
                            {video.related.map((related) => (
                                <VideoCard key={related.id} video={related} />
                            ))}
                        </VideoGrid>
                    </section>
                )}
            </PageContainer>
        </>
    );
}

LearningVideo.layout = {
    breadcrumbs: [{ title: 'nav.learning_center', href: learningIndex() }],
};
