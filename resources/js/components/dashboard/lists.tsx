import { Link, type InertiaLinkProps } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { RankedRow, RecentRow } from '@/types/business-dashboard';

/** The way from a panel to the page it is a glimpse of. */
export function ViewAll({
    href,
}: {
    href: NonNullable<InertiaLinkProps['href']>;
}) {
    const { t } = useTranslation();

    return (
        <Link
            href={href}
            className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 text-xs font-medium transition-colors max-sm:-m-2.5 max-sm:p-2.5"
        >
            {t('dashboard.kit.recent.view_all')}
            <ArrowRight aria-hidden="true" className="size-3.5" />
        </Link>
    );
}

/**
 * Who, or what, leads: each with its figure, and a bar as long as it is against
 * the first.
 */
export function RankedList({
    rows,
    empty,
}: {
    rows: RankedRow[];
    empty: string;
}) {
    if (rows.length === 0) {
        return <p className="text-muted-foreground text-sm">{empty}</p>;
    }

    return (
        <ol className="space-y-4 text-sm">
            {rows.map((row) => (
                <li key={row.key} className="relative space-y-2">
                    <div className="flex items-baseline justify-between gap-4">
                        <div className="min-w-0">
                            <p className="truncate font-medium max-sm:whitespace-normal">
                                {row.href ? (
                                    <Link
                                        href={row.href}
                                        className="underline-offset-4 after:absolute after:inset-0 hover:underline"
                                    >
                                        {row.name}
                                    </Link>
                                ) : (
                                    row.name
                                )}
                            </p>
                            {row.note && (
                                <p className="text-muted-foreground truncate text-xs">
                                    {row.note}
                                </p>
                            )}
                        </div>
                        <div className="shrink-0 text-end">
                            <p className="tabular font-semibold">{row.value}</p>
                            {row.extra && (
                                <p className="tabular text-muted-foreground text-xs">
                                    {row.extra}
                                </p>
                            )}
                        </div>
                    </div>
                    <div
                        aria-hidden="true"
                        className="bg-muted h-1 overflow-hidden rounded-full"
                    >
                        <div
                            className="bg-brand h-full rounded-full"
                            style={{ width: `${row.bar ?? 0}%` }}
                        />
                    </div>
                </li>
            ))}
        </ol>
    );
}

/** What came in last, newest first, each with where it stands. */
export function RecentList({
    rows,
    empty,
}: {
    rows: RecentRow[];
    empty: string;
}) {
    if (rows.length === 0) {
        return <p className="text-muted-foreground text-sm">{empty}</p>;
    }

    return (
        // Its own width decides, not the screen's: half a tablet is a phone.
        <ul className="@container divide-y text-sm">
            {rows.map((row) => (
                <li
                    key={row.key}
                    className="relative flex items-center justify-between gap-4 py-2.5 first:pt-0 last:pb-0"
                >
                    <div className="min-w-0">
                        <p className="truncate font-medium">
                            {row.href ? (
                                <Link
                                    href={row.href}
                                    className="underline-offset-4 after:absolute after:inset-0 hover:underline"
                                >
                                    {row.title}
                                </Link>
                            ) : (
                                row.title
                            )}
                        </p>
                        <p className="text-muted-foreground truncate text-xs">
                            {row.note}
                        </p>
                    </div>
                    <div className="flex shrink-0 flex-col items-end gap-1 @min-[27rem]:flex-row @min-[27rem]:items-center @min-[27rem]:gap-4">
                        <StatusPill
                            tone={row.tone}
                            label={row.status}
                            className="@max-[27rem]:order-2"
                        />
                        <span className="tabular min-w-24 text-end font-semibold">
                            {row.value}
                        </span>
                    </div>
                </li>
            ))}
        </ul>
    );
}

/** When something happened, as the lists of orders write it. */
export function useWhen(): (iso: string) => string {
    const { locale } = useTranslation();

    return (iso) =>
        new Date(iso).toLocaleString(locale, {
            day: 'numeric',
            month: 'short',
            hour: 'numeric',
            minute: '2-digit',
        });
}
