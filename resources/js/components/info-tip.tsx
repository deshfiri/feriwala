import { useState, type ReactNode } from 'react';
import { Info } from '@/components/icons';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

/**
 * A rule somebody needs once, kept behind a small mark beside the title or the
 * label it is about, so the screen itself stays short (owner, 2026-12-30).
 *
 * It opens on hover, on focus and on a tap: a phone has no hover, and what is
 * in here must not be out of reach on one. The mark's name is the text itself,
 * so a screen reader hears it without opening anything.
 *
 * Not for a warning, an error or what something costs: those stay on the
 * screen. `SectionCard`, `EditCard`, `PageHeader`, `FormField` and `Panel` take
 * the text as `info` and draw this themselves.
 */
export default function InfoTip({
    text,
    className,
}: {
    text: string;
    className?: string;
}) {
    const [open, setOpen] = useState(false);

    return (
        // Its own provider, so a card can be drawn anywhere without one.
        <TooltipProvider>
            <Tooltip open={open} onOpenChange={setOpen}>
                <TooltipTrigger
                    type="button"
                    aria-label={text}
                    data-slot="info-tip"
                    // The library closes it on a press; here a press opens it.
                    onPointerDown={(event) => event.preventDefault()}
                    onClick={(event) => {
                        event.preventDefault();
                        setOpen(true);
                    }}
                    className={cn(
                        // The mark is 16px and adds nothing to its line's height,
                        // so a label with one is level with a label without;
                        // what can be pressed round it is 32px.
                        'text-muted-foreground hover:text-foreground relative -my-0.5 inline-flex size-4 shrink-0 items-center justify-center rounded-full align-middle transition-colors',
                        'after:absolute after:-inset-2',
                        'focus-visible:ring-ring/50 outline-none focus-visible:ring-[3px]',
                        className,
                    )}
                >
                    <Info aria-hidden="true" className="size-4" />
                </TooltipTrigger>
                <TooltipContent className="max-w-72 text-start leading-relaxed font-normal text-pretty">
                    {text}
                </TooltipContent>
            </Tooltip>
        </TooltipProvider>
    );
}

/**
 * A title with its mark right after the last word, however the title wraps.
 * The heading inside is `inline`; the room kept at the end is the mark's, so it
 * never drops to a line of its own on a phone.
 */
export function TitleWithInfo({
    info,
    className,
    children,
}: {
    info?: string;
    className?: string;
    children: ReactNode;
}) {
    if (!info) {
        return children;
    }

    return (
        <div className={cn('min-w-0 pr-6', className)}>
            {children}
            <InfoTip text={info} className="-mr-6 ml-2" />
        </div>
    );
}
