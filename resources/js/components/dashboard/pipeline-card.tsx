import LoadError from '@/components/dashboard/load-error';
import Panel from '@/components/dashboard/panel';
import Segments from '@/components/dashboard/segments';
import { useTranslation } from '@/hooks/use-translation';
import type { StagesData } from '@/types/business-dashboard';

/**
 * Where the period's orders stand now, and how the finished ones ended. Nothing
 * at all for somebody who may not see orders.
 */
export default function PipelineCard({ stages }: { stages?: StagesData }) {
    const { t, locale } = useTranslation();

    if (stages?.error) {
        return <LoadError only={['stages']} />;
    }

    if (!stages?.pipeline) {
        return null;
    }

    return (
        <Panel
            title={t('dashboard.kit.pipeline.title')}
            description={t('dashboard.kit.pipeline.description', {
                count: (stages.total ?? 0).toLocaleString(locale),
            })}
            contentClassName="flex flex-col"
        >
            {stages.total === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('dashboard.kit.pipeline.empty')}
                </p>
            ) : (
                <>
                    <Segments segments={stages.pipeline} />
                    <dl className="mt-auto grid grid-cols-3 gap-3 border-t pt-4 not-first:mt-4">
                        {(
                            [
                                'delivery_success',
                                'return',
                                'cancellation',
                            ] as const
                        ).map((key) => {
                            const rate = stages[key];

                            return (
                                <div key={key} className="min-w-0 space-y-0.5">
                                    <dt className="text-muted-foreground text-xs">
                                        {t(`dashboard.admin.stages.${key}`)}
                                    </dt>
                                    <dd
                                        className="font-semibold"
                                        title={t(
                                            `dashboard.admin.stages.${key}_basis`,
                                            {
                                                numerator: rate?.numerator ?? 0,
                                                denominator:
                                                    rate?.denominator ?? 0,
                                            },
                                        )}
                                    >
                                        {rate?.available ? rate.formatted : '—'}
                                    </dd>
                                </div>
                            );
                        })}
                    </dl>
                </>
            )}
        </Panel>
    );
}
