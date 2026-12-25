import { useRef } from 'react';
import { useKeepInView } from '@/components/section-tabs';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectSeparator,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type OrderStatusTab = {
    value: string;
    kind: 'all' | 'step' | 'exception';
};

/**
 * The order list's status tabs (owner, 2026-12-26: the one long row ran off
 * the screen). The same tabs in the same order, laid out in two rows:
 *
 * - "All orders" and the steps of an order's life, Pending to Delivered, as
 *   underlined tabs on one row;
 * - the exceptions (On hold, Delivery failed …) under them as small chips that
 *   wrap, the chosen one filled in the sidebar's colour.
 *
 * Where the steps do not fit one row (a phone, a tablet, a small laptop with
 * the sidebar open) it is one full-width list showing the tab open and its
 * count, which opens every tab with its count, steps first, a line, then the
 * exceptions. Which of the two is decided by the room the list has (a
 * container query, 58rem: the English steps are about 57rem), not the
 * screen's width, so the sidebar's state counts and nothing moves after the
 * first paint. Choosing a tab filters the list in place, as before.
 */
export default function OrderStatusBar({
    tabs,
    counts,
    active,
    onChoose,
}: {
    tabs: OrderStatusTab[];
    counts: Record<string, number>;
    active: string;
    onChoose: (value: string) => void;
}) {
    const { t, locale } = useTranslation();
    const stepsRef = useRef<HTMLDivElement>(null);
    const main = tabs.filter((tab) => tab.kind !== 'exception');
    const exceptions = tabs.filter((tab) => tab.kind === 'exception');
    const label = (value: string) => t(`orders.admin.tabs.${value}`);
    const count = (value: string) =>
        (counts[value] ?? 0).toLocaleString(locale);

    // Longer labels (Bangla) than the 58rem allow for scroll; the open one stays in view.
    useKeepInView(stepsRef, `[data-tab-key="${active}"]`);

    const item = (tab: OrderStatusTab) => (
        <SelectItem key={tab.value} value={tab.value}>
            {label(tab.value)}
            <span className="bg-muted rounded-full px-1.5 text-xs tabular-nums">
                {count(tab.value)}
            </span>
        </SelectItem>
    );

    return (
        <div className="@container">
            <div className="@min-[58rem]:hidden">
                <Select value={active} onValueChange={onChoose}>
                    <SelectTrigger
                        className="w-full"
                        aria-label={t('orders.admin.tabs.label')}
                        data-test="order-status-select"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectGroup>{main.map(item)}</SelectGroup>
                        <SelectSeparator />
                        <SelectGroup>{exceptions.map(item)}</SelectGroup>
                    </SelectContent>
                </Select>
            </div>

            <div
                role="tablist"
                aria-label={t('orders.admin.tabs.label')}
                data-test="order-status-bar"
                className="hidden space-y-3 @min-[58rem]:block"
            >
                <div
                    ref={stepsRef}
                    className="flex snap-x scrollbar-none overflow-x-auto border-b"
                >
                    {main.map((tab) => {
                        const selected = active === tab.value;

                        return (
                            <button
                                key={tab.value}
                                type="button"
                                role="tab"
                                aria-selected={selected}
                                data-test={`order-tab-${tab.value}`}
                                data-tab-key={tab.value}
                                onClick={() => onChoose(tab.value)}
                                className={cn(
                                    'focus-visible:ring-ring -mb-px flex h-10 shrink-0 snap-start items-center gap-1.5 border-b-2 px-3 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                                    tab.kind === 'all' && 'mr-1',
                                    selected
                                        ? 'border-primary text-foreground font-medium'
                                        : 'text-muted-foreground hover:text-foreground border-transparent',
                                )}
                            >
                                {label(tab.value)}
                                <span
                                    className={cn(
                                        'inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-xs tabular-nums',
                                        selected
                                            ? 'bg-primary text-primary-foreground'
                                            : 'bg-muted',
                                    )}
                                >
                                    {count(tab.value)}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <div className="flex flex-wrap gap-1.5">
                    {exceptions.map((tab) => {
                        const selected = active === tab.value;

                        return (
                            <button
                                key={tab.value}
                                type="button"
                                role="tab"
                                aria-selected={selected}
                                data-test={`order-tab-${tab.value}`}
                                data-tab-key={tab.value}
                                onClick={() => onChoose(tab.value)}
                                className={cn(
                                    'focus-visible:ring-ring inline-flex h-8 items-center gap-1.5 rounded-full border px-2.5 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                                    selected
                                        ? 'bg-nav-active text-nav-active-foreground border-transparent font-medium'
                                        : 'bg-background text-muted-foreground hover:bg-muted hover:text-foreground',
                                )}
                            >
                                {label(tab.value)}
                                <span
                                    className={cn(
                                        'inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-xs tabular-nums',
                                        selected ? 'bg-white/20' : 'bg-muted',
                                    )}
                                >
                                    {count(tab.value)}
                                </span>
                            </button>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}
