import { Link } from '@inertiajs/react';
import { ChevronDown, CircleCheck, type LucideIcon } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

export type Queue = {
    key: string;
    label: string;
    value: number;
    href: string;
    icon?: LucideIcon;
    /** Something gone wrong, rather than somebody waiting. */
    urgent?: boolean;
};

/**
 * The work waiting, one line a queue with the way to it. Only queues with
 * something in them: nineteen cards of which twelve say zero is how the seven
 * that matter get missed. The clear ones are one press away.
 */
export default function Queues({
    title,
    queues,
    aside,
    clearable = false,
}: {
    title: string;
    queues: Queue[];
    /** A word or a small drawing at the end of the heading. */
    aside?: ReactNode;
    /** Whether to offer the queues with nothing in them. */
    clearable?: boolean;
}) {
    const { t, locale } = useTranslation();
    const id = useId();
    const [all, setAll] = useState(false);
    const waiting = queues.filter((queue) => queue.value > 0);
    const clear = queues.length - waiting.length;
    const total = waiting.reduce((sum, queue) => sum + queue.value, 0);
    const shown = all ? queues : waiting;

    return (
        <section
            className="bg-card min-w-0 overflow-hidden rounded-xl border shadow-sm"
            data-test="dashboard-queues"
        >
            <header className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 px-4 py-3 sm:px-5">
                <div className="flex items-center gap-2.5">
                    <h2 className="text-base leading-6 font-semibold tracking-tight">
                        {title}
                    </h2>
                    {total > 0 && (
                        <span className="bg-brand-subtle text-brand tabular rounded-full px-2 py-0.5 text-xs font-semibold">
                            {total.toLocaleString(locale)}
                        </span>
                    )}
                </div>
                <div className="text-muted-foreground flex items-center gap-4 text-xs">
                    {aside}
                    {clearable && clear > 0 && (
                        <button
                            type="button"
                            aria-expanded={all}
                            aria-controls={id}
                            onClick={() => setAll(!all)}
                            className="hover:text-foreground focus-visible:ring-ring/50 inline-flex items-center gap-1 rounded-md font-medium transition-colors focus-visible:ring-2 focus-visible:outline-none max-sm:py-2"
                        >
                            {all
                                ? t('dashboard.admin.queues.hide_clear')
                                : t('dashboard.admin.queues.show_clear', {
                                      count: clear,
                                  })}
                            <ChevronDown
                                aria-hidden="true"
                                className={cn(
                                    'size-3.5 transition-transform',
                                    all && 'rotate-180',
                                )}
                            />
                        </button>
                    )}
                </div>
            </header>

            {shown.length === 0 ? (
                <p
                    id={id}
                    className="text-muted-foreground flex items-center gap-2 border-t px-4 py-3 text-sm sm:px-5"
                >
                    <CircleCheck
                        aria-hidden="true"
                        className="text-success size-4"
                    />
                    {t('dashboard.admin.queues.clear_help')}
                </p>
            ) : (
                /*
                 * Hairlines between the lines whichever way they wrap: each one
                 * draws its own top and start edge, and the frame hides those on
                 * the outside.
                 */
                <ul
                    id={id}
                    className="grid grid-cols-1 overflow-hidden border-t sm:grid-cols-2 xl:grid-cols-4"
                >
                    {shown.map(({ icon: Icon, ...queue }) => (
                        <li
                            key={queue.key}
                            className="-ms-px -mt-px border-s border-t"
                        >
                            <Link
                                href={queue.href}
                                className="hover:bg-surface-hover focus-visible:ring-ring/50 flex h-full items-center gap-3 px-4 py-3 text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset sm:px-5"
                            >
                                {Icon && (
                                    <Icon
                                        aria-hidden="true"
                                        className={cn(
                                            'size-4 shrink-0',
                                            queue.urgent && queue.value > 0
                                                ? 'text-danger'
                                                : 'text-muted-foreground',
                                        )}
                                    />
                                )}
                                <span className="text-muted-foreground min-w-0 flex-1 leading-5 text-pretty">
                                    {queue.label}
                                </span>
                                <span
                                    className={cn(
                                        'tabular text-base font-semibold',
                                        queue.value === 0 &&
                                            'text-muted-foreground font-medium',
                                    )}
                                >
                                    {queue.value.toLocaleString(locale)}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
