import MetricCard from '@/components/admin-dashboard/metric-card';
import Notice from '@/components/notice';
import { StatCardGrid, type StatCardTone } from '@/components/stat-card';
import { useTranslation } from '@/hooks/use-translation';
import type { MetricValue } from '@/types/admin-dashboard';
import type { LucideIcon } from 'lucide-react';

export type TodayCard = {
    key: string;
    label: string;
    metric: MetricValue;
    icon: LucideIcon;
    tone?: StatCardTone;
};

/**
 * Today so far, in the very cards the overview below uses, each against
 * yesterday by this time. Nothing at all when the viewer may see none of it.
 */
export default function TodayRow({
    cards,
    error = false,
}: {
    cards: TodayCard[];
    error?: boolean;
}) {
    const { t } = useTranslation();

    if (error) {
        return (
            <Notice tone="danger">{t('dashboard.admin.widget_error')}</Notice>
        );
    }

    if (cards.length === 0) {
        return null;
    }

    return (
        <StatCardGrid>
            {cards.map((card) => (
                <MetricCard
                    key={card.key}
                    label={card.label}
                    metric={card.metric}
                    icon={card.icon}
                    tone={card.tone}
                    against="yesterday"
                />
            ))}
        </StatCardGrid>
    );
}

/** The cards a server sent, in the order given, leaving out the ones it did not. */
export function present(
    cards: (TodayCard | false | undefined | null)[],
): TodayCard[] {
    return cards.filter(Boolean) as TodayCard[];
}
