import { Fragment } from 'react';
import BackLink from '@/components/back-link';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

/**
 * Where you are, in the top bar: the way up in a quiet ink that darkens under
 * the pointer, and the page itself in the page's own ink. Always one line
 * (polish, 2026-12-15): the page is named whole, up to a long name's
 * ellipsis, and the steps above it show only as the room allows — the one
 * just above from about 240px, the rest from about 450px — rather than every
 * name being cut short. The room is the space the bar gives the trail (a
 * container query), so it holds whatever the screen and the rail's width.
 *
 * `item.title` is a translation key (e.g. `nav.wallet`), not literal text —
 * every page sets its own `Component.layout = { breadcrumbs: [...] }` as a
 * plain static object merged in as props, outside any component render, so
 * it has no hook to translate with at the point it is written. Translating
 * here instead, once, is what lets that stay a plain object: `t()` passes a
 * title through unchanged if it is not a recognised key, so a page that
 * genuinely needs a runtime value (an order reference, a product name) as
 * its last crumb is unaffected.
 *
 * A step up is a way back, so it returns to that page as it was left
 * ({@see BackLink}).
 */
export function Breadcrumbs({
    breadcrumbs,
}: {
    breadcrumbs: BreadcrumbItemType[];
}) {
    const { t } = useTranslation();

    return (
        <>
            {breadcrumbs.length > 0 && (
                <Breadcrumb className="min-w-0">
                    <BreadcrumbList className="flex-nowrap">
                        {breadcrumbs.map((item, index) => {
                            const stepsUp = breadcrumbs.length - 1 - index;
                            const isLast = stepsUp === 0;
                            const title = t(item.title);
                            // A step above the page, with the chevron after it.
                            const room = cn(
                                stepsUp === 1 && 'hidden @[15rem]:flex',
                                stepsUp > 1 && 'hidden @[28rem]:flex',
                            );

                            return (
                                <Fragment key={index}>
                                    <BreadcrumbItem
                                        className={cn('min-w-0', room)}
                                    >
                                        {isLast ? (
                                            /*
                                             * The page itself is text marked
                                             * as the current page, not a
                                             * disabled link (`ui` calls it
                                             * one), so a screen reader is not
                                             * offered a link that goes
                                             * nowhere beside the rail's own.
                                             */
                                            <BreadcrumbPage
                                                role={undefined}
                                                aria-disabled={undefined}
                                                className="text-foreground max-w-[28ch] truncate font-medium"
                                            >
                                                {title}
                                            </BreadcrumbPage>
                                        ) : (
                                            <BreadcrumbLink
                                                asChild
                                                className="text-muted-foreground hover:text-foreground max-w-[20ch] truncate"
                                            >
                                                <BackLink href={item.href}>
                                                    {title}
                                                </BackLink>
                                            </BreadcrumbLink>
                                        )}
                                    </BreadcrumbItem>
                                    {!isLast && (
                                        <BreadcrumbSeparator
                                            className={cn(
                                                'flex shrink-0 items-center',
                                                room,
                                            )}
                                        />
                                    )}
                                </Fragment>
                            );
                        })}
                    </BreadcrumbList>
                </Breadcrumb>
            )}
        </>
    );
}
