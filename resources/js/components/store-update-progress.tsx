import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';
import type { StatusTone } from '@/lib/status';

/** One store's update, as the server words it (StoreUpdateView::row). */
export type StoreUpdateRow = {
    id: number;
    status: string;
    status_label: string;
    tone: StatusTone;
    is_open: boolean;
    going_back: boolean;
    version: string;
    from_version: string | null;
    kind: 'push' | 'release' | 'partner';
    kind_label: string;
    reason: string | null;
    detail: string | null;
    attempt: number;
    asks: number;
    started_at: string | null;
    asked_at: string | null;
    heard_at: string | null;
    finished_at: string | null;
};

/** "3 minutes ago", in the reader's language. */
export function ago(
    iso: string,
    locale: string,
    now: number = Date.now(),
): string {
    const seconds = Math.round((new Date(iso).getTime() - now) / 1000);
    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    const steps: [Intl.RelativeTimeFormatUnit, number][] = [
        ['second', 60],
        ['minute', 60],
        ['hour', 24],
        ['day', 30],
        ['month', 12],
    ];
    let value = seconds;

    for (const [unit, size] of steps) {
        if (Math.abs(value) < size) {
            return format.format(value, unit);
        }

        value = Math.round(value / size);
    }

    return format.format(value, 'year');
}

/**
 * Where one store's update stands: its status in words, the version, why it
 * stopped if it did, and — while it is open — when Banij last asked the store
 * and last heard from it, so a stuck update says where it is stuck.
 */
export default function StoreUpdateProgress({
    update,
    withKind = false,
}: {
    update: StoreUpdateRow;
    /** Say who started it: staff, a release, or the partner. */
    withKind?: boolean;
}) {
    const { t, locale } = useTranslation();
    const target = update.going_back ? update.from_version : update.version;

    return (
        <div className="max-w-80 space-y-1">
            <div className="flex flex-wrap items-center gap-2">
                <StatusPill tone={update.tone} label={update.status_label} />
                <span className="text-muted-foreground text-xs tabular-nums">
                    {[
                        target &&
                            t('store_updates.to_version', { version: target }),
                        withKind && update.kind_label,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
            </div>
            {(update.reason || update.detail) && (
                <p className="text-muted-foreground text-xs break-words whitespace-normal">
                    {[update.reason, update.detail].filter(Boolean).join(': ')}
                </p>
            )}
            <p className="text-muted-foreground text-xs">
                {update.is_open
                    ? [
                          update.asked_at &&
                              t('store_updates.asked', {
                                  count: update.asks,
                                  when: ago(update.asked_at, locale),
                              }),
                          update.heard_at
                              ? t('store_updates.heard', {
                                    when: ago(update.heard_at, locale),
                                })
                              : update.asks > 0 &&
                                t('store_updates.never_heard'),
                      ]
                          .filter(Boolean)
                          .join(' · ')
                    : update.finished_at && ago(update.finished_at, locale)}
            </p>
        </div>
    );
}
