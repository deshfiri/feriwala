import { useRef, type ReactNode } from 'react';
import Traced from '@/components/skeleton/traced';
import { useOpeningScreen } from '@/hooks/use-opening-screen';
import { useTraceScreens } from '@/hooks/use-trace-screens';
import { useTranslation } from '@/hooks/use-translation';

/**
 * Shows the skeleton of the screen being opened over the one being left, for as
 * long as the next one takes to arrive.
 *
 * Wraps a layout's page content only -- the sidebar and header stay put, which
 * is what makes a navigation feel instant rather than like a reload. The
 * skeleton is traced from the screen itself (`lib/skeleton`), so the page lands
 * exactly where its skeleton was.
 *
 * The page being left is hidden, not removed: what was typed in it, and how far
 * it was scrolled, are still there if the move is called off. The skeleton hangs
 * from the top of the view, where the new page will begin, however far down the
 * old one was.
 */
export default function NavigationSkeleton({
    children,
}: {
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const content = useRef<HTMLDivElement>(null);
    const trace = useOpeningScreen();
    const opening = trace !== null;

    useTraceScreens(content);

    return (
        <>
            {opening && (
                <div className="sticky top-[calc(var(--header-height)+var(--safe-top))] z-10 h-0 lg:top-[calc(var(--header-height)+var(--safe-top)+1px)]">
                    <p role="status" className="sr-only">
                        {t('common.table.loading')}
                    </p>
                    <Traced
                        trace={trace}
                        className="bg-background absolute inset-x-0 top-0 flex h-[calc(100svh-var(--header-height)-var(--safe-top))] flex-col overflow-hidden lg:h-[calc(100svh-var(--header-height)-var(--safe-top)-1px)] lg:rounded-tl-2xl"
                    />
                </div>
            )}
            <div
                ref={content}
                className={opening ? 'invisible contents' : 'contents'}
                inert={opening}
            >
                {children}
            </div>
        </>
    );
}
