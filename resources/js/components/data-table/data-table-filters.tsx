import { useState, type ReactNode } from 'react';
import { SlidersHorizontal } from '@/components/icons';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * A screen's own filter controls, one under another and each the full width
 * of the sheet at a thumb's height.
 *
 * They arrive as whatever the screen passes — Radix and native selects, date
 * fields, toggle buttons, sometimes inside a wrapping row of their own — so
 * this restyles them by what they are rather than asking forty screens for a
 * second, phone-shaped copy. The heights carry `!` because `app.css` holds
 * every small control at the 36px a toolbar row is built on; stacked in a
 * sheet they are a form, at the 40px a thumb wants. (Their text is already
 * 16px below `md`, from `app.css`.)
 */
const STACKED_CONTROLS = cn(
    'flex flex-col gap-3 *:w-full',
    // A screen's own row of filters becomes a column of them; a tick box and
    // its words stay side by side.
    '[&>.flex:not(label)]:flex-col [&>.flex:not(label)]:items-stretch [&>.flex:not(label)]:gap-3 [&>.flex:not(label)>*]:w-full',
    '[&_div:has(>select)]:w-full [&_select]:h-10! [&_select]:w-full',
    '[&_[data-slot=select-trigger]]:h-10! [&_[data-slot=select-trigger]]:w-full',
    '[&_[data-slot=button]]:h-10! [&_[data-slot=button]]:w-full',
    '[&_input:not([type=checkbox],[type=radio])]:h-10! [&_input:not([type=checkbox],[type=radio])]:w-full',
);

/**
 * The toolbar's filters on a phone: one button that opens them in a sheet
 * from the bottom edge, in place of a stack of full-width selects that pushes
 * the list itself off the first screen.
 *
 * The controls are the very ones the toolbar shows inline from `md` up, and
 * are mounted only while the sheet is open, so a control is never on the page
 * twice. Each still applies the moment it changes; the list behind the sheet
 * reloads, and the line at the foot of the sheet says what the filters now
 * match.
 */
export default function DataTableFilters({
    filters,
    activeCount = 0,
    iconOnly = false,
    summary,
}: {
    filters: ReactNode;
    /** Filters in force, counted by the screen; shown on the button. */
    activeCount?: number;
    /** The icon alone, its word for a screen reader only. */
    iconOnly?: boolean;
    /** What the list now holds, e.g. "Showing 1–25 of 132". */
    summary?: string;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const label = t('common.actions.filter');

    return (
        <Sheet open={open} onOpenChange={setOpen}>
            <SheetTrigger asChild>
                <Button
                    type="button"
                    variant={activeCount > 0 ? 'secondary' : 'outline'}
                    size="sm"
                    className="h-10! shrink-0 md:hidden"
                >
                    <SlidersHorizontal className="size-4" aria-hidden="true" />
                    <span className={cn(iconOnly && 'sr-only')}>{label}</span>
                    {activeCount > 0 && (
                        <>
                            {/* Read as "Filter 2", not "Filter2". */}{' '}
                            <span className="bg-brand text-brand-foreground text-2xs inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 font-semibold tabular-nums">
                                {activeCount}
                            </span>
                        </>
                    )}
                </Button>
            </SheetTrigger>

            <SheetContent
                side="bottom"
                aria-describedby={undefined}
                // Focus goes to the sheet, not into its first field: on a
                // phone that would open the keyboard or a picker unasked.
                onOpenAutoFocus={(event) => {
                    event.preventDefault();

                    if (event.target instanceof HTMLElement) {
                        event.target.focus();
                    }
                }}
                className="gap-0 outline-none"
            >
                <SheetHeader className="border-b px-4 py-3 pr-12">
                    <SheetTitle className="text-base font-semibold">
                        {label}
                    </SheetTitle>
                </SheetHeader>

                <div
                    className={cn(
                        'min-h-0 flex-1 overflow-y-auto overscroll-contain p-4',
                        STACKED_CONTROLS,
                    )}
                >
                    {filters}
                </div>

                {summary && (
                    <p
                        className="text-muted-foreground border-t px-4 py-3 text-center text-xs tabular-nums"
                        aria-live="polite"
                    >
                        {summary}
                    </p>
                )}
            </SheetContent>
        </Sheet>
    );
}
