import { Link } from '@inertiajs/react';
import Panel from '@/components/dashboard/panel';
import Notice from '@/components/notice';
import LateSection from '@/components/skeleton/late-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import type { LearningDashboard } from '@/types/learning';
import VideoCard, { VideoGrid } from './video-card';
import partnerLearningShape from '@/skeletons/partner-learning.json';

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
        <LateSection
            name="partner-learning"
            shape={partnerLearningShape as Shape}
            data="learning"
        >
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
        </LateSection>
    );
}
