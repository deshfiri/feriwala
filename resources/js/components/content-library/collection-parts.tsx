import { Link } from '@inertiajs/react';
import { ArrowLeft, ChevronRight } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import BackLink from '@/components/back-link';
import PageHeader from '@/components/page-header';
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
            className="bg-card overflow-hidden rounded-xl border shadow-xs"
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
            className={cn(
                'scroll-mt-24 border-t',
                marked &&
                    'animate-in fade-in-0 slide-in-from-top-3 ease-settle duration-[450ms] motion-reduce:animate-none',
            )}
        >
            <header
                className={cn(
                    'ease-settle flex flex-wrap items-center gap-x-4 gap-y-2 px-3 py-3 transition-colors duration-700 sm:px-4',
                    lit ? 'bg-brand-subtle' : 'bg-surface-subtle',
                )}
            >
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
