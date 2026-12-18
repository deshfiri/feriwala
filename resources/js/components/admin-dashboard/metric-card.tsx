import StatCard, { type StatCardTone } from '@/components/stat-card';
import { useTranslation } from '@/hooks/use-translation';
import type { MetricValue } from '@/types/admin-dashboard';
import type { LucideIcon } from 'lucide-react';

/**
 * One headline figure: the server's formatted value, the previous period
 * beside it, and the change spelled out. An unavailable figure says why
 * instead of showing a misleading zero.
 *
 * `against="yesterday"` is for the "Today" row, whose comparison is yesterday
 * up to the same time rather than a period of its own.
 */
export default function MetricCard({
    label,
    metric,
    icon,
    tone,
    hint,
    size = 'default',
    against = 'previous',
    className,
}: {
    label: string;
    metric: MetricValue;
    icon?: LucideIcon;
    tone?: StatCardTone;
    hint?: string;
    size?: 'default' | 'compact';
    against?: 'previous' | 'yesterday';
    className?: string;
}) {
    const { t } = useTranslation();

    if (!metric.available) {
        return (
            <StatCard
                label={label}
                value={
                    <span className="text-muted-foreground">
                        {t('dashboard.admin.unavailable')}
                    </span>
                }
                hint={metric.reason}
                icon={icon}
                tone="neutral"
                size={size}
                className={className}
            />
        );
    }

    return (
        <StatCard
            label={label}
            value={metric.formatted}
            icon={icon}
            tone={tone}
            size={size}
            className={className}
            hint={
                hint ??
                (metric.previous
                    ? t(
                          against === 'yesterday'
                              ? 'dashboard.admin.yesterday'
                              : 'dashboard.admin.previous',
                          { value: metric.previous },
                      )
                    : undefined)
            }
            change={
                metric.change
                    ? {
                          direction: metric.change.direction,
                          label: t(
                              `dashboard.admin.${against === 'yesterday' ? 'change_yesterday' : 'change'}.${metric.change.direction}`,
                              {
                                  percent: metric.change.percent,
                              },
                          ),
                      }
                    : undefined
            }
        />
    );
}
