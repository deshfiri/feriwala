import { Head, Link, router } from '@inertiajs/react';
import { GraduationCap, Search } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import Traced from '@/components/skeleton/traced';
import NativeSelect from '@/components/forms/native-select';
import VideoCard, {
    VideoGrid,
    VIDEO_GRID,
    VideoThumbnail,
} from '@/components/learning/video-card';
import { timeAgo } from '@/components/learning/format';
import Notice from '@/components/notice';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import { useKeepInView } from '@/components/section-tabs';
import EmptyState from '@/components/states/empty-state';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/hooks/use-translation';
import { useWaitingRows } from '@/hooks/use-waiting-rows';
import { cn } from '@/lib/utils';
import { index as learningIndex } from '@/routes/learning';
import type {
    LearningCategoryOption,
    LearningFilters,
    LearningVideoCard,
} from '@/types/learning';

type Props = {
    videos: LearningVideoCard[];
    pagination: { page: number; last_page: number; total: number };
    error: boolean;
    categories: LearningCategoryOption[];
    featured: LearningVideoCard | null;
    filters: LearningFilters;
    more_url: string;
    /** This Learning Center's own address: the partner's, or the vendor panel's (D112). */
    index_url: string;
};

const LEARNING: LearningFilters['learning'][] = [
    'all',
    'continue',
    'completed',
    'not_started',
];
const SORTS: LearningFilters['sort'][] = ['newest', 'oldest', 'popular'];

/**
 * The Learning Center (decided 2026-12-14): every video Banij published for
 * its Partners, or for its vendors in their own panel (D112), searched,
 * filtered by category and by this person's own progress, sorted, and loaded
 * a page at a time.
 */
export default function LearningCenter({
    videos,
    pagination,
    error,
    categories,
    featured,
    filters,
    more_url,
    index_url,
}: Props) {
    const { t } = useTranslation();
    const [search, setSearch] = useState(filters.search ?? '');
    const results = useRef<HTMLElement>(null);
    const waiting = useWaitingRows(results);
    const [list, setList] = useState(videos);
    const [page, setPage] = useState(pagination.page);
    const [loadingMore, setLoadingMore] = useState(false);
    const [moreFailed, setMoreFailed] = useState(false);
    const first = useRef(true);
    const tabs = useRef<HTMLDivElement>(null);

    // On a phone the filters scroll sideways; the chosen one stays in view.
    useKeepInView(tabs, `[data-filter="${filters.learning}"]`);

    // A new first page from the server replaces what was loaded.
    useEffect(() => {
        setList(videos);
        setPage(pagination.page);
    }, [videos, pagination.page]);

    const apply = (next: Partial<LearningFilters>) => {
        const query = { ...filters, search: search || null, ...next };

        router.get(
            index_url,
            Object.fromEntries(
                Object.entries(query).filter(
                    ([, value]) =>
                        value !== null &&
                        value !== '' &&
                        value !== 'all' &&
                        value !== 'newest',
                ),
            ),
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['videos', 'pagination', 'error', 'featured', 'filters'],
            },
        );
    };

    // Searching waits for a pause in typing.
    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        const timer = window.setTimeout(
            () => apply({ search: search.trim() || null }),
            300,
        );

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const loadMore = async () => {
        setLoadingMore(true);
        setMoreFailed(false);

        try {
            const query = new URLSearchParams();
            Object.entries({ ...filters, page: String(page + 1) }).forEach(
                ([key, value]) => {
                    if (value) {
                        query.set(key, String(value));
                    }
                },
            );
            const response = await fetch(`${more_url}?${query.toString()}`, {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const answer = (await response.json()) as {
                data: LearningVideoCard[];
                page: number;
            };
            setList((current) => [
                ...current,
                ...answer.data.filter(
                    (video) => !current.some((seen) => seen.id === video.id),
                ),
            ]);
            setPage(answer.page);
        } catch {
            setMoreFailed(true);
        } finally {
            setLoadingMore(false);
        }
    };

    const filtered =
        filters.search !== null ||
        filters.category !== null ||
        filters.learning !== 'all';

    return (
        <>
            <Head title={t('learning.title')} />

            <PageContainer>
                <PageHeader
                    title={t('learning.title')}
                    description={t('learning.description')}
                />

                {featured && <FeaturedVideo video={featured} />}

                <div className="space-y-3">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center">
                        <div className="relative min-w-0 flex-1">
                            <Search
                                className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                                aria-hidden="true"
                            />
                            <Input
                                type="search"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder={t('learning.search')}
                                aria-label={t('learning.search')}
                                className="pl-9"
                            />
                        </div>
                        <div className="grid grid-cols-2 gap-3 sm:flex">
                            <NativeSelect
                                aria-label={t('learning.category_all')}
                                value={filters.category ?? ''}
                                onChange={(event) =>
                                    apply({
                                        category: event.target.value || null,
                                    })
                                }
                                className="sm:w-56"
                            >
                                <option value="">
                                    {t('learning.category_all')}
                                </option>
                                {categories.map((category) => (
                                    <option
                                        key={category.id}
                                        value={category.id}
                                    >
                                        {category.name} ({category.videos})
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                aria-label={t('learning.sort.label')}
                                value={filters.sort}
                                onChange={(event) =>
                                    apply({
                                        sort: event.target
                                            .value as LearningFilters['sort'],
                                    })
                                }
                                className="sm:w-44"
                            >
                                {SORTS.map((sort) => (
                                    <option key={sort} value={sort}>
                                        {t(`learning.sort.${sort}`)}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                    </div>

                    <div
                        ref={tabs}
                        role="tablist"
                        aria-label={t('learning.filter.label')}
                        // On a phone the bar runs on to the screen's edge, so an
                        // option past it shows that the row scrolls.
                        className="bg-muted inline-flex max-w-full snap-x scroll-px-1 scrollbar-none overflow-x-auto rounded-lg p-1 max-sm:-mr-4 max-sm:max-w-[calc(100%+1rem)] max-sm:rounded-r-none max-sm:pr-4"
                    >
                        {LEARNING.map((learning) => (
                            <button
                                key={learning}
                                type="button"
                                role="tab"
                                data-filter={learning}
                                aria-selected={filters.learning === learning}
                                onClick={() => apply({ learning })}
                                className={cn(
                                    'shrink-0 snap-start rounded-md px-3 py-1.5 text-sm font-medium whitespace-nowrap transition-colors',
                                    filters.learning === learning
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {t(`learning.filter.${learning}`)}
                            </button>
                        ))}
                    </div>
                </div>

                {error ? (
                    <Notice
                        tone="danger"
                        action={
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => router.reload()}
                            >
                                {t('learning.retry')}
                            </Button>
                        }
                    >
                        {t('learning.error')}
                    </Notice>
                ) : list.length === 0 ? (
                    <EmptyState
                        icon={GraduationCap}
                        title={
                            filtered
                                ? t('learning.empty.filtered_title')
                                : t('learning.empty.title')
                        }
                        description={
                            filtered
                                ? t('learning.empty.filtered_description')
                                : t('learning.empty.description')
                        }
                        action={
                            filtered ? (
                                <Button variant="outline" asChild>
                                    <Link href={index_url}>
                                        {t('learning.empty.clear')}
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <section
                        ref={results}
                        aria-busy={waiting !== null || undefined}
                        aria-label={t('learning.count', {
                            count: pagination.total,
                        })}
                        className="space-y-4"
                    >
                        {waiting?.tiles ? (
                            <Traced
                                trace={waiting.tiles}
                                className={VIDEO_GRID}
                            />
                        ) : (
                            <VideoGrid>
                                {list.map((video, position) => (
                                    <VideoCard
                                        key={video.id}
                                        video={video}
                                        eager={position < 4}
                                    />
                                ))}
                            </VideoGrid>
                        )}

                        {moreFailed && (
                            <Notice tone="warning" inset>
                                {t('learning.error')}
                            </Notice>
                        )}

                        {page < pagination.last_page && (
                            <div className="flex justify-center">
                                <Button
                                    variant="outline"
                                    onClick={() => void loadMore()}
                                    disabled={loadingMore}
                                >
                                    {loadingMore
                                        ? t('learning.loading')
                                        : t('learning.load_more')}
                                </Button>
                            </div>
                        )}
                    </section>
                )}
            </PageContainer>
        </>
    );
}

/** The video staff featured, large, at the top. */
function FeaturedVideo({ video }: { video: LearningVideoCard }) {
    const { t, locale } = useTranslation();

    return (
        <Link
            href={video.url}
            className="group bg-card focus-visible:ring-ring/50 grid gap-4 rounded-2xl border p-3 shadow-xs transition-shadow hover:shadow-md focus-visible:ring-3 focus-visible:outline-none md:grid-cols-2 md:p-4"
        >
            <VideoThumbnail video={video} eager />
            <div className="flex flex-col justify-center gap-2 md:p-2">
                <span className="text-primary text-xs font-semibold tracking-wide uppercase">
                    {t('learning.featured')}
                </span>
                <h2 className="text-xl leading-snug font-semibold md:text-2xl">
                    {video.title}
                </h2>
                <p className="text-muted-foreground text-sm">
                    {video.category.name}
                    {video.published_at
                        ? ` · ${timeAgo(video.published_at, locale)}`
                        : ''}
                </p>
            </div>
        </Link>
    );
}

LearningCenter.layout = {
    breadcrumbs: [{ title: 'nav.learning_center', href: learningIndex() }],
};
