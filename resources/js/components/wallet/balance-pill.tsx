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
 * How long it takes to fade away. Each change is a little slow on purpose
 * (owner, 2026-12-18: "smooth and a little bit slow for a steady view"): 450ms
 * to open, 400ms for the amount to come, 350ms out.
 */
export const BALANCE_LEAVE_MS = 350;

/**
 * The least time the skeleton shows. The balance usually answers at once, and a
 * skeleton gone in a blink reads as a flicker, not as loading.
 */
export const BALANCE_SKELETON_MS = 600;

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
 * words, it is the round mark alone, and pressed it grows inside the bar
 * itself, from its right edge over the icons beside it (owner, 2026-12-18: no
 * box floating under the bar). The panels leave it off phones altogether. A
 * press anywhere else closes it.
 *
 * It is the first design (owner: "previous was good"): the pill opens on a
 * skeleton, then the amount, then "Details". Only its pace changed: each step
 * fades in unhurried and settles, and it fades out again, as `motion.css`
 * eases; the skeleton is gone before the amount comes, so nothing shows
 * through. The skeleton stays long enough to be read as loading. Nothing moves
 * for someone whose device asks for less motion.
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
    // Fading away, with what it showed left as it was until it has gone.
    const [leaving, setLeaving] = useState(false);
    const [balance, setBalance] = useState<Money | null>(null);
    // Whether it has been opened and closed: the pill then comes back softly,
    // where on a page's first paint it is simply there.
    const [returned, setReturned] = useState(false);
    const timer = useRef<number | null>(null);
    const leave = useRef<number | null>(null);
    const asked = useRef(0);
    const box = useRef<HTMLDivElement>(null);
    const open = state !== 'hidden' && !leaving;

    const stopTimer = useCallback(() => {
        if (timer.current !== null) {
            window.clearTimeout(timer.current);
            timer.current = null;
        }
    }, []);

    const stopLeaving = useCallback(() => {
        if (leave.current !== null) {
            window.clearTimeout(leave.current);
            leave.current = null;
        }
    }, []);

    const hide = useCallback(() => {
        stopTimer();
        stopLeaving();
        // An answer still on its way is for a question no longer asked.
        asked.current += 1;
        setLeaving(true);
        leave.current = window.setTimeout(() => {
            leave.current = null;
            setLeaving(false);
            setState('hidden');
            setBalance(null);
            setReturned(true);
        }, BALANCE_LEAVE_MS);
    }, [stopTimer, stopLeaving]);

    const startTimer = useCallback(() => {
        stopTimer();
        timer.current = window.setTimeout(hide, BALANCE_REVEAL_MS);
    }, [stopTimer, hide]);

    useEffect(
        () => () => {
            stopTimer();
            stopLeaving();
        },
        [stopTimer, stopLeaving],
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                hide();
            }
        };
        const onPointer = (event: PointerEvent) => {
            if (!box.current?.contains(event.target as Node)) {
                hide();
            }
        };

        window.addEventListener('keydown', onKey);
        document.addEventListener('pointerdown', onPointer);

        return () => {
            window.removeEventListener('keydown', onKey);
            document.removeEventListener('pointerdown', onPointer);
        };
    }, [open, hide]);

    const reveal = async () => {
        const question = (asked.current += 1);
        const started = Date.now();
        // Whatever the answer, the skeleton has had its moment before it goes.
        const settle = async () => {
            const left = BALANCE_SKELETON_MS - (Date.now() - started);

            if (left > 0) {
                await new Promise((resolve) =>
                    window.setTimeout(resolve, left),
                );
            }
        };

        stopLeaving();
        setLeaving(false);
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
            await settle();

            if (question !== asked.current) {
                return;
            }

            setBalance(usable);
            setState('shown');
        } catch {
            await settle();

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
        <div
            ref={box}
            // Below `xl` the open pill is placed against the header bar itself.
            className={cn('relative', compact && 'max-xl:static', className)}
            data-test="balance-pill"
        >
            <button
                type="button"
                onClick={reveal}
                data-test="balance-check"
                className={cn(
                    surface,
                    'hover:border-brand-border hover:bg-brand-subtle/40 focus-visible:ring-ring/50 group gap-2 p-1 pe-3.5 transition-colors focus-visible:ring-2 focus-visible:outline-none',
                    compact && 'max-xl:pe-1',
                    // Open, it gives way to the pill that grew from it: below
                    // `xl` it keeps its room, so nothing in the bar moves.
                    state !== 'hidden' &&
                        (compact ? 'max-xl:invisible xl:hidden' : 'hidden'),
                    returned &&
                        'animate-in fade-in-0 ease-settle duration-[350ms] motion-reduce:animate-none',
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
                    aria-hidden={leaving || undefined}
                    onPointerEnter={stopTimer}
                    onPointerLeave={() => open && startTimer()}
                    onFocus={stopTimer}
                    onBlur={() => open && startTimer()}
                    data-test="balance-open"
                    data-state={open ? 'open' : 'closed'}
                    className={cn(
                        surface,
                        'gap-3 p-1 ps-4 motion-reduce:animate-none',
                        open
                            ? 'animate-in fade-in-0 ease-settle duration-[450ms]'
                            : 'animate-out fade-out-0 ease-leave fill-mode-forwards pointer-events-none duration-[350ms]',
                        // Inside the bar, at its right edge (its own padding),
                        // centred on the bar below the phone's status area.
                        compact &&
                            'max-xl:absolute max-xl:end-3 max-xl:bottom-[calc((var(--header-height)-2.25rem)/2)] max-xl:z-50 max-xl:shadow-md sm:max-xl:end-5 lg:max-xl:end-4',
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
                        <span className="text-danger animate-in fade-in-0 ease-settle text-sm font-medium whitespace-nowrap duration-[400ms] motion-reduce:animate-none">
                            {t('header.wallet.failed')}
                        </span>
                    )}
                    {state === 'shown' && balance && (
                        <button
                            type="button"
                            onClick={hide}
                            title={t('header.wallet.hide')}
                            className="text-foreground animate-in fade-in-0 ease-settle rounded-sm text-sm font-semibold whitespace-nowrap tabular-nums duration-[400ms] motion-reduce:animate-none"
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
