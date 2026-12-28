import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { RowsFailed } from '@/components/content-library/collection-parts';
import FetchedSection from '@/components/skeleton/fetched-section';
import type { Shape } from '@/components/skeleton/section-skeleton';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useTranslation } from '@/hooks/use-translation';
import { askServer, dateLabel } from '@/lib/content-library';
import { statistics } from '@/routes/admin/content-library/products';
import statisticsShape from '@/skeletons/content-statistics.json';
import type { AdminContentProduct } from '@/types/content-library';

type Subject = Pick<AdminContentProduct, 'id' | 'name'>;

/** What a side panel asks for when it opens, and again when told to. */
function useAsked<T>(url: string | null) {
    const [answer, setAnswer] = useState<T | null>(null);
    const [failed, setFailed] = useState(false);
    const turn = useRef(0);

    const ask = async () => {
        if (url === null) {
            return;
        }

        const mine = ++turn.current;
        setFailed(false);

        try {
            const next = await askServer<T>(url);

            if (mine === turn.current) {
                setAnswer(next);
            }
        } catch {
            if (mine === turn.current) {
                setFailed(true);
            }
        }
    };

    useEffect(() => {
        setAnswer(null);
        void ask();
        // Again only for another product.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url]);

    return { answer, failed, ask };
}

function Panel({
    title,
    product,
    onClose,
    children,
}: {
    title: string;
    product: Subject | null;
    onClose: () => void;
    children: ReactNode;
}) {
    return (
        <Sheet
            open={product !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <SheetContent className="w-full gap-0 sm:max-w-xl">
                <SheetHeader className="border-b pr-12">
                    <SheetTitle>{title}</SheetTitle>
                    <SheetDescription className="line-clamp-2">
                        {product?.name}
                    </SheetDescription>
                </SheetHeader>
                <div className="flex-1 overflow-y-auto">{children}</div>
            </SheetContent>
        </Sheet>
    );
}

type Statistics = {
    downloads: number;
    partners: number;
    items: {
        id: string;
        name: string;
        downloads: number;
        viewers: number;
        last_at: string | null;
    }[];
};

/** How a product's content is used by Partners, the most downloaded first. */
export default function DownloadStatistics({
    product,
    onClose,
}: {
    product: Subject | null;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { answer, failed, ask } = useAsked<Statistics>(
        product === null ? null : statistics.url(product.id),
    );

    return (
        <Panel
            title={t('content_library.admin.statistics')}
            product={product}
            onClose={onClose}
        >
            {answer === null && failed ? (
                <RowsFailed onRetry={() => void ask()} />
            ) : (
                <FetchedSection
                    name="content-statistics"
                    shape={statisticsShape as Shape}
                    content={answer}
                >
                    {answer && <Figures {...answer} />}
                </FetchedSection>
            )}
        </Panel>
    );
}

function Figures({ items, ...totals }: Statistics) {
    const { t, locale } = useTranslation();

    return (
        <>
                    <dl className="grid grid-cols-2 border-b text-sm">
                        {(['downloads', 'partners'] as const).map((figure) => (
                            <div key={figure} className="p-4">
                                <dt className="text-muted-foreground text-xs">
                                    {t(`content_library.admin.stat_${figure}`)}
                                </dt>
                                <dd className="text-lg font-semibold tabular-nums">
                                    {totals[figure]}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    {items.length === 0 ? (
                        <p className="text-muted-foreground p-6 text-center text-sm">
                            {t('content_library.admin.no_downloads')}
                        </p>
                    ) : (
                        <table className="w-full text-sm">
                            <thead className="text-muted-foreground text-left text-xs">
                                <tr className="border-b">
                                    <th className="px-4 py-2 font-medium">
                                        {t('content_library.columns.name')}
                                    </th>
                                    <th className="px-2 py-2 text-right font-medium">
                                        {t(
                                            'content_library.admin.stat_downloads',
                                        )}
                                    </th>
                                    <th className="px-2 py-2 text-right font-medium">
                                        {t(
                                            'content_library.admin.stat_viewers',
                                        )}
                                    </th>
                                    <th className="px-4 py-2 text-right font-medium max-sm:hidden">
                                        {t('content_library.admin.stat_last')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y tabular-nums">
                                {items.map((item) => (
                                    <tr key={item.id}>
                                        <td className="px-4 py-2">
                                            {item.name}
                                        </td>
                                        <td className="px-2 py-2 text-right">
                                            {item.downloads}
                                        </td>
                                        <td className="px-2 py-2 text-right">
                                            {item.viewers}
                                        </td>
                                        <td className="text-muted-foreground px-4 py-2 text-right max-sm:hidden">
                                            {item.last_at &&
                                                dateLabel(item.last_at, locale)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
        </>
    );
}
