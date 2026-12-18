import { useRef, type ReactNode } from 'react';
import { useKeepInView } from '@/components/section-tabs';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { cn } from '@/lib/utils';

/**
 * One of a few, in the soft strip the orders lists choose their section with.
 *
 * It is a single row that scrolls sideways, with the chosen one kept in view;
 * with `wraps` it breaks into rows from `sm` up instead, where seeing every
 * choice matters more than keeping to one line. Arrow keys move between them.
 */
export default function Segmented({
    items,
    value,
    onChange,
    label,
    wraps = false,
}: {
    items: { key: string; label: ReactNode }[];
    value: string;
    onChange: (key: string) => void;
    /** What is being chosen, for somebody who cannot see it. */
    label: string;
    wraps?: boolean;
}) {
    const strip = useRef<HTMLDivElement>(null);

    useKeepInView(strip, `[data-segment="${value}"]`);

    return (
        <div
            ref={strip}
            className="bg-muted w-fit max-w-full snap-x scrollbar-none overflow-x-auto rounded-lg"
        >
            <ToggleGroup
                type="single"
                value={value}
                // Pressing the chosen one again leaves it chosen.
                onValueChange={(next) => next && onChange(next)}
                aria-label={label}
                className={cn(
                    'w-max gap-1 p-1',
                    wraps && 'sm:w-auto sm:flex-wrap',
                )}
            >
                {items.map((item) => (
                    <ToggleGroupItem
                        key={item.key}
                        value={item.key}
                        data-segment={item.key}
                        className={cn(
                            'text-muted-foreground h-8 snap-start rounded-md px-3 font-normal whitespace-nowrap first:rounded-md last:rounded-md sm:h-7',
                            'hover:text-foreground hover:bg-transparent',
                            'data-[state=on]:bg-background data-[state=on]:text-foreground data-[state=on]:font-medium data-[state=on]:shadow-sm',
                        )}
                    >
                        {item.label}
                    </ToggleGroupItem>
                ))}
            </ToggleGroup>
        </div>
    );
}
