import type { Link } from '@inertiajs/react';
import type { ComponentProps, ReactNode } from 'react';
import { ArrowLeft } from '@/components/icons';
import BackLink from '@/components/back-link';
import { TitleWithInfo } from '@/components/info-tip';
import { cn } from '@/lib/utils';

/**
 * Title, description, and quick actions for an ERP page (§33.2).
 *
 * The title says what the page is. `description` is only for what the title
 * cannot know: the order's number, the owner, a date (owner, 2026-12-30). A
 * sentence explaining the page is left out, and a rule worth knowing once goes
 * in `info`, behind a mark beside the title ({@see InfoTip}).
 *
 * `meta` sits beside the title and is for what the page *is* — a status, say —
 * while `actions` is for what can be *done*. Keeping the two apart is what stops
 * a status pill from reading as a button in the action row.
 *
 * `back` is the way out to the list a detail screen was opened from. It sits
 * above the title rather than among the actions, where it would compete with
 * the one action the page actually exists for. It returns to that list as it
 * was left, scroll and all ({@see BackLink}).
 *
 * On a phone the actions are one row of their own under the title (mobile
 * redesign, 2026-12-15): the buttons share its width evenly, a single action
 * spanning it, and when more are given than fit, the row scrolls sideways
 * rather than breaking into a ragged stack. That sharing is set in `app.css`
 * against `data-slot="page-header-actions"`, since the buttons are the page's
 * own. Pass the buttons themselves (a fragment), not a wrapper of your own.
 * From `sm` the actions sit at the end of the title row, as before.
 */
export default function PageHeader({
    title,
    description,
    info,
    meta,
    actions,
    back,
    className,
    stays,
}: {
    title: string;
    description?: string;
    /** A rule of this page, shown on hover, focus or tap. */
    info?: string;
    meta?: ReactNode;
    actions?: ReactNode;
    back?: { href: ComponentProps<typeof Link>['href']; label: string };
    className?: string;
    /** A name shared by pages this heading is the same on, so moving between them leaves it be. */
    stays?: string;
}) {
    return (
        <div data-stays={stays} className={cn('space-y-3', className)}>
            {back && (
                <BackLink
                    href={back.href}
                    className="text-muted-foreground hover:text-foreground -ml-0.5 inline-flex items-center gap-1.5 rounded-md text-sm font-medium transition-colors"
                >
                    <ArrowLeft aria-hidden="true" className="size-4" />
                    {back.label}
                </BackLink>
            )}

            <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0 space-y-1.5">
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                        <TitleWithInfo
                            info={info}
                            className="text-xl text-balance sm:text-2xl"
                        >
                            <h1
                                className={cn(
                                    'text-xl font-semibold tracking-tight text-balance break-words sm:text-2xl',
                                    info && 'inline',
                                )}
                            >
                                {title}
                            </h1>
                        </TitleWithInfo>
                        {meta}
                    </div>

                    {description && (
                        <p className="text-muted-foreground max-w-3xl text-sm text-pretty">
                            {description}
                        </p>
                    )}
                </div>

                {actions && (
                    <div
                        data-slot="page-header-actions"
                        className={cn(
                            'flex items-center gap-2',
                            /*
                             * A phone's row scrolls sideways when it has to, with
                             * no scrollbar drawn and room round the buttons for
                             * their focus rings.
                             */
                            '-m-1 scrollbar-none overflow-x-auto p-1',
                            'sm:m-0 sm:-mt-0.5 sm:shrink-0 sm:flex-wrap sm:justify-end sm:overflow-visible sm:p-0',
                        )}
                    >
                        {actions}
                    </div>
                )}
            </div>
        </div>
    );
}
