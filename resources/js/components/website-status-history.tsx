import PagedList from '@/components/paged-list';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import { websiteStatusTone } from '@/lib/website';
import type { WebsiteDetail } from '@/types/website';

/**
 * Every status a partner storefront has been in, newest first, with who moved
 * it and why. Staff's to read (D94); sits in a padded card.
 */
export default function WebsiteStatusHistory({
    history,
}: {
    history: WebsiteDetail['history'];
}) {
    const { t, locale } = useTranslation();

    return (
        <>
            {history.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {t('website.show.no_history')}
                </p>
            ) : (
                <PagedList
                    items={[...history].reverse()}
                    pageKey="history_page"
                    bleed
                >
                    {(rows) => (
                        <ol className="before:bg-border relative space-y-4 ps-5 before:absolute before:start-[5px] before:top-1.5 before:bottom-1.5 before:w-px">
                            {rows.map((entry) => (
                                <li
                                    key={entry.id}
                                    className="relative space-y-1"
                                >
                                    <span
                                        aria-hidden="true"
                                        className="bg-background border-border absolute -start-5 top-1 size-[11px] rounded-full border-2"
                                    />
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <StatusPill
                                            tone={websiteStatusTone(
                                                entry.new_status,
                                            )}
                                            label={entry.new_status_label}
                                        />
                                        <span className="text-muted-foreground text-xs tabular-nums">
                                            {new Date(
                                                entry.changed_at,
                                            ).toLocaleString(locale, {
                                                dateStyle: 'medium',
                                                timeStyle: 'short',
                                            })}
                                            {entry.changed_by
                                                ? ` · ${entry.changed_by}`
                                                : ''}
                                        </span>
                                    </div>
                                    {/* The default "No reason given." says nothing: left out. */}
                                    {entry.reason &&
                                        entry.reason !==
                                            t('reasons.not_given') && (
                                            <p className="text-sm">
                                                {entry.reason}
                                            </p>
                                        )}
                                    {entry.internal_note && (
                                        <p className="text-muted-foreground text-xs">
                                            {entry.internal_note}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ol>
                    )}
                </PagedList>
            )}
        </>
    );
}
