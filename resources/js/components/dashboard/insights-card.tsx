import { Link } from '@inertiajs/react';
import {
    ChevronRight,
    CircleAlert,
    Lightbulb,
    TrendingUp,
    TriangleAlert,
    type LucideIcon,
} from 'lucide-react';
import LoadError from '@/components/dashboard/load-error';
import Panel from '@/components/dashboard/panel';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { Insight, InsightsData } from '@/types/business-dashboard';

const tones: Record<Insight['tone'], { icon: LucideIcon; tile: string }> = {
    success: { icon: TrendingUp, tile: 'bg-success-subtle text-success' },
    warning: { icon: TriangleAlert, tile: 'bg-warning-subtle text-warning' },
    danger: { icon: CircleAlert, tile: 'bg-danger-subtle text-danger' },
    info: { icon: Lightbulb, tile: 'bg-info-subtle text-info' },
};

/** What the figures add up to, a sentence each, written by the server. */
export default function InsightsCard({
    insights,
}: {
    insights?: InsightsData;
}) {
    const { t } = useTranslation();

    if (insights?.error) {
        return <LoadError only={['insights']} />;
    }

    if (!insights?.items) {
        return null;
    }

    return (
        <Panel
            title={t('dashboard.kit.insights.title')}
            description={t('dashboard.kit.insights.description')}
        >
            {insights.items.length === 0 ? (
                <p className="text-muted-foreground text-sm text-pretty">
                    {t('dashboard.kit.insights.empty')}
                </p>
            ) : (
                <ul className="divide-y">
                    {insights.items.map((insight) => {
                        const { icon: Icon, tile } = tones[insight.tone];

                        return (
                            <li
                                key={insight.key}
                                className="relative flex items-start gap-3 py-3 first:pt-0 last:pb-0"
                            >
                                <span
                                    aria-hidden="true"
                                    className={cn(
                                        'flex size-7 shrink-0 items-center justify-center rounded-lg',
                                        tile,
                                    )}
                                >
                                    <Icon className="size-3.5" />
                                </span>
                                <div className="min-w-0 flex-1 space-y-0.5">
                                    <p className="text-sm leading-5 font-medium text-pretty">
                                        {insight.href ? (
                                            <Link
                                                href={insight.href}
                                                className="underline-offset-4 after:absolute after:inset-0 hover:underline"
                                            >
                                                {insight.title}
                                            </Link>
                                        ) : (
                                            insight.title
                                        )}
                                    </p>
                                    <p className="text-muted-foreground text-xs leading-5 text-pretty">
                                        {insight.body}
                                    </p>
                                </div>
                                {insight.href && (
                                    <ChevronRight
                                        aria-hidden="true"
                                        className="text-muted-foreground mt-0.5 size-4 shrink-0"
                                    />
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </Panel>
    );
}
