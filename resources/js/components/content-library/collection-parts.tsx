import { ChevronDown } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { CONTENT_GROUPS, totalOf } from '@/lib/content-library';
import { cn } from '@/lib/utils';
import { ProductPhoto } from '@/pages/catalog/products';
import type { ContentCounts } from '@/types/content-library';

/** What an opened product's content is made of, for Partners and staff alike. */

/** One product, once: its photo and name, what there is, and what opens it. */
export function ProductRow({
    name,
    bpc,
    image,
    open,
    onToggle,
    detail,
    detailClassName,
    badges,
    aside,
    actions,
    children,
}: {
    name: string;
    bpc: string;
    image: string | null;
    open: boolean;
    onToggle: () => void;
    /** Under the name, after the BPC. */
    detail: string;
    detailClassName?: string;
    badges?: ReactNode;
    aside?: ReactNode;
    /** Beside the row, outside what opens it. */
    actions?: ReactNode;
    children: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <li>
            <div
                className={cn(
                    'hover:bg-muted/40 relative flex min-h-17 items-center gap-3 px-3 py-2.5 transition-colors sm:px-4',
                    open && 'bg-muted/40',
                )}
            >
                <span className="bg-muted size-12 shrink-0 overflow-hidden rounded-lg border">
                    <ProductPhoto url={image} compact label="" />
                </span>
                <button
                    type="button"
                    aria-expanded={open}
                    aria-label={t(
                        open
                            ? 'content_library.collapse'
                            : 'content_library.expand',
                        { name },
                    )}
                    onClick={onToggle}
                    // The whole row opens it; what else is on the row lies above.
                    className="focus-visible:ring-ring min-w-0 flex-1 rounded-md text-left outline-none before:absolute before:inset-0 focus-visible:ring-2"
                >
                    <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span className="line-clamp-2 text-sm leading-5 font-medium">
                            {name}
                        </span>
                        {badges}
                    </span>
                    <span className="text-muted-foreground block text-xs leading-5">
                        <span className="font-mono">{bpc}</span>
                        {detail !== '' && (
                            <span className={detailClassName}>
                                {' · '}
                                {detail}
                            </span>
                        )}
                    </span>
                </button>
                {aside && (
                    <span className="text-muted-foreground shrink-0 text-xs max-sm:hidden">
                        {aside}
                    </span>
                )}
                {actions && (
                    <span className="relative flex shrink-0 items-center gap-1">
                        {actions}
                    </span>
                )}
                <ChevronDown
                    aria-hidden="true"
                    className={cn(
                        'text-muted-foreground size-5 shrink-0 transition-transform duration-300',
                        open && 'rotate-180',
                    )}
                />
            </div>
            {open && (
                <div className="animate-in fade-in-0 slide-in-from-top-1 bg-background border-t duration-300">
                    {children}
                </div>
            )}
        </li>
    );
}

/** The types this product has, and how many of each. */
export function GroupTabs({
    counts,
    group,
    onChoose,
}: {
    counts: ContentCounts;
    group: string;
    onChoose: (group: string) => void;
}) {
    const { t } = useTranslation();
    const there = CONTENT_GROUPS.filter((one) => (counts[one] ?? 0) > 0);

    return (
        <div className="flex min-w-0 flex-1 basis-60 scrollbar-none gap-1 overflow-x-auto p-0.5">
            {['', ...there].map((one) => (
                <button
                    key={one}
                    type="button"
                    aria-pressed={group === one}
                    onClick={() => onChoose(one)}
                    className={cn(
                        'focus-visible:ring-ring h-8 shrink-0 rounded-md px-2.5 text-xs font-medium whitespace-nowrap outline-none focus-visible:ring-2',
                        group === one
                            ? 'bg-secondary text-secondary-foreground'
                            : 'text-muted-foreground hover:bg-muted',
                    )}
                >
                    {t(`content_library.groups.${one === '' ? 'all' : one}`)} (
                    {one === ''
                        ? totalOf(counts)
                        : counts[one as keyof ContentCounts]}
                    )
                </button>
            ))}
        </div>
    );
}

export function RowsLoading() {
    const { t } = useTranslation();

    return (
        <div className="divide-y" role="status">
            <span className="sr-only">{t('common.states.loading')}</span>
            {[0, 1, 2].map((row) => (
                <div key={row} className="flex h-14 items-center gap-3 px-4">
                    <Skeleton className="size-10" />
                    <Skeleton className="h-3.5 w-40" />
                    <Skeleton className="ml-auto h-3.5 w-24" />
                </div>
            ))}
        </div>
    );
}

export function RowsFailed({ onRetry }: { onRetry: () => void }) {
    const { t } = useTranslation();

    return (
        <div
            role="alert"
            className="flex items-center justify-center gap-3 px-4 py-6 text-sm"
        >
            {t('content_library.load_failed')}
            <Button size="sm" variant="outline" onClick={onRetry}>
                {t('content_library.try_again')}
            </Button>
        </div>
    );
}

export function LoadMore({
    busy,
    onClick,
}: {
    busy: boolean;
    onClick: () => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex justify-center border-t p-2">
            <Button variant="ghost" size="sm" disabled={busy} onClick={onClick}>
                {busy && <Spinner />}
                {t('content_library.load_more')}
            </Button>
        </div>
    );
}
