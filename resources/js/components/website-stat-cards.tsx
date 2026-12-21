import type { ReactNode } from 'react';
import { StatCardGrid } from '@/components/stat-card';
import { cn } from '@/lib/utils';

/**
 * The four compact figures at the top of a website's page, partner's and
 * staff's alike: always four in one line on a computer (owner, 2026-12-21).
 *
 * The page has two menus beside it, so what counts is the room left for the
 * row, not the window: as that shrinks the cards tighten — smaller gaps and
 * type, then no icon — so a word like "Maintenance" stays whole. Only a phone
 * has them two by two.
 */
export default function WebsiteStatCards({
    children,
}: {
    children: ReactNode;
}) {
    return (
        <div className="@container">
            <StatCardGrid
                className={cn(
                    'lg:grid-cols-2 @min-[27rem]:grid-cols-4',
                    '@min-[27rem]:@max-[54rem]:gap-3 @min-[27rem]:@max-[33rem]:gap-2',
                    '@min-[27rem]:@max-[54rem]:[&_[data-slot=card]]:px-3 @min-[27rem]:@max-[33rem]:[&_[data-slot=card]]:px-2',
                    '@min-[27rem]:@max-[54rem]:[&_dt>span:first-child]:text-xs',
                    '@min-[27rem]:@max-[44rem]:[&_dt>span:last-child:not(:first-child)]:hidden',
                    '@min-[27rem]:@max-[33rem]:[&_dd>div]:text-[13px] @min-[33rem]:@max-[54rem]:[&_dd>div]:text-base @min-[33rem]:@max-[44rem]:[&_dd>div]:text-sm',
                )}
            >
                {children}
            </StatCardGrid>
        </div>
    );
}
