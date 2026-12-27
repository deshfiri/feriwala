import { Link } from '@inertiajs/react';
import { useCallback, useRef } from 'react';
import { useKeepInView } from '@/components/section-tabs';
import { useInitials } from '@/hooks/use-initials';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { SupportTicketRow } from '@/types/support';

/** A person as their initials in a circle: staff in the brand colour, partners neutral. */
export function PersonAvatar({
    name,
    staff = false,
    size = 'md',
    className,
}: {
    name: string;
    staff?: boolean;
    size?: 'sm' | 'md' | 'lg';
    className?: string;
}) {
    const initials = useInitials();

    return (
        <span
            aria-hidden
            className={cn(
                'inline-flex shrink-0 items-center justify-center rounded-full font-semibold',
                size === 'sm' && 'size-6 text-[10px]',
                size === 'md' && 'size-8 text-xs',
                size === 'lg' && 'size-11 text-sm',
                staff
                    ? 'bg-brand-subtle text-brand'
                    : 'bg-neutral-status-subtle text-foreground',
                className,
            )}
        >
            {initials(name) || '?'}
        </span>
    );
}

/** "5 minutes ago", "yesterday", in the reader's language. */
export function useAgo() {
    const { locale } = useTranslation();

    return useCallback(
        (iso: string) => {
            const minutes = Math.round(
                (new Date(iso).getTime() - Date.now()) / 60_000,
            );
            const format = new Intl.RelativeTimeFormat(locale, {
                numeric: 'auto',
            });

            if (Math.abs(minutes) < 60) {
                return format.format(minutes, 'minute');
            }

            if (Math.abs(minutes) < 1440) {
                return format.format(Math.round(minutes / 60), 'hour');
            }

            if (Math.abs(minutes) < 1440 * 30) {
                return format.format(Math.round(minutes / 1440), 'day');
            }

            return new Date(iso).toLocaleDateString(locale, {
                dateStyle: 'medium',
            });
        },
        [locale],
    );
}

export type TicketStatItem = {
    key: string;
    label: string;
    count: number;
    active: boolean;
    /** A link (admin queue) or a click (partner list) that shows these tickets. */
    href?: string;
    onSelect?: () => void;
};

/**
 * The ticket counts at the top of both support lists, as a row of tabs like the
 * orders list's: one per status (and, for staff, their own queues), the count
 * beside each name. They replaced a grid of count cards that pushed the tickets
 * themselves below the fold on a phone (2026-12-17). On a phone the row
 * scrolls sideways, keeping the chosen tab in view.
 */
export function TicketTabs({
    items,
    label,
}: {
    items: TicketStatItem[];
    label: string;
}) {
    const { locale } = useTranslation();
    const list = useRef<HTMLDivElement>(null);

    useKeepInView(list, '[aria-selected="true"]');

    return (
        <div
            ref={list}
            role="tablist"
            aria-label={label}
            className="max-sm:edge-fade-x -mx-4 flex snap-x scroll-px-4 gap-1 overflow-x-auto border-b px-4 max-lg:scrollbar-none sm:mx-0 sm:scroll-px-0 sm:px-0"
            data-test="ticket-tabs"
        >
            {items.map((item) => {
                const className = cn(
                    'focus-visible:ring-ring -mb-px flex shrink-0 snap-start items-center gap-2 border-b-2 px-3 py-2 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                    item.active
                        ? 'border-primary text-foreground font-medium'
                        : 'text-muted-foreground hover:text-foreground border-transparent',
                );
                const inner = (
                    <>
                        {item.label}
                        <span className="bg-muted rounded-full px-1.5 text-xs tabular-nums">
                            {item.count.toLocaleString(locale)}
                        </span>
                    </>
                );

                return item.href ? (
                    <Link
                        key={item.key}
                        href={item.href}
                        preserveScroll
                        role="tab"
                        aria-selected={item.active}
                        className={className}
                        data-test={`ticket-tab-${item.key}`}
                    >
                        {inner}
                    </Link>
                ) : (
                    <button
                        key={item.key}
                        type="button"
                        role="tab"
                        aria-selected={item.active}
                        onClick={item.onSelect}
                        className={className}
                        data-test={`ticket-tab-${item.key}`}
                    >
                        {inner}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * The newest message of a ticket, on one line under its subject, as an inbox
 * shows it: who wrote it, then the start of what they wrote. A partner's list
 * never carries an internal note; staff see theirs marked as one.
 */
export function TicketPreview({
    row,
    viewer,
}: {
    row: SupportTicketRow;
    viewer: 'partner' | 'vendor' | 'staff';
}) {
    const { t } = useTranslation();

    if (row.preview === null || row.preview === undefined) {
        return null;
    }

    // "You" only for a partner's own words: a staff list holds the whole team's.
    const who = row.preview_internal
        ? t('support.preview.note')
        : row.preview_from === 'partner' || row.preview_from === 'vendor'
          ? viewer !== 'staff'
              ? t('support.preview.you')
              : row.preview_from === 'vendor'
                ? t('support.preview.vendor')
                : t('support.preview.partner')
          : t('support.preview.banij');

    return (
        <p
            className="text-muted-foreground line-clamp-1 text-sm break-all"
            data-test="ticket-preview"
        >
            <span
                className={cn(
                    'font-medium',
                    row.preview_internal
                        ? 'text-warning'
                        : 'text-foreground/80',
                )}
            >
                {who}:
            </span>{' '}
            {row.preview === '' ? t('support.preview.files') : row.preview}
        </p>
    );
}
