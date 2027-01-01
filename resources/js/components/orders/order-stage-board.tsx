import { useState } from 'react';
import { ChevronDown } from '@/components/icons';
import ListBoard, {
    BoardSections,
    BoardTile,
    type BoardItem,
} from '@/components/list-board';
import { useLitChoice } from '@/hooks/use-lit-choice';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** One tile: a stage an order can be at, or `all` of them. */
export type OrderStageTab = {
    value: string;
    kind: 'all' | 'step' | 'exception';
};

/**
 * Which orders, all in one place at the top of the list's card: its sections along the top,
 * then a thin tile for each step, and the exceptions on the line under them.
 * The same board for Banij staff and for a partner's own orders. Nothing in it
 * scrolls sideways or waits in a menu.
 */
export default function OrderStageBoard({
    sections,
    sectionsLabel,
    stages,
    counts,
    active,
    onOpen,
}: {
    /** Empty when there is one kind of order only: no switch is drawn. */
    sections: BoardItem[];
    sectionsLabel: string;
    stages: OrderStageTab[];
    /** How many orders each stage holds under the other filters. */
    counts: Record<string, number>;
    /** The stage in force; `all` for none. */
    active: string;
    onOpen: (stage: string) => void;
}) {
    const { t } = useTranslation();
    const [lit, press] = useLitChoice(active);
    const [choice, setChoice] = useState<{
        stage: string;
        open: boolean;
    } | null>(null);

    const steps = stages.filter((stage) => stage.kind !== 'exception');
    const exceptions = stages.filter((stage) => stage.kind === 'exception');
    // On a phone the exceptions are behind an arrow in the middle, nothing
    // around it (owner, 2027-01-02): open from the start when the stage in
    // force is one of them.
    const exceptionsOpen =
        choice?.stage === active
            ? choice.open
            : exceptions.some((stage) => stage.value === active);
    const tile = ({ value }: OrderStageTab) => (
        <BoardTile
            key={value}
            item={{
                key: value,
                label: t(`orders.admin.tabs.${value}`),
                count: counts[value] ?? 0,
                active: lit === value,
                onSelect: () => {
                    press(value);
                    onOpen(value);
                },
                test: `order-tab-${value}`,
            }}
            // Eight long names to a row: tighter until the card is wide.
            className="gap-1 px-1.5 text-xs tracking-tight @min-[22rem]:text-[13px] @min-[44rem]:px-2 @min-[62rem]:text-xs @min-[68rem]:text-[13px] @min-[76rem]:gap-1.5 @min-[76rem]:px-2.5 @min-[76rem]:tracking-normal"
        />
    );
    // Two to a row on a phone and four on a tablet; from there one row of
    // eight, on the columns the steps and the exceptions share.
    const row =
        'grid-cols-2 gap-1 @min-[44rem]:grid-cols-4 @min-[62rem]:col-span-full @min-[62rem]:grid-cols-subgrid @min-[76rem]:gap-1.5';

    return (
        <ListBoard>
            {sections.length > 0 && (
                <BoardSections
                    data-stays="order-sections"
                    label={sectionsLabel}
                    items={sections}
                />
            )}

            <div className="flex flex-col gap-1 px-4 py-3 @min-[62rem]:grid @min-[62rem]:grid-cols-[repeat(8,minmax(0,auto))] @min-[62rem]:gap-1 @min-[76rem]:gap-1.5">
                <div
                    role="tablist"
                    aria-label={t('orders.admin.tabs.steps')}
                    className={cn('grid', row)}
                >
                    {steps.map(tile)}
                </div>

                <div
                    id="order-exceptions"
                    role="tablist"
                    aria-label={t('orders.admin.tabs.exceptions')}
                    className={cn(
                        exceptionsOpen ? 'grid' : 'hidden @min-[44rem]:grid',
                        // Comes down when pressed, not when the page opens.
                        choice?.open &&
                            'animate-in fade-in-0 slide-in-from-top-2 duration-[240ms] motion-reduce:animate-none',
                        row,
                    )}
                >
                    {exceptions.map(tile)}
                </div>

                <button
                    type="button"
                    aria-label={t('orders.admin.tabs.exceptions')}
                    aria-expanded={exceptionsOpen}
                    aria-controls="order-exceptions"
                    data-test="order-exceptions-toggle"
                    onClick={() =>
                        setChoice({ stage: active, open: !exceptionsOpen })
                    }
                    className="focus-visible:ring-ring text-muted-foreground active:text-foreground -mb-2 flex h-8 w-full items-center justify-center rounded-lg focus-visible:ring-2 focus-visible:outline-none @min-[44rem]:hidden"
                >
                    <ChevronDown
                        aria-hidden="true"
                        className={cn(
                            'size-5 transition-transform duration-[240ms]',
                            exceptionsOpen && 'rotate-180',
                        )}
                    />
                </button>
            </div>
        </ListBoard>
    );
}
