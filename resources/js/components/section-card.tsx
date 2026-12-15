import type { ReactNode } from 'react';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
} from '@/components/ui/card';
import { cn } from '@/lib/utils';

/**
 * One titled panel on a page (§33.2).
 *
 * Forms and detail screens are grouped into sections rather than run together,
 * so a long page can be scanned by heading instead of read top to bottom. The
 * heading level is a prop because a section is not always second-level — nesting
 * an `h3` under an `h2` is what lets a screen reader user move through the page
 * by structure.
 *
 * `tone="destructive"` is for panels holding an irreversible action. It marks the
 * panel, not the button: someone scrolling past should be able to tell that this
 * is the dangerous end of the page before they read a word of it.
 *
 * On a phone the edges are 16px instead of 20px, and the actions go under the
 * title as soon as the two do not fit side by side, rather than squeezing the
 * title into a narrow column (mobile redesign, 2026-12-15). The content's edge
 * is a custom property, so a caller's `p-0` (a table running to the card's
 * edges) still wins at every width.
 */
export default function SectionCard({
    title,
    description,
    actions,
    leading,
    footer,
    tone = 'default',
    headingLevel: Heading = 'h2',
    contentClassName,
    className,
    children,
}: {
    title?: string;
    description?: string;
    /** Controls belonging to this section, shown beside its title. */
    actions?: ReactNode;
    /** Shown before the title: a logo or an icon. */
    leading?: ReactNode;
    footer?: ReactNode;
    tone?: 'default' | 'destructive';
    headingLevel?: 'h2' | 'h3';
    contentClassName?: string;
    className?: string;
    children: ReactNode;
}) {
    const hasHeader = Boolean(title || description || actions || leading);

    return (
        <Card
            className={cn(
                'gap-0 overflow-hidden py-0',
                tone === 'destructive' && 'border-danger/35',
                className,
            )}
        >
            {hasHeader && (
                <CardHeader
                    className={cn(
                        'flex flex-row flex-wrap items-start justify-between gap-x-4 gap-y-3 border-b px-4 py-3 sm:px-5 sm:py-4',
                        tone === 'destructive' &&
                            'border-b-danger/25 bg-danger-subtle/60',
                    )}
                >
                    {leading && (
                        <div className="flex shrink-0 items-center self-center">
                            {leading}
                        </div>
                    )}
                    {/*
                     * On a phone the title asks for its natural width, so
                     * actions that do not fit beside it wrap onto their own
                     * line; from `sm` it gives way to them, as it always has.
                     */}
                    <div className="min-w-0 flex-1 space-y-1 max-sm:basis-auto">
                        {title && (
                            <Heading
                                className={cn(
                                    'text-base leading-6 font-semibold tracking-tight',
                                    tone === 'destructive' && 'text-danger',
                                )}
                            >
                                {title}
                            </Heading>
                        )}
                        {description && (
                            <CardDescription className="text-pretty">
                                {description}
                            </CardDescription>
                        )}
                    </div>

                    {actions && (
                        <div className="flex shrink-0 flex-wrap items-center gap-2 max-sm:min-w-0 max-sm:shrink">
                            {actions}
                        </div>
                    )}
                </CardHeader>
            )}

            <CardContent
                className={cn(
                    'p-(--section-card-edge) [--section-card-edge:1rem] sm:[--section-card-edge:1.25rem]',
                    contentClassName,
                )}
            >
                {children}
            </CardContent>

            {footer && (
                <CardFooter className="bg-surface-subtle flex flex-wrap justify-end gap-2 border-t px-4 py-3 sm:px-5">
                    {footer}
                </CardFooter>
            )}
        </Card>
    );
}
