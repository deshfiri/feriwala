import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/**
 * Loading placeholder shaped like the table it stands in for.
 *
 * Matching the real row height and column count keeps the layout from jumping
 * when data arrives — a skeleton that shifts the page on load is worse than no
 * skeleton at all. The height is the same `--table-row-height` token the real
 * rows use, so the two cannot drift apart.
 *
 * Below `md`, where a table is a list of cards, the placeholder is cards too:
 * a heading with a status beside it and a couple of label and value lines.
 */
export default function TableSkeleton({
    rows = 6,
    columns = 5,
    className,
}: {
    rows?: number;
    columns?: number;
    className?: string;
}) {
    const { t } = useTranslation();

    // A card has a line per column after its heading, status and actions;
    // two or three are enough to read as one without promising a length.
    const cardLines = Math.min(Math.max(columns - 3, 1), 3);

    return (
        <div
            className={cn('divide-border divide-y', className)}
            role="status"
            aria-busy="true"
        >
            <span className="sr-only">{t('common.table.loading')}</span>

            <div
                data-slot="table-skeleton-heading"
                className="bg-surface-subtle hidden h-10 items-center gap-6 px-4 md:flex"
            >
                {Array.from({ length: columns }).map((_, column) => (
                    <div
                        key={column}
                        className="bg-muted h-2 flex-1 rounded-full"
                        style={{
                            maxWidth:
                                column === 0
                                    ? '9rem'
                                    : column === columns - 1
                                      ? '5rem'
                                      : undefined,
                        }}
                    />
                ))}
            </div>

            {Array.from({ length: rows }).map((_, row) => (
                <div key={row}>
                    <div
                        data-slot="table-skeleton-card"
                        className="space-y-3 px-4 py-3.5 md:hidden"
                    >
                        <div className="flex items-center justify-between gap-6">
                            <div
                                className="bg-muted h-3 w-2/5 animate-pulse rounded-full"
                                style={{ animationDelay: `${row * 60}ms` }}
                            />
                            <div
                                className="bg-muted h-5 w-16 animate-pulse rounded-md"
                                style={{ animationDelay: `${row * 60}ms` }}
                            />
                        </div>
                        {Array.from({ length: cardLines }).map((_, line) => (
                            <div
                                key={line}
                                className="flex items-center justify-between gap-6"
                            >
                                <div
                                    className="bg-muted h-2.5 w-16 animate-pulse rounded-full"
                                    style={{ animationDelay: `${row * 60}ms` }}
                                />
                                <div
                                    className="bg-muted h-2.5 animate-pulse rounded-full"
                                    style={{
                                        // Varied, so the column reads as text.
                                        width: `${[30, 22, 26][line]}%`,
                                        animationDelay: `${row * 60}ms`,
                                    }}
                                />
                            </div>
                        ))}
                    </div>

                    <div className="hidden h-(--table-row-height) items-center gap-6 px-4 md:flex">
                        {Array.from({ length: columns }).map((_, column) => (
                            <div
                                key={column}
                                className="bg-muted h-2.5 flex-1 animate-pulse rounded-full"
                                style={{
                                    // Vary the widths so the block reads as text
                                    // rather than a bar chart.
                                    maxWidth:
                                        column === 0
                                            ? '9rem'
                                            : column === columns - 1
                                              ? '5rem'
                                              : undefined,
                                    animationDelay: `${row * 60}ms`,
                                }}
                            />
                        ))}
                    </div>
                </div>
            ))}
        </div>
    );
}
