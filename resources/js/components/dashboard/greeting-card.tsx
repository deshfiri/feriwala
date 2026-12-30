import type { ReactNode } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import type { DashboardGreeting } from '@/types';

/**
 * The top of a dashboard, the same in all three panels (owner, 2026-12-18:
 * the Admin's greeting "in the other panels"): a card that greets by the time
 * of day and the first name, one line under it, and at its right whatever the
 * panel adds (a Partner's standing).
 */
export default function GreetingCard({
    greeting,
    subtitle,
    aside,
}: {
    greeting: DashboardGreeting;
    /** Only when something needs doing: the greeting needs no line of its own. */
    subtitle?: ReactNode;
    aside?: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <section className="bg-card border-border flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-xl border p-4 shadow-sm sm:p-6">
            <div className="min-w-0">
                <h1 className="text-xl font-semibold tracking-tight text-balance sm:text-2xl">
                    {greeting.name === ''
                        ? t('dashboard.greeting.fallback')
                        : t(`dashboard.greeting.${greeting.period}`, {
                              name: greeting.name,
                          })}
                </h1>
                {subtitle && (
                    <p className="text-muted-foreground mt-1.5 text-sm text-balance">
                        {subtitle}
                    </p>
                )}
            </div>

            {aside && (
                <div className="flex flex-wrap items-center gap-3">{aside}</div>
            )}
        </section>
    );
}
