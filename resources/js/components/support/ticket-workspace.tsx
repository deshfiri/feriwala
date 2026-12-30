import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import { ArrowDown, PanelRight } from '@/components/icons';
import PageContainer from '@/components/page-container';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useIsMobile } from '@/hooks/use-mobile';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** How close to the newest message still counts as reading it, in pixels. */
const NEAR_LATEST = 120;

/**
 * One ticket as a support desk lays it out, for the Partner and for staff alike.
 *
 * The reply box used to sit under the whole conversation, so on a ticket of
 * fifteen messages the newest one and the box to answer it were a long scroll
 * away (Project Owner, 2026-12-17: "I have to scroll to the bottom to find the
 * message and write it"). Now the ticket opens at its newest message and the
 * reply box never leaves the screen:
 *
 *   - on a computer the ticket fills the window under the top bar. The
 *     conversation scrolls inside its own panel with the reply box fixed at
 *     its foot; the details beside it scroll on their own;
 *   - on a phone the page scrolls as one, the reply box stays at the bottom of
 *     the screen, and the details open from a button in the heading.
 *
 * A message that arrives while somebody is reading further up does not pull
 * them down: a "new messages" button says it is there instead. One they send
 * themselves, or one that arrives while they are at the end, is brought into
 * view.
 */
export default function TicketWorkspace({
    ticketKey,
    header,
    notices,
    conversation,
    composer,
    details,
    detailsTitle,
    detailsDescription,
    messageCount,
}: {
    /** The ticket shown: opening another one starts again at its newest message. */
    ticketKey: string;
    /** The page heading; a "Details" button is added to it on a phone. */
    header: (detailsButton: ReactNode) => ReactNode;
    /** Shown above the conversation: the resolution, a waiting-on-you note. */
    notices?: ReactNode;
    conversation: ReactNode;
    /** The reply box, or what stands in for it on a closed ticket. */
    composer: ReactNode;
    /** The cards beside the conversation: who raised it, what can be done with it. */
    details: ReactNode;
    detailsTitle: string;
    detailsDescription?: string;
    messageCount: number;
}) {
    const { t } = useTranslation();
    const mobile = useIsMobile();
    const scroller = useRef<HTMLDivElement>(null);
    const [detailsOpen, setDetailsOpen] = useState(false);
    const [atLatest, setAtLatest] = useState(true);
    const [unseen, setUnseen] = useState(0);
    const seenCount = useRef(messageCount);
    const sent = useRef(false);

    /** Whether the conversation scrolls in its own panel (a computer) or with the page (a phone). */
    const ownScroll = useCallback(() => {
        const element = scroller.current;

        return (
            element !== null &&
            typeof window !== 'undefined' &&
            window.getComputedStyle(element).overflowY === 'auto'
        );
    }, []);

    const distanceFromLatest = useCallback(() => {
        const element = scroller.current;

        if (element === null) {
            return 0;
        }

        if (ownScroll()) {
            return (
                element.scrollHeight - element.scrollTop - element.clientHeight
            );
        }

        const root = document.documentElement;

        return root.scrollHeight - window.scrollY - window.innerHeight;
    }, [ownScroll]);

    const toLatest = useCallback(
        (behavior: ScrollBehavior) => {
            const element = scroller.current;

            if (element === null) {
                return;
            }

            if (ownScroll()) {
                element.scrollTo?.({ top: element.scrollHeight, behavior });
            } else {
                window.scrollTo?.({
                    top: document.documentElement.scrollHeight,
                    behavior,
                });
            }

            setUnseen(0);
            setAtLatest(true);
        },
        [ownScroll],
    );

    // A ticket opens at its newest message, before it is painted.
    useLayoutEffect(() => {
        toLatest('instant');
        seenCount.current = messageCount;
        // Only when another ticket is opened: a new message is handled below.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ticketKey]);

    // Moving between a phone's width and a computer's keeps the newest message in view.
    useEffect(() => {
        toLatest('instant');
    }, [mobile, toLatest]);

    // Somebody reading further up is not pulled down by a new message.
    useEffect(() => {
        const added = messageCount - seenCount.current;
        seenCount.current = messageCount;

        if (added <= 0) {
            return;
        }

        if (sent.current || distanceFromLatest() < NEAR_LATEST * 3) {
            sent.current = false;
            requestAnimationFrame(() => toLatest('smooth'));

            return;
        }

        setUnseen((current) => current + added);
    }, [messageCount, distanceFromLatest, toLatest]);

    useEffect(() => {
        const element = scroller.current;
        const read = () => {
            const near = distanceFromLatest() < NEAR_LATEST;
            setAtLatest(near);

            if (near) {
                setUnseen(0);
            }
        };

        element?.addEventListener('scroll', read, { passive: true });
        window.addEventListener('scroll', read, { passive: true });

        return () => {
            element?.removeEventListener('scroll', read);
            window.removeEventListener('scroll', read);
        };
    }, [distanceFromLatest]);

    const detailsButton = mobile ? (
        <Button
            type="button"
            variant="outline"
            onClick={() => setDetailsOpen(true)}
            data-test="ticket-details-open"
        >
            <PanelRight aria-hidden="true" />
            {t('support.details')}
        </Button>
    ) : null;

    return (
        <PageContainer
            className={cn(
                // A fixed height, not grown to the conversation: flex-none, or the page's own column stretches it.
                'lg:flex lg:flex-none lg:flex-col lg:gap-4 lg:space-y-0',
                // The window under the top bar, less the panel's own top border.
                'lg:h-[calc(100svh-var(--header-height)-var(--safe-top)-1px)]',
            )}
        >
            <div className="lg:shrink-0">{header(detailsButton)}</div>

            <div className="grid grid-cols-1 gap-4 sm:gap-6 lg:min-h-0 lg:flex-1 lg:grid-cols-[minmax(0,1fr)_22rem] xl:grid-cols-[minmax(0,1fr)_24rem]">
                {/* overflow-clip, not hidden: the reply box stays sticky inside it on a phone. */}
                <section
                    aria-label={t('support.conversation')}
                    className="bg-card text-card-foreground flex min-w-0 flex-col overflow-clip rounded-xl border shadow-sm max-lg:-mx-4 max-lg:rounded-none max-lg:border-x-0 max-lg:shadow-none sm:max-lg:mx-0 sm:max-lg:rounded-xl sm:max-lg:border-x lg:min-h-0"
                    data-test="ticket-conversation"
                >
                    <div
                        ref={scroller}
                        // Its skeleton starts there too ({@see Traced}).
                        data-opens-at-end=""
                        className="px-4 py-4 sm:px-5 sm:py-5 lg:min-h-0 lg:flex-1 lg:overflow-y-auto lg:overscroll-contain"
                        data-test="ticket-messages"
                    >
                        {notices && (
                            <div className="mb-5 grid gap-3">{notices}</div>
                        )}
                        {conversation}
                    </div>

                    <div
                        className="bg-card/95 supports-[backdrop-filter]:bg-card/85 lg:bg-card z-10 border-t px-3 pt-3 pb-[calc(0.75rem+var(--safe-bottom))] backdrop-blur max-lg:sticky max-lg:bottom-0 sm:px-4 lg:relative lg:pb-3 lg:backdrop-blur-none"
                        onSubmitCapture={() => {
                            sent.current = true;
                        }}
                        data-test="ticket-composer"
                    >
                        {!atLatest && (
                            <div className="pointer-events-none absolute inset-x-0 -top-12 flex justify-center">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={unseen > 0 ? 'default' : 'outline'}
                                    className="pointer-events-auto rounded-full shadow-md"
                                    onClick={() => toLatest('smooth')}
                                    data-test="ticket-to-latest"
                                >
                                    <ArrowDown aria-hidden="true" />
                                    {unseen > 0
                                        ? t('support.new_messages', {
                                              count: String(unseen),
                                          })
                                        : t('support.to_latest')}
                                </Button>
                            </div>
                        )}
                        {composer}
                    </div>
                </section>

                {!mobile && (
                    <aside
                        aria-label={detailsTitle}
                        // Stacked, not a grid: a card that clips its content would be squeezed to fit the column.
                        className="min-w-0 space-y-4 sm:space-y-6 lg:min-h-0 lg:overflow-y-auto lg:overscroll-contain lg:pe-1"
                        data-test="ticket-details"
                    >
                        {details}
                    </aside>
                )}
            </div>

            {mobile && (
                <Sheet open={detailsOpen} onOpenChange={setDetailsOpen}>
                    <SheetContent
                        side="right"
                        className="w-full gap-0 sm:max-w-md"
                        data-test="ticket-details"
                    >
                        <SheetHeader className="border-b max-sm:pe-14">
                            <SheetTitle>{detailsTitle}</SheetTitle>
                            {detailsDescription && (
                                <SheetDescription>
                                    {detailsDescription}
                                </SheetDescription>
                            )}
                        </SheetHeader>
                        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto p-4 pb-[calc(1rem+var(--safe-bottom))]">
                            {details}
                        </div>
                    </SheetContent>
                </Sheet>
            )}
        </PageContainer>
    );
}
