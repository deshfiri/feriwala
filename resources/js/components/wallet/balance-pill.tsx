import { Link, type InertiaLinkProps } from '@inertiajs/react';
import { Pointer } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import Bar from '@/components/skeleton/bar';
import { useTranslation } from '@/hooks/use-translation';
import type { Money } from '@/lib/money';
import { cn } from '@/lib/utils';

/** How long the balance stays on screen before it hides itself. */
export const BALANCE_REVEAL_MS = 8000;

/**
 * The wallet balance behind a press, as Bangladesh's mobile wallets show it: a
 * pill that says "Check balance", and in its place the amount with the way to
 * the wallet beside it (owner's reference, 2026-12-18). The same pill in the
 * Partner and Vendor panels.
 *
 * Nothing about the wallet is in the page: the figure is fetched from the panel's
 * own quick-view address when the pill is pressed, held only here, and dropped
 * again after a few seconds, when it is pressed again, on Escape, or when the
 * page changes. It stays while a pointer or the focus is on it, so "Details" is
 * never taken away from under a finger.
 *
 * `compact` is for the top bar: below `xl`, where the bar has no room for the
 * words, it is the round mark alone and the amount opens beneath it.
 */
export default function BalancePill({
    url,
    details,
    compact = false,
    className,
}: {
    /** Where the balance is asked for; it answers `{ usable: Money }`. */
    url: string;
    /** The wallet page. */
    details: NonNullable<InertiaLinkProps['href']>;
    compact?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();
    const [state, setState] = useState<
        'hidden' | 'loading' | 'failed' | 'shown'
    >('hidden');
    const [balance, setBalance] = useState<Money | null>(null);
    const timer = useRef<number | null>(null);
    const asked = useRef(0);

    const stopTimer = useCallback(() => {
        if (timer.current !== null) {
            window.clearTimeout(timer.current);
            timer.current = null;
        }
    }, []);

    const hide = useCallback(() => {
        stopTimer();
        // An answer still on its way is for a question no longer asked.
        asked.current += 1;
        setState('hidden');
        setBalance(null);
    }, [stopTimer]);

    const startTimer = useCallback(() => {
        stopTimer();
        timer.current = window.setTimeout(hide, BALANCE_REVEAL_MS);
    }, [stopTimer, hide]);

    useEffect(() => stopTimer, [stopTimer]);

    useEffect(() => {
        if (state === 'hidden') {
            return;
        }

        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                hide();
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [state, hide]);

    const reveal = async () => {
        const question = (asked.current += 1);

        setState('loading');

        try {
            const response = await fetch(url, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                cache: 'no-store',
            });

            if (!response.ok) {
                throw new Error('balance unavailable');
            }

            const { usable } = (await response.json()) as { usable: Money };

            if (question !== asked.current) {
                return;
            }

            setBalance(usable);
            setState('shown');
        } catch {
            if (question !== asked.current) {
                return;
            }

            setState('failed');
        }

        startTimer();
    };

    const surface =
        'bg-card inline-flex h-9 items-center rounded-full border shadow-xs';

    return (
        <div className={cn('relative', className)} data-test="balance-pill">
            <button
                type="button"
                onClick={reveal}
                data-test="balance-check"
                className={cn(
                    surface,
                    'hover:border-brand-border hover:bg-brand-subtle/40 focus-visible:ring-ring/50 group gap-2 p-1 pe-3.5 transition-colors focus-visible:ring-2 focus-visible:outline-none',
                    compact && 'max-xl:pe-1',
                    // Kept in its place in the bar while the amount is beneath it.
                    state !== 'hidden' && (compact ? 'xl:hidden' : 'hidden'),
                )}
            >
                <span
                    aria-hidden="true"
                    className="bg-brand-subtle text-brand flex size-7 shrink-0 items-center justify-center rounded-full"
                >
                    <Pointer className="size-4 transition-transform group-active:scale-90" />
                </span>
                <span
                    className={cn(
                        'text-sm font-semibold whitespace-nowrap',
                        compact && 'max-xl:sr-only',
                    )}
                >
                    {t('header.wallet.check')}
                </span>
            </button>

            {state !== 'hidden' && (
                <div
                    role="status"
                    aria-live="polite"
                    onPointerEnter={stopTimer}
                    onPointerLeave={startTimer}
                    onFocus={stopTimer}
                    onBlur={startTimer}
                    data-test="balance-open"
                    className={cn(
                        surface,
                        'animate-in fade-in-0 gap-3 p-1 ps-4 duration-200',
                        compact &&
                            'max-xl:absolute max-xl:top-full max-xl:right-0 max-xl:z-50 max-xl:mt-2 max-xl:shadow-md',
                    )}
                >
                    <span className="sr-only">{t('header.wallet.label')}</span>
                    {state === 'loading' && (
                        <Bar
                            words={[5]}
                            label={t('header.wallet.loading')}
                            className="text-sm font-semibold"
                        />
                    )}
                    {state === 'failed' && (
                        <span className="text-danger text-sm font-medium whitespace-nowrap">
                            {t('header.wallet.failed')}
                        </span>
                    )}
                    {state === 'shown' && balance && (
                        <button
                            type="button"
                            onClick={hide}
                            title={t('header.wallet.hide')}
                            className="text-foreground rounded-sm text-sm font-semibold whitespace-nowrap"
                        >
                            {balance.formatted}
                            <span className="sr-only">
                                {' '}
                                ({t('header.wallet.hide')})
                            </span>
                        </button>
                    )}
                    <Link
                        href={details}
                        onClick={hide}
                        className="bg-brand text-brand-foreground hover:bg-brand/90 inline-flex h-7 items-center rounded-full px-3.5 text-xs font-semibold transition-colors"
                    >
                        {t('header.wallet.details')}
                    </Link>
                </div>
            )}
        </div>
    );
}
