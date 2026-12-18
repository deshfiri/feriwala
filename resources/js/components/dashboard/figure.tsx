import { ArrowDownRight, ArrowUpRight, Minus } from 'lucide-react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { MetricChange, MetricValue } from '@/types/business-dashboard';

/**
 * A figure as the server wrote it, with its paisa set smaller and quieter: they
 * are there to be exact, and out of the way of reading the taka.
 */
export function Figure({
    value,
    className,
}: {
    value: string;
    className?: string;
}) {
    const [, taka, paisa] = /^(.*\d)(\.\d{2})$/.exec(value) ?? [];

    return (
        <span className={cn('whitespace-nowrap', className)}>
            {taka === undefined ? (
                value
            ) : (
                <>
                    {taka}
                    <span className="text-muted-foreground text-[0.7em] leading-none font-medium">
                        {paisa}
                    </span>
                </>
            )}
        </span>
    );
}

const changes = {
    up: { icon: ArrowUpRight, className: 'text-success' },
    down: { icon: ArrowDownRight, className: 'text-danger' },
    flat: { icon: Minus, className: 'text-muted-foreground' },
};

/**
 * How far a figure moved since the period before. The arrow says which way, and
 * so do the words read out in its place, so the colour is never alone (§33.9).
 */
export function Change({
    change,
    className,
}: {
    change?: MetricChange | null;
    className?: string;
}) {
    const { t } = useTranslation();

    if (!change) {
        return null;
    }

    const { icon: Icon, className: ink } = changes[change.direction];

    return (
        <span
            className={cn(
                'inline-flex items-center gap-0.5 text-xs font-semibold whitespace-nowrap',
                ink,
                className,
            )}
        >
            <Icon aria-hidden="true" className="size-3.5" />
            <span aria-hidden="true">{change.percent}%</span>
            <span className="sr-only">
                {t(`dashboard.kit.change.${change.direction}`, {
                    percent: change.percent,
                })}
            </span>
        </span>
    );
}

/** A figure that may not be there: its words, or why it is not. */
export function metricText(metric: MetricValue, unavailable: string): string {
    return metric.available ? metric.formatted : unavailable;
}
