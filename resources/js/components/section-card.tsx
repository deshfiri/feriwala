import type { ReactNode } from 'react';
import { TitleWithInfo } from '@/components/info-tip';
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
 *
 * `badge` is a short word on where the section stands ("Default", "Off"),
 * beside its title as a page's own pill sits beside its name. With
 * `actionsInline` the actions keep the title's row on a phone too, and a long
 * title takes a second line instead — for a card whose one button always
 * fits ({@see EditCard}).
 *
 * `description` is one short line, and only for what the title cannot say. A
 * rule worth knowing once goes in `info` instead, behind a mark beside the
 * title ({@see InfoTip}), so cards side by side keep one height.
 */
export default function SectionCard({
    title,
    description,
    info,
    badge,
    actions,
    actionsInline = false,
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
    /** A rule of this section, shown on hover, focus or tap. */
    info?: string;
    /** Where the section stands, in a word or two, right after its title. */
    badge?: ReactNode;
    /** Controls belonging to this section, shown beside its title. */
    actions?: ReactNode;
    /** On a phone, keep the actions on the title's row, the title wrapping. */
    actionsInline?: boolean;
    /** Shown before the title: a logo or an icon. */
    leading?: ReactNode;
    footer?: ReactNode;
    tone?: 'default' | 'destructive';
    headingLevel?: 'h2' | 'h3';
    contentClassName?: string;
    className?: string;
    children: ReactNode;
}) {
    const hasHeader = Boolean(
        title || description || info || badge || actions || leading,
    );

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
                        'flex flex-row flex-wrap justify-between gap-x-4 gap-y-3 border-b px-4 py-3 sm:px-5 sm:py-4',
                        description ? 'items-start' : 'items-center',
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
                     * line (unless they are to stay on its row); from `sm` it
                     * gives way to them, as it always has.
                     */}
                    <div
                        className={cn(
                            'min-w-0 flex-1 space-y-1',
                            !actionsInline && 'max-sm:basis-auto',
                        )}
                    >
                        {(title || info || badge) && (
                            <div
                                className={cn(
                                    (info || badge) &&
                                        'flex flex-wrap items-center gap-x-2.5 gap-y-1.5',
                                )}
                            >
                                <TitleWithInfo
                                    info={info}
                                    className="leading-6"
                                >
                                    {title && (
                                        <Heading
                                            className={cn(
                                                'text-base leading-6 font-semibold tracking-tight',
                                                info && 'inline',
                                                tone === 'destructive' &&
                                                    'text-danger',
                                            )}
                                        >
                                            {title}
                                        </Heading>
                                    )}
                                </TitleWithInfo>
                                {badge}
                            </div>
                        )}
                        {description && (
                            <CardDescription className="text-pretty">
                                {description}
                            </CardDescription>
                        )}
                    </div>

                    {/* Never wider than the card: buttons that do not fit side
                        by side on their own line go under each other. */}
                    {actions && (
                        <div className="flex max-w-full shrink-0 flex-wrap items-center gap-2 max-sm:min-w-0 max-sm:shrink">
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
