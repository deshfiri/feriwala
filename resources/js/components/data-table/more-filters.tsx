import { useId, useState, type ReactNode } from 'react';
import { SlidersHorizontal } from '@/components/icons';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import UnderFilters from './under-filters';
import { useCardMode } from './use-card-mode';

/**
 * The filters a list needs less often, such as its dates, behind one button,
 * so its search and its menus have a line to themselves. They open under it,
 * and are open from the start when one of them is on. A phone's filter sheet
 * has room for all of them, so there they simply follow the others.
 */
export default function MoreFilters({
    active,
    children,
}: {
    /** How many of these are in force; the button says it. */
    active: number;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const cards = useCardMode();
    const panel = useId();
    const [open, setOpen] = useState(active > 0);

    if (cards === true) {
        return children;
    }

    return (
        <>
            <Button
                type="button"
                size="sm"
                variant={open ? 'secondary' : 'outline'}
                className="shrink-0"
                aria-expanded={open}
                aria-controls={panel}
                data-test="more-filters"
                onClick={() => setOpen((shown) => !shown)}
            >
                <SlidersHorizontal className="size-4" aria-hidden="true" />
                {t('common.table.more_filters')}
                {active > 0 && (
                    <span className="bg-background rounded-full px-1.5 text-xs tabular-nums">
                        {t('common.table.filters_active', { count: active })}
                    </span>
                )}
            </Button>
            {open && (
                <UnderFilters>
                    <div
                        id={panel}
                        className="flex w-full flex-wrap items-center gap-2"
                    >
                        {children}
                    </div>
                </UnderFilters>
            )}
        </>
    );
}
