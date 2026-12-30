import { Head, Link } from '@inertiajs/react';
import { useCallback, useLayoutEffect, useRef, useState } from 'react';
import { ArrowRight, CheckCircle2, PlayCircle } from '@/components/icons';
import { RICH_TEXT } from '@/components/forms/rich-text-editor';
import { formatDuration } from '@/components/learning/format';
import VideoPlayer from '@/components/learning/video-player';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';
import { cn } from '@/lib/utils';
import { index as learningIndex } from '@/routes/learning';
import type {
    LearningLesson,
    LearningVideoDetail,
    LearningWatched,
} from '@/types/learning';

type Props = {
    video: LearningVideoDetail;
    /** Every lesson of this side, sent once and kept while nothing changes. */
    lessons: LearningLesson[];
    /** How far this person is with each lesson they have started. */
    watched: LearningWatched;
    progress_url: string;
    /** The Learning Center this video belongs to: the partner's, or the vendor panel's (D112). */
    index_url: string;
};

type Progress = LearningVideoDetail['progress'];

/** On the server there is no layout, and nothing to scroll. */
const useBeforePaint =
    typeof window === 'undefined' ? () => {} : useLayoutEffect;

/**
 * One lesson (redesigned 2026-12-25): the player and the lesson's notes, and
 * beside them every other lesson, the one playing marked, to go straight on to
 * the next. On a phone the notes come after the video and the lessons after
 * them. Going to another lesson is a visit like any other, and only the
 * lesson's own part comes from the server: the list was sent once.
 */
export default function LearningVideo({
    video,
    lessons,
    watched,
    progress_url,
    index_url,
}: Props) {
    const { t } = useTranslation();
    const [progress, setProgress] = useState<{ id: string; value: Progress }>({
        id: video.id,
        value: video.progress,
    });
    // A new lesson starts from its own progress, not the last one's.
    const current = progress.id === video.id ? progress.value : video.progress;
    const onProgress = useCallback(
        (answer: NonNullable<Progress>) =>
            setProgress({ id: video.id, value: answer }),
        [video.id],
    );

    const status = watchStatus(current);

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
                                label={
                                    status.key === 'in_progress' && current
                                        ? t('learning.show.progress', {
                                              percent: String(
                                                  Math.min(
                                                      100,
                                                      current.percent,
                                                  ),
                                              ),
                                          })
                                        : t(
                                              `learning.show.status.${status.key}`,
                                          )
                                }
                            />
                        </>
                    }
                />

                <div className="grid grid-cols-1 items-start gap-4 sm:gap-6 lg:grid-cols-[minmax(0,1fr)_22rem] xl:grid-cols-[minmax(0,1fr)_24rem]">
                    <div className="grid min-w-0 content-start gap-4 sm:gap-6">
                        <SectionCard contentClassName="p-0">
                            <VideoPlayer
                                key={video.id}
                                video={video}
                                progressUrl={progress_url}
                                onProgress={onProgress}
                            />
                        </SectionCard>

                        {video.notes && (
                            <SectionCard title={t('learning.show.notes')}>
                                <div
                                    className={cn(RICH_TEXT, NOTES)}
                                    dangerouslySetInnerHTML={{
                                        __html: video.notes,
                                    }}
                                />
                            </SectionCard>
                        )}
                    </div>

                    {lessons.length > 1 && (
                        <MoreLessons
                            lessons={lessons}
                            playing={video.id}
                            watched={{
                                ...watched,
                                ...(current
                                    ? {
                                          [video.id]: {
                                              percent: current.percent,
                                              completed: current.completed,
                                          },
                                      }
                                    : {}),
                            }}
                            indexUrl={index_url}
                        />
                    )}
                </div>
            </PageContainer>
        </>
    );
}

LearningVideo.layout = {
    breadcrumbs: [{ title: 'nav.learning_center', href: learningIndex() }],
};

/**
 * Notes read a little larger than a form's text, with the list's markers and
 * a quote's bar in the brand: a tip or a warning stands out without a colour
 * of its own.
 */
const NOTES = [
    'sm:text-[0.9375rem] sm:leading-7',
    '[&_li]:marker:text-brand [&_ol>li]:marker:font-semibold',
    '[&_blockquote]:border-brand [&_blockquote]:bg-brand-subtle/50 [&_blockquote]:rounded-r-lg',
    '[&_a]:text-brand [&_a]:underline-offset-2',
    '[&_h2]:text-base [&_h3]:text-[0.9375rem]',
].join(' ');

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

/**
 * The other lessons, beside the player on a computer, where the list keeps
 * in view and scrolls on its own; under the notes on a phone. The lesson
 * playing is marked and brought into the list's view, without moving the page.
 */
function MoreLessons({
    lessons,
    playing,
    watched,
    indexUrl,
}: {
    lessons: LearningLesson[];
    playing: string;
    watched: LearningWatched;
    indexUrl: string;
}) {
    const { t } = useTranslation();
    const list = useRef<HTMLDivElement>(null);

    useBeforePaint(() => {
        const box = list.current;
        const row = box?.querySelector<HTMLElement>('[aria-current="page"]');

        if (!box || !row || box.scrollHeight <= box.clientHeight) {
            return;
        }

        const top = row.offsetTop - box.offsetTop;
        const bottom = top + row.offsetHeight;

        if (top < box.scrollTop || bottom > box.scrollTop + box.clientHeight) {
            box.scrollTop = Math.max(
                0,
                top - (box.clientHeight - row.offsetHeight) / 2,
            );
        }
    }, [playing]);

    return (
        <SectionCard
            title={t('learning.show.more_lessons')}
            actionsInline
            actions={
                <Link
                    href={indexUrl}
                    className="text-brand focus-visible:ring-ring/50 inline-flex items-center gap-1 rounded-md text-sm font-medium outline-none hover:underline focus-visible:ring-3"
                >
                    {t('learning.show.all_lessons')}
                    <ArrowRight className="size-4" aria-hidden="true" />
                </Link>
            }
            className="lg:sticky lg:top-[calc(var(--header-height)+var(--safe-top)+1.5rem)] lg:max-h-[calc(100svh-var(--header-height)-var(--safe-top)-3rem)]"
            contentClassName="p-0 lg:flex lg:min-h-0 lg:flex-1 lg:flex-col"
        >
            <div
                ref={list}
                className="lg:min-h-0 lg:flex-1 lg:overflow-y-auto lg:overscroll-contain"
            >
                <ol
                    className="divide-y"
                    aria-label={t('learning.show.more_lessons')}
                >
                    {lessons.map((lesson) => (
                        <li key={lesson.id}>
                            <LessonRow
                                lesson={lesson}
                                playing={lesson.id === playing}
                                progress={watched[lesson.id]}
                            />
                        </li>
                    ))}
                </ol>
            </div>
        </SectionCard>
    );
}

function LessonRow({
    lesson,
    playing,
    progress,
}: {
    lesson: LearningLesson;
    playing: boolean;
    progress?: { percent: number; completed: boolean };
}) {
    const { t } = useTranslation();
    const duration = formatDuration(lesson.duration_seconds);

    return (
        <Link
            href={lesson.url}
            prefetch
            aria-current={playing ? 'page' : undefined}
            className={cn(
                'group focus-visible:ring-ring/50 flex items-start gap-3 px-4 py-3 transition-colors outline-none focus-visible:ring-3 focus-visible:ring-inset sm:px-5',
                playing ? 'bg-brand-subtle' : 'hover:bg-muted/60',
            )}
        >
            <span className="bg-muted relative aspect-video w-32 shrink-0 overflow-hidden rounded-lg sm:w-36">
                {lesson.thumbnail ? (
                    <img
                        src={lesson.thumbnail}
                        alt=""
                        loading="lazy"
                        decoding="async"
                        className="size-full object-cover"
                    />
                ) : (
                    !playing && (
                        <span className="text-muted-foreground flex size-full items-center justify-center">
                            <PlayCircle className="size-7" aria-hidden="true" />
                        </span>
                    )
                )}
                {playing ? (
                    <span className="absolute inset-0 flex items-center justify-center bg-black/45 text-xs font-semibold text-white">
                        {t('learning.show.playing')}
                    </span>
                ) : (
                    duration && (
                        <span className="absolute right-1.5 bottom-1.5 rounded-md bg-black/75 px-1.5 py-0.5 text-xs font-medium text-white tabular-nums">
                            {duration}
                        </span>
                    )
                )}
                {progress?.completed && (
                    <span className="bg-success absolute top-1.5 left-1.5 rounded-full p-0.5 text-white">
                        <CheckCircle2 className="size-3.5" aria-hidden="true" />
                        <span className="sr-only">
                            {t('learning.show.status.completed')}
                        </span>
                    </span>
                )}
                {progress && !progress.completed && progress.percent > 0 && (
                    <span
                        className="absolute inset-x-0 bottom-0 h-1 bg-black/30"
                        aria-hidden="true"
                    >
                        <span
                            className="bg-brand block h-full"
                            style={{
                                width: `${Math.min(100, progress.percent)}%`,
                            }}
                        />
                    </span>
                )}
            </span>
            <span className="grid min-w-0 gap-1 pt-0.5">
                <span className="text-brand truncate text-xs font-medium">
                    {lesson.category.name}
                </span>
                <span className="line-clamp-2 text-sm leading-snug font-medium">
                    {lesson.title}
                </span>
            </span>
        </Link>
    );
}
