import { Link } from '@inertiajs/react';
import { ArrowLeft, ChevronRight } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import BackLink from '@/components/back-link';
import PageHeader from '@/components/page-header';
import { useKeepInView } from '@/components/section-tabs';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { CONTENT_GROUPS, totalOf } from '@/lib/content-library';
import { cn } from '@/lib/utils';
import { ProductPhoto } from '@/pages/catalog/products';
import type { ContentCounts } from '@/types/content-library';

/** What the library's lists and a product's page are made of, for Partners and staff alike. */

/** One product, once: its photo and name, what there is, and the way to its page. */
export function ProductRow({
    href,
    name,
    bpc,
    image,
    detail,
    detailClassName,
    badges,
    figures,
    aside,
    actions,
}: {
    href: ComponentProps<typeof Link>['href'];
    name: string;
    bpc: string;
    image: string | null;
    /** Under the name, after the BPC. */
    detail: string;
    detailClassName?: string;
    badges?: ReactNode;
    /** The middle of the row, where there is room: {@see CountFigures}. */
    figures?: ReactNode;
    aside?: ReactNode;
    /** Beside the row, outside what opens it. */
    actions?: ReactNode;
}) {
    return (
        <li className="hover:bg-muted/40 relative flex min-h-17 items-center gap-3 px-3 py-2.5 transition-colors sm:px-4">
            <span className="bg-muted size-12 shrink-0 overflow-hidden rounded-lg border">
                <ProductPhoto url={image} compact label="" />
            </span>
            <Link
                href={href}
                // The whole row opens it; what else is on the row lies above.
                className="focus-visible:ring-ring min-w-0 flex-1 rounded-md outline-none before:absolute before:inset-0 focus-visible:ring-2"
            >
                <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="line-clamp-2 text-sm leading-5 font-medium">
                        {name}
                    </span>
                    {badges}
                </span>
                <span className="text-muted-foreground block text-xs leading-5">
                    <span className="font-mono max-sm:block">{bpc}</span>
                    {detail !== '' && (
                        <span className={detailClassName}>
                            <span className="max-sm:hidden"> · </span>
                            {detail}
                        </span>
                    )}
                </span>
            </Link>
            {figures}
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
            <ChevronRight
                aria-hidden="true"
                className="text-muted-foreground size-5 shrink-0"
            />
        </li>
    );
}

/** The top of a product's page: the way back, its photo, name and BPC. */
export function ProductHeader({
    back,
    name,
    bpc,
    image,
    meta,
    actions,
}: {
    back: ComponentProps<typeof Link>['href'];
    name: string;
    bpc: string;
    image: string | null;
    meta?: ReactNode;
    actions?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-3">
            <BackLink
                href={back}
                className="text-muted-foreground hover:text-foreground -ml-0.5 inline-flex items-center gap-1.5 rounded-md text-sm font-medium transition-colors"
            >
                <ArrowLeft aria-hidden="true" className="size-4" />
                {t('content_library.title')}
            </BackLink>
            <div className="flex flex-wrap items-start gap-x-4 gap-y-3 sm:flex-nowrap">
                <span className="bg-muted size-14 shrink-0 overflow-hidden rounded-xl border max-sm:size-12">
                    <ProductPhoto url={image} compact label="" />
                </span>
                <div className="min-w-0 flex-1 space-y-1">
                    <PageHeader title={name} meta={meta} />
                    <p className="text-muted-foreground font-mono text-sm">
                        {bpc}
                    </p>
                </div>
                {actions && (
                    <div
                        // A row of its own on a phone, as under any heading.
                        data-slot="page-header-actions"
                        className="flex w-[calc(100%+2rem)] shrink-0 items-center gap-2 max-sm:scrollbar-none max-sm:overflow-x-auto max-sm:py-1 sm:w-auto"
                    >
                        {actions}
                    </div>
                )}
            </div>
        </div>
    );
}

/** The card a list or a product's releases stand in, as every list in Banij does. */
export function LibraryCard({
    children,
    ...rest
}: ComponentProps<'div'> & { 'data-test'?: string }) {
    return (
        <div
            className="bg-card @container overflow-hidden rounded-xl border shadow-xs"
            {...rest}
        >
            {children}
        </div>
    );
}

/** The heading band of a list: what a `DataTable` has over its columns. */
export function ListHead({ children }: { children: ReactNode }) {
    return (
        <div
            aria-hidden="true"
            className="text-muted-foreground bg-surface-subtle text-2xs hidden h-10 items-center gap-3 border-b px-4 font-semibold tracking-wider whitespace-nowrap uppercase md:flex"
        >
            {children}
        </div>
    );
}

/** How many there are of what, in the order of the columns. */
function figuresOf(counts: ContentCounts) {
    const of = (group: keyof ContentCounts) => counts[group] ?? 0;

    return {
        videos: of('videos'),
        posters: of('posters'),
        images: of('images'),
        text: of('ad_copies') + of('descriptions'),
        links: of('links'),
        other: of('documents') + of('other'),
        total: totalOf(counts),
    };
}

/** Documents and the like are rare: they have a column where a list has any. */
export const hasOther = (lists: ContentCounts[]) =>
    lists.some((counts) => figuresOf(counts).other > 0);

/**
 * The middle of a list of products: how much each has, a column for each kind.
 * With `counts` a product's own figures, without them the headings over them.
 * `className` says from what width of the card there is room, and how much.
 */
export function CountFigures({
    counts,
    other,
    className,
}: {
    counts?: ContentCounts;
    /** {@see hasOther} of the whole list. */
    other: boolean;
    className: string;
}) {
    const { t } = useTranslation();
    const figures = figuresOf(counts ?? {});
    const columns = (Object.keys(figures) as (keyof typeof figures)[]).filter(
        (column) => other || column !== 'other',
    );

    return (
        <span
            data-figures={counts === undefined ? 'heads' : 'row'}
            className={cn(
                'hidden shrink-0 auto-cols-fr grid-flow-col gap-2 text-right',
                counts !== undefined &&
                    'text-muted-foreground text-sm tabular-nums',
                className,
            )}
        >
            {columns.map((column) => (
                <span
                    key={column}
                    className={cn(
                        counts !== undefined &&
                            column === 'total' &&
                            'text-foreground font-medium',
                    )}
                >
                    {counts === undefined
                        ? t(`content_library.columns.${column}`)
                        : figures[column]}
                </span>
            ))}
        </span>
    );
}

/** One release: a band with its number and date, and its items under it. */
export function ReleaseCard({
    id,
    name,
    when,
    about,
    badges,
    actions,
    marked = false,
    notes,
    children,
}: {
    id: string;
    name: string;
    when: string;
    /** What is in it, and whatever else is known. */
    about: string;
    badges?: ReactNode;
    actions?: ReactNode;
    /** The one just released, or that a notification pointed at. */
    marked?: boolean;
    notes?: ReactNode;
    children: ReactNode;
}) {
    const card = useRef<HTMLElement>(null);
    const [lit, setLit] = useState(marked);

    // Brought into view when it is not there already, and lit for a moment.
    useEffect(() => {
        if (!marked) {
            return;
        }

        const top = card.current?.getBoundingClientRect().top ?? 0;

        if (top < 0 || top > window.innerHeight - 160) {
            card.current?.scrollIntoView({ block: 'start' });
        }

        const dim = window.setTimeout(() => setLit(false), 3500);

        return () => window.clearTimeout(dim);
    }, [marked]);

    return (
        <section
            ref={card}
            id={`release-${id}`}
            aria-label={name}
            data-test="release"
            className="scroll-mt-24 border-t"
        >
            <header className="bg-surface-subtle relative flex flex-wrap items-center gap-x-4 gap-y-2 px-3 py-3 sm:px-4 [&>*]:relative">
                {marked && (
                    // Its light goes out by its opacity alone, as all of Banij moves.
                    <span
                        aria-hidden="true"
                        className={cn(
                            'bg-brand-subtle absolute! inset-0 transition-opacity',
                            lit ? 'opacity-100' : 'opacity-0',
                        )}
                    />
                )}
                <div className="min-w-0 flex-1 basis-60">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <h2 className="text-base font-semibold">{name}</h2>
                        {badges}
                    </div>
                    <p className="text-muted-foreground text-xs leading-5">
                        {[when, about].filter(Boolean).join(' · ')}
                    </p>
                    {notes}
                </div>
                {actions && (
                    <div className="flex items-center gap-2 max-sm:w-full max-sm:*:h-10 max-sm:*:flex-1">
                        {actions}
                    </div>
                )}
            </header>
            <ul className="divide-y border-t">{children}</ul>
        </section>
    );
}

/** The rows of each release together, in the order they came. */
export function byRelease<TRow extends { release: string }>(
    rows: TRow[],
): [string, TRow[]][] {
    const releases = new Map<string, TRow[]>();

    for (const row of rows) {
        releases.set(row.release, [...(releases.get(row.release) ?? []), row]);
    }

    return [...releases];
}

/**
 * The types this product has, and how many of each: the strip the orders list
 * has over it. One row on a phone, scrolling sideways inside its own ground.
 */
export function GroupTabs({
    counts,
    group,
    onChoose,
}: {
    counts: ContentCounts;
    group: string;
    onChoose: (group: string) => void;
}) {
    const { t, locale } = useTranslation();
    const strip = useRef<HTMLDivElement>(null);
    const there = CONTENT_GROUPS.filter((one) => (counts[one] ?? 0) > 0);

    useKeepInView(strip, `[data-group="${group}"]`);

    return (
        <div className="flex min-w-0 flex-1 basis-60">
            <div
                ref={strip}
                role="group"
                aria-label={t('content_library.filters.type')}
                className="bg-muted inline-flex w-fit max-w-full snap-x scroll-px-1 gap-1 overflow-x-auto rounded-lg p-1 max-lg:scrollbar-none"
            >
                {['', ...there].map((one) => {
                    const chosen = group === one;

                    return (
                        <button
                            key={one}
                            type="button"
                            aria-pressed={chosen}
                            data-group={one}
                            onClick={() => onChoose(one)}
                            className={cn(
                                'focus-visible:ring-ring flex shrink-0 snap-start items-center gap-2 rounded-md px-3 py-1.5 text-sm whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none',
                                chosen
                                    ? 'bg-background text-foreground font-medium shadow-sm'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {t(
                                `content_library.groups.${one === '' ? 'all' : one}`,
                            )}
                            <span className="bg-muted-foreground/10 rounded-full px-1.5 text-xs tabular-nums">
                                {(one === ''
                                    ? totalOf(counts)
                                    : (counts[one as keyof ContentCounts] ?? 0)
                                ).toLocaleString(locale)}
                            </span>
                        </button>
                    );
                })}
            </div>
        </div>
    );
}

export function RowsFailed({ onRetry }: { onRetry: () => void }) {
    const { t } = useTranslation();

    return (
        <div
            role="alert"
            className="flex items-center justify-center gap-3 border-t px-4 py-6 text-sm"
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
