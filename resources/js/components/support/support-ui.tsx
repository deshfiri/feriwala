import { useCallback } from 'react';
import ListBoard, { BoardTiles } from '@/components/list-board';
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
 * The ticket counts at the top of both support lists' own card, on the board every list
 * has: a thin tile per status (and, for staff, their own queues).
 */
export function TicketTabs({
    items,
    label,
}: {
    items: TicketStatItem[];
    label: string;
}) {
    return (
        <ListBoard>
            <BoardTiles
                label={label}
                items={items.map((item) => ({
                    ...item,
                    test: `ticket-tab-${item.key}`,
                }))}
                data-test="ticket-tabs"
            />
        </ListBoard>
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
