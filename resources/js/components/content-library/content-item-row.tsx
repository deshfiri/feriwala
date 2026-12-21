import type { ReactNode } from 'react';
import ContentThumb from '@/components/content-library/content-thumb';
import { Checkbox } from '@/components/ui/checkbox';
import { useTranslation } from '@/hooks/use-translation';
import { dateLabel, formatBytes } from '@/lib/content-library';
import type { ContentRow } from '@/types/content-library';

/**
 * One item of a release, the same line for staff and Partners: what it
 * is, its format, size and date in the same columns, and at the end whatever
 * this side does with it. Pressing the picture or the name opens it.
 */
export function ContentItemRow({
    row,
    selected,
    selectable = true,
    onSelect,
    onPreview,
    badge,
    note,
    status,
    children,
}: {
    row: ContentRow;
    selected: boolean;
    /** False for what cannot be part of a selection: a link in a download. */
    selectable?: boolean;
    /** Absent where nothing is done to several at once. */
    onSelect?: () => void;
    onPreview: () => void;
    /** Beside the name. */
    badge?: ReactNode;
    /** Under the name, in place of its title or first words. */
    note?: ReactNode;
    /** Where it stands when its release stands elsewhere, for a phone's one line. */
    status?: string;
    /** What is done with it, at the end of the line. */
    children: ReactNode;
}) {
    const { t, locale } = useTranslation();
    const size = row.size === null ? null : formatBytes(row.size);
    const date =
        row.published_at === null ? null : dateLabel(row.published_at, locale);
    const under = note || (row.excerpt ?? row.label);

    return (
        <li className="hover:bg-muted/30 flex flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2 transition-colors sm:min-h-14 sm:flex-nowrap sm:px-4">
            {onSelect && (
                <Checkbox
                    checked={selected}
                    disabled={!selectable}
                    onCheckedChange={onSelect}
                    aria-label={t('content_library.select', {
                        name: row.name,
                    })}
                />
            )}
            <button
                type="button"
                onClick={onPreview}
                aria-label={`${t('content_library.actions.preview')}: ${row.name}`}
                className="focus-visible:ring-ring group flex min-w-0 flex-1 items-center gap-3 rounded-md text-left outline-none focus-visible:ring-2"
            >
                <ContentThumb
                    kind={
                        row.kind === 'link' && row.group === 'videos'
                            ? 'video'
                            : row.kind
                    }
                    src={row.thumbnail}
                />
                <span className="min-w-0 flex-1">
                    <span className="flex items-center gap-2 text-sm font-medium">
                        <span className="truncate underline-offset-4 group-hover:underline">
                            {row.name}
                        </span>
                        {badge}
                    </span>
                    {under && (
                        <span className="text-muted-foreground block truncate text-xs">
                            {under}
                        </span>
                    )}
                    <span className="text-muted-foreground block text-xs sm:hidden">
                        {[status, row.format, size, date]
                            .filter(Boolean)
                            .join(' · ')}
                    </span>
                </span>
            </button>
            <span className="w-14 shrink-0 max-sm:hidden">
                {row.format && (
                    <span className="text-muted-foreground bg-muted rounded px-1.5 py-0.5 text-xs font-medium">
                        {row.format}
                    </span>
                )}
            </span>
            <span className="text-muted-foreground w-18 shrink-0 text-right text-xs tabular-nums max-sm:hidden">
                {size}
            </span>
            <span className="text-muted-foreground w-24 shrink-0 text-right text-xs max-md:hidden">
                {date}
            </span>
            {children}
        </li>
    );
}

/**
 * The line over the items: select all, in one column with the boxes under it,
 * then the types, or what can be done to those chosen.
 */
export function ContentItemsBar({
    count,
    all,
    onAll,
    onClear,
    tabs,
    actions,
    aside,
}: {
    /** How many are chosen. */
    count: number;
    all: boolean;
    /** Absent where nothing is done to several at once. */
    onAll?: () => void;
    onClear: ReactNode;
    tabs: ReactNode;
    actions: ReactNode;
    aside?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex min-h-13 flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2 sm:px-4">
            {onAll && (
                <Checkbox
                    checked={all ? true : count > 0 && 'indeterminate'}
                    onCheckedChange={onAll}
                    aria-label={t('content_library.select_all')}
                />
            )}
            {count > 0 ? (
                <div className="flex min-w-0 flex-1 flex-wrap items-center gap-2 text-sm">
                    <span className="pr-1 font-medium">
                        {t('content_library.selected', { count })}
                    </span>
                    {actions}
                    {onClear}
                </div>
            ) : (
                <>
                    {tabs}
                    {aside}
                </>
            )}
        </div>
    );
}
