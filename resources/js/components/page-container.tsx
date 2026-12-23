import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * The gutters and vertical rhythm every authenticated screen sits in (§33.2).
 *
 * Pages used to hand-roll `space-y-6 p-4`, which meant the gutter was whatever
 * the last person typed — and a screen that disagrees with its neighbour by four
 * pixels is the kind of thing nobody reports and everybody feels. One place sets
 * it now: 16px on a phone, 24px from `sm` up — round the edges and between
 * sections alike, so a phone screen reads in one even rhythm (mobile redesign,
 * 2026-12-15). The foot of the page also clears a phone's home indicator
 * (`--safe-bottom`, zero on a computer), so the last button on a long form is
 * never under it when the page is scrolled to its end.
 *
 * `width` is about reading distance, not taste. A table wants the whole viewport
 * up to a generous cap — past it, a row is too long for the eye to track back;
 * a form does not, because a 1600px-wide input is harder to fill in than a
 * narrow one, not easier.
 */
export default function PageContainer({
    children,
    width = 'full',
    className,
}: {
    children: ReactNode;
    /**
     * `full` for tables and dashboards, `narrow` for forms and detail panels,
     * `form` for every onboarding step, registration to KYC: one column the
     * same width on each step, never stretched across a large screen.
     */
    width?: 'full' | 'narrow' | 'form';
    className?: string;
}) {
    return (
        <div
            data-slot="page-container"
            className={cn(
                'mx-auto w-full flex-1 px-4 pt-4 pb-[calc(1rem+var(--safe-bottom))] sm:px-6 sm:pt-6 sm:pb-[calc(1.5rem+var(--safe-bottom))]',
                'space-y-4 sm:space-y-6',
                width === 'narrow'
                    ? 'max-w-4xl'
                    : width === 'form'
                      ? 'max-w-3xl'
                      : 'max-w-[96rem]',
                className,
            )}
        >
            {children}
        </div>
    );
}
