import { Link } from '@inertiajs/react';
import {
    Archive,
    CheckCircle2,
    Hourglass,
    Inbox,
    LoaderCircle,
    UserCheck,
    UserX,
    type LucideIcon,
} from 'lucide-react';
import { useCallback, type ReactNode } from 'react';
import StatCard, {
    StatCardGrid,
    type StatCardTone,
} from '@/components/stat-card';
import { useInitials } from '@/hooks/use-initials';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** One icon and colour per ticket status (and the agent's own queues), used on both panels. */
export const TICKET_STATUS_LOOK: Record<
    string,
    { icon: LucideIcon; tone: StatCardTone }
> = {
    open: { icon: Inbox, tone: 'warning' },
    in_progress: { icon: LoaderCircle, tone: 'info' },
    awaiting_reply: { icon: Hourglass, tone: 'brand' },
    resolved: { icon: CheckCircle2, tone: 'success' },
    closed: { icon: Archive, tone: 'neutral' },
    unassigned: { icon: UserX, tone: 'danger' },
    mine: { icon: UserCheck, tone: 'brand' },
};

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
 * The ticket counts at the top of both support lists: one card per status with
 * its icon. The one being shown is outlined, and choosing it again clears it.
 */
export function TicketStatCards({ items }: { items: TicketStatItem[] }) {
    const card = (item: TicketStatItem): ReactNode => {
        const look = TICKET_STATUS_LOOK[item.key];

        return (
            <StatCard
                size="compact"
                label={item.label}
                value={String(item.count)}
                icon={look?.icon}
                tone={look?.tone ?? 'neutral'}
                className={cn(
                    'hover:bg-accent/50 h-full transition-colors',
                    item.active && 'border-brand ring-brand/30 ring-2',
                )}
            />
        );
    };

    return (
        <StatCardGrid
            className={
                items.length > 5
                    ? 'sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-7'
                    : 'sm:grid-cols-3 lg:grid-cols-5'
            }
        >
            {items.map((item) =>
                item.href ? (
                    <Link
                        key={item.key}
                        href={item.href}
                        preserveScroll
                        aria-current={item.active ? 'true' : undefined}
                        className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none"
                    >
                        {card(item)}
                    </Link>
                ) : (
                    <button
                        key={item.key}
                        type="button"
                        onClick={item.onSelect}
                        aria-pressed={item.active}
                        className="focus-visible:ring-ring rounded-xl text-left focus-visible:ring-2 focus-visible:outline-none"
                    >
                        {card(item)}
                    </button>
                ),
            )}
        </StatCardGrid>
    );
}
