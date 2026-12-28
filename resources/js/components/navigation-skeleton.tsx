import { usePage } from '@inertiajs/react';
import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import Traced from '@/components/skeleton/traced';
import { usePageArrival } from '@/hooks/use-page-arrival';
import { useHandover } from '@/hooks/use-handover';
import { useOpeningScreen, type Opening } from '@/hooks/use-opening-screen';
import { useTraceScreens } from '@/hooks/use-trace-screens';
import { useTranslation } from '@/hooks/use-translation';
import { putBackWhatStays } from '@/lib/skeleton/what-stays';
import { cn } from '@/lib/utils';

/** On the server there is nothing to put back. */
const useBeforePaint =
    typeof window === 'undefined' ? () => {} : useLayoutEffect;

/**
 * Shows the skeleton of the screen being opened over the one being left, for as
 * long as the next one takes to arrive.
 *
 * Wraps a layout's page content only -- the sidebar and header stay put, which
 * is what makes a navigation feel instant rather than like a reload. The
 * skeleton is traced from the screen itself (`lib/skeleton`), so the page lands
 * exactly where its skeleton was.
 *
 * A menu that is the same on both is not covered at all ({@see putBackWhatStays}):
 * only what is beside it waits.
 *
 * The page being left is hidden, not removed: what was typed in it, and how far
 * it was scrolled, are still there if the move is called off. The skeleton hangs
 * from the top of the view, where the new page will begin, however far down the
 * old one was.
 *
 * When the page is there it lies whole under its skeleton, which dissolves off it
 * ({@see useHandover}): nothing on the screen fades out only to come back.
 */
export default function NavigationSkeleton({
    children,
}: {
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const content = useRef<HTMLDivElement>(null);
    const skeleton = useRef<HTMLDivElement>(null);
    const screen = useOpeningScreen(content);
    const opening = screen !== null;
    /** The last screen that was waited for, until its page has taken over. */
    const [last, setLast] = useState<Opening | null>(null);
    const leaving = useHandover(opening);
    const page = usePage();
    const here = `${page.component} ${page.url}`;
    /** Whether the page now arriving had its skeleton shown for it. */
    const stoodFor = useRef(false);

    if (screen && screen !== last) {
        setLast(screen);
    }

    // A move that was called off leaves the page it was on: that one just shows.
    const drawn = screen ?? (leaving && last?.from !== here ? last : null);

    useBeforePaint(() => {
        stoodFor.current = drawn !== null;
    });

    useTraceScreens(content);
    usePageArrival(content, stoodFor);

    useBeforePaint(() => {
        if (screen && skeleton.current && content.current) {
            putBackWhatStays(skeleton.current, content.current, screen.path);
        }
    }, [screen]);

    return (
        <>
            {drawn && (
                <div
                    ref={skeleton}
                    className={cn(
                        'sticky top-[calc(var(--header-height)+var(--safe-top))] z-10 h-0 lg:top-[calc(var(--header-height)+var(--safe-top)+1px)]',
                        opening ? 'skeleton-arriving' : 'skeleton-gone',
                    )}
                >
                    {opening && (
                        <p role="status" className="sr-only">
                            {t('common.table.loading')}
                        </p>
                    )}
                    <Traced
                        trace={drawn.trace}
                        className="bg-background absolute inset-x-0 top-0 flex h-[calc(100svh-var(--header-height)-var(--safe-top))] flex-col overflow-hidden lg:h-[calc(100svh-var(--header-height)-var(--safe-top)-1px)] lg:rounded-tl-2xl"
                    />
                </div>
            )}
            <div
                ref={content}
                className={opening ? 'skeleton-behind contents' : 'contents'}
                inert={opening}
            >
                {children}
            </div>
        </>
    );
}
