import { Deferred, Link } from '@inertiajs/react';
import Panel from '@/components/dashboard/panel';
import Notice from '@/components/notice';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { LearningDashboard } from '@/types/learning';
import VideoCard, { VideoGrid, VideoGridSkeleton } from './video-card';

/**
 * The bottom of the Partner dashboard: the Learning Center's newest videos
 * staff chose for it, with a way to see them all (decided 2026-12-14). Loaded
 * after the page, so it never slows the figures above it.
 */
export default function LearningDashboardSection({
    learning,
}: {
    learning?: LearningDashboard;
}) {
    const { t } = useTranslation();

    return (
        <Deferred data="learning" fallback={<LearningPanelSkeleton />}>
            {learning?.error ? (
                <Notice tone="danger">{t('learning.dashboard.error')}</Notice>
            ) : learning?.videos && learning.videos.length > 0 ? (
                <Panel
                    title={t('learning.dashboard.title')}
                    description={t('learning.dashboard.description')}
                    action={
                        learning.url ? (
                            <Button variant="outline" size="sm" asChild>
                                <Link href={learning.url}>
                                    {t('learning.dashboard.view_all')}
                                </Link>
                            </Button>
                        ) : undefined
                    }
                >
                    <VideoGrid>
                        {learning.videos.map((video) => (
                            <VideoCard key={video.id} video={video} />
                        ))}
                    </VideoGrid>
                </Panel>
            ) : null}
        </Deferred>
    );
}

function LearningPanelSkeleton() {
    const { t } = useTranslation();

    return (
        <Panel title={t('learning.dashboard.title')}>
            <VideoGridSkeleton />
        </Panel>
    );
}
