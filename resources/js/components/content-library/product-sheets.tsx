import { Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { STATUS_TONES } from '@/components/content-library/admin-collection';
import {
    RowsFailed,
    RowsLoading,
} from '@/components/content-library/collection-parts';
import StatusPill from '@/components/status-pill';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { askServer, dateLabel, Refused } from '@/lib/content-library';
import {
    releases as releasesOf,
    statistics,
} from '@/routes/admin/content-library/products';
import {
    destroy,
    edit,
    publish,
    unpublish,
} from '@/routes/admin/content-library/releases';
import type {
    AdminContentProduct,
    ContentAbilities,
    ContentReleaseRow,
} from '@/types/content-library';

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
    product: AdminContentProduct | null;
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

/** Every release of a product: what was in it, who put it out, and what can still be done. */
export function ReleaseHistory({
    product,
    can,
    onClose,
    onChanged,
}: {
    product: AdminContentProduct | null;
    can: ContentAbilities;
    onClose: () => void;
    onChanged: () => void;
}) {
    const { t, locale } = useTranslation();
    const confirm = useConfirm();
    const { answer, failed, ask } = useAsked<{ data: ContentReleaseRow[] }>(
        product === null ? null : releasesOf.url(product.id),
    );
    const [busy, setBusy] = useState(false);

    const act = async (
        url: string,
        method: string,
        asking?: { description: string; confirmLabel: string },
    ) => {
        if (asking !== undefined && !(await confirm(asking))) {
            return;
        }

        setBusy(true);

        try {
            const { message } = await askServer<{ message: string }>(url, {
                method,
            });
            toast.success(message);
            await ask();
            onChanged();
        } catch (failure) {
            toast.error(
                (failure instanceof Refused && failure.message) ||
                    t('content_library.errors.failed'),
            );
        } finally {
            setBusy(false);
        }
    };

    const at = (release: ContentReleaseRow) =>
        new Date(release.at).toLocaleString(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
        });

    return (
        <Panel
            title={t('content_library.admin.history')}
            product={product}
            onClose={onClose}
        >
            {answer === null ? (
                failed ? (
                    <RowsFailed onRetry={() => void ask()} />
                ) : (
                    <RowsLoading />
                )
            ) : answer.data.length === 0 ? (
                <p className="text-muted-foreground p-6 text-center text-sm">
                    {t('content_library.admin.no_releases')}
                </p>
            ) : (
                <ul className="divide-y">
                    {answer.data.map((release) => (
                        <li key={release.id} className="space-y-2 p-4 text-sm">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <p className="font-medium">
                                        {release.title ?? release.contents}
                                    </p>
                                    <p className="text-muted-foreground text-xs leading-5">
                                        {[
                                            release.status === 'scheduled'
                                                ? t(
                                                      'content_library.admin.goes_out',
                                                      { when: at(release) },
                                                  )
                                                : at(release),
                                            release.by &&
                                                t('content_library.admin.by', {
                                                    name: release.by,
                                                }),
                                            release.title !== null &&
                                                release.contents,
                                            release.notified &&
                                                t(
                                                    'content_library.admin.notified',
                                                ),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                </div>
                                <StatusPill
                                    tone={STATUS_TONES[release.status]}
                                    label={t(
                                        `content_library.status.${release.status}`,
                                    )}
                                />
                            </div>
                            {(['notes', 'internal_notes'] as const).map(
                                (note) =>
                                    release[note] && (
                                        <p
                                            key={note}
                                            className="text-xs whitespace-pre-line"
                                        >
                                            <span className="font-medium">
                                                {t(
                                                    `content_library.form.${note}`,
                                                )}
                                                :{' '}
                                            </span>
                                            {release[note]}
                                        </p>
                                    ),
                            )}
                            <div className="flex flex-wrap gap-2">
                                {release.editable && can.publish && (
                                    <>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            asChild
                                        >
                                            <Link href={edit(release.id)}>
                                                {t(
                                                    'content_library.admin.edit_release',
                                                )}
                                            </Link>
                                        </Button>
                                        <Button
                                            size="sm"
                                            disabled={busy}
                                            onClick={() =>
                                                void act(
                                                    publish.url(release.id),
                                                    'POST',
                                                )
                                            }
                                        >
                                            {t('content_library.form.now')}
                                        </Button>
                                    </>
                                )}
                                {release.status === 'unpublished' &&
                                    can.publish && (
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            disabled={busy}
                                            onClick={() =>
                                                void act(
                                                    publish.url(release.id),
                                                    'POST',
                                                )
                                            }
                                        >
                                            {t('content_library.admin.publish')}
                                        </Button>
                                    )}
                                {release.status === 'published' && can.edit && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            void act(
                                                unpublish.url(release.id),
                                                'POST',
                                                {
                                                    description: t(
                                                        'content_library.admin.unpublish_release_confirm',
                                                    ),
                                                    confirmLabel: t(
                                                        'content_library.admin.unpublish',
                                                    ),
                                                },
                                            )
                                        }
                                    >
                                        {t('content_library.admin.unpublish')}
                                    </Button>
                                )}
                                {can.delete && (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        className="text-danger"
                                        disabled={busy}
                                        onClick={() =>
                                            void act(
                                                destroy.url(release.id),
                                                'DELETE',
                                                {
                                                    description: t(
                                                        'content_library.admin.delete_release_confirm',
                                                    ),
                                                    confirmLabel: t(
                                                        'content_library.admin.delete',
                                                    ),
                                                },
                                            )
                                        }
                                    >
                                        {t('content_library.admin.delete')}
                                    </Button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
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
export function DownloadStatistics({
    product,
    onClose,
}: {
    product: AdminContentProduct | null;
    onClose: () => void;
}) {
    const { t, locale } = useTranslation();
    const { answer, failed, ask } = useAsked<Statistics>(
        product === null ? null : statistics.url(product.id),
    );

    return (
        <Panel
            title={t('content_library.admin.statistics')}
            product={product}
            onClose={onClose}
        >
            {answer === null ? (
                failed ? (
                    <RowsFailed onRetry={() => void ask()} />
                ) : (
                    <RowsLoading />
                )
            ) : (
                <>
                    <dl className="grid grid-cols-2 border-b text-sm">
                        {(['downloads', 'partners'] as const).map((figure) => (
                            <div key={figure} className="p-4">
                                <dt className="text-muted-foreground text-xs">
                                    {t(`content_library.admin.stat_${figure}`)}
                                </dt>
                                <dd className="text-lg font-semibold tabular-nums">
                                    {answer[figure]}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    {answer.items.length === 0 ? (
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
                                {answer.items.map((item) => (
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
            )}
        </Panel>
    );
}
