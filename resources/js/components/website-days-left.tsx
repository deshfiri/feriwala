import { Globe, Server } from 'lucide-react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { WebsiteTimeLeft } from '@/types/website';

/** Close enough to its renewal to stand out. */
const SOON = 30;

/** A term's days left in words: "120 days left", "Expires today", "Does not expire". */
export function useDaysLeftWords(): (days: number | null) => string {
    const { t, locale } = useTranslation();

    return (days: number | null) => {
        if (days === null) {
            return t('website.allocation.no_expiry');
        }

        if (days > 0) {
            return t('website.allocation.days_left', {
                days: days.toLocaleString(locale),
            });
        }

        return days === 0
            ? t('website.allocation.expires_today')
            : t('website.allocation.expired_days_ago', {
                  days: Math.abs(days).toLocaleString(locale),
              });
    };
}

/**
 * How many days the domain and hosting have left, and the date they must be
 * renewed by. Both are bought from outside, so there is nothing to manage
 * here: to renew, the partner contacts Banij.
 */
export default function WebsiteDaysLeft({ left }: { left: WebsiteTimeLeft }) {
    const { t, locale } = useTranslation();
    const words = useDaysLeftWords();

    return (
        <dl className="grid gap-3 sm:grid-cols-2" data-test="days-left">
            {(['domain', 'hosting'] as const).map((kind) => {
                const term = left[kind];
                const days = term?.days_remaining ?? null;
                const Icon = kind === 'domain' ? Globe : Server;

                return (
                    <div
                        key={kind}
                        className="bg-surface-subtle flex items-center gap-3 rounded-lg border p-3"
                    >
                        <span className="bg-background text-muted-foreground grid size-9 shrink-0 place-items-center rounded-lg border">
                            <Icon aria-hidden="true" className="size-4" />
                        </span>
                        <div className="min-w-0">
                            <dt className="text-muted-foreground text-xs">
                                {t(`website.allocation.${kind}`)}
                            </dt>
                            <dd
                                className={cn(
                                    'tabular font-semibold',
                                    term === null &&
                                        'text-muted-foreground text-sm font-normal',
                                    days !== null &&
                                        days > 0 &&
                                        days <= SOON &&
                                        'text-warning-foreground',
                                    days !== null && days <= 0 && 'text-danger',
                                )}
                            >
                                {term === null
                                    ? t('website.allocation.no_date')
                                    : words(days)}
                            </dd>
                            {term?.expires_at && (
                                <dd className="text-muted-foreground tabular text-xs">
                                    {t('website.allocation.renew_by', {
                                        date: new Date(
                                            term.expires_at,
                                        ).toLocaleDateString(locale, {
                                            day: 'numeric',
                                            month: 'long',
                                            year: 'numeric',
                                        }),
                                    })}
                                </dd>
                            )}
                        </div>
                    </div>
                );
            })}
        </dl>
    );
}
