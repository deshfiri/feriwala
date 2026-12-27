import { shouldIntercept } from '@inertiajs/core';
import { History, RotateCcw } from 'lucide-react';
import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useRef,
    useState,
    type ComponentProps,
    type ReactNode,
} from 'react';
import { RestrictedState } from '@/components/restrictions/restricted-state';
import Bar from '@/components/skeleton/bar';
import ErrorState from '@/components/states/error-state';
import type {
    default as NewOrderForm,
    NewOrderFormData,
    NewOrderFormState,
} from '@/components/store-order-form/new-order-form';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useConfirm } from '@/hooks/use-confirm';
import { useTranslation } from '@/hooks/use-translation';
import { useRestriction } from '@/lib/restrictions';

type Ready = { Form: typeof NewOrderForm; data: NewOrderFormData };

const UNTOUCHED: NewOrderFormState = { edited: false, placing: false };

const OpenContext = createContext<((href: string) => void) | null>(null);

/** The form's code and its starting point, fetched together as the popup opens. */
async function load(href: string, signal: AbortSignal): Promise<Ready> {
    const [{ default: Form }, response] = await Promise.all([
        import('@/components/store-order-form/new-order-form'),
        fetch(href, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            // The page at this address is never answered from this copy.
            cache: 'no-store',
            signal,
        }),
    ]);

    if (!response.ok) {
        throw new Error(`New order answered ${response.status}`);
    }

    return { Form, data: (await response.json()) as NewOrderFormData };
}

/**
 * Holds the New order popup for a page (D141). Any {@see NewOrderLink} inside
 * opens it, on whatever that link starts the order from: nothing, an order to
 * repeat, or one a shopper left. It is kept here rather than beside the link so
 * a list refreshing behind it never takes a half-filled order away.
 */
export function NewOrderPopup({ children }: { children: ReactNode }) {
    const { t } = useTranslation();
    const confirm = useConfirm();
    const restriction = useRestriction('manual_order_creation');
    const [open, setOpen] = useState(false);
    // A new number each time it opens, so every order starts on a fresh form.
    const [asked, setAsked] = useState<{ href: string; round: number }>({
        href: '',
        round: 0,
    });
    const [ready, setReady] = useState<Ready | null>(null);
    const [failed, setFailed] = useState(false);
    const state = useRef(UNTOUCHED);
    const opener = useRef<HTMLElement | null>(null);

    const show = useCallback((href: string) => {
        opener.current = document.activeElement as HTMLElement | null;
        state.current = UNTOUCHED;
        setReady(null);
        setFailed(false);
        setAsked((last) => ({ href, round: last.round + 1 }));
        setOpen(true);
    }, []);

    const locked = restriction !== null;

    useEffect(() => {
        if (asked.href === '' || locked) {
            return;
        }

        const request = new AbortController();

        void load(asked.href, request.signal).then(
            (answer) => !request.signal.aborted && setReady(answer),
            () => !request.signal.aborted && setFailed(true),
        );

        return () => request.abort();
    }, [asked, locked]);

    const close = async () => {
        // Leaving while it is being placed would hide whether it was.
        if (state.current.placing) {
            return;
        }

        if (
            state.current.edited &&
            !(await confirm({
                title: t('store_orders.create.discard_title'),
                description: t('store_orders.create.discard_body'),
                confirmLabel: t('store_orders.create.discard'),
            }))
        ) {
            return;
        }

        setOpen(false);
    };

    const heading = (action?: ReactNode, startedFrom?: string | null) => (
        <DialogHeader className="flex-row items-center gap-3 border-b py-2.5 ps-4 pe-14 text-left sm:py-3.5">
            <div className="flex min-w-0 flex-1 items-center gap-4">
                <DialogTitle className="shrink-0 text-lg">
                    {t('store_orders.create.page_title')}
                </DialogTitle>
                <DialogDescription className="sr-only">
                    {t('store_orders.create.description')}
                </DialogDescription>
                {startedFrom && (
                    <p className="text-muted-foreground hidden min-w-0 items-center gap-2 text-sm xl:flex">
                        <History
                            className="text-brand size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span className="truncate" title={startedFrom}>
                            {startedFrom}
                        </span>
                    </p>
                )}
            </div>
            {action}
        </DialogHeader>
    );

    return (
        <OpenContext.Provider value={show}>
            {children}
            <Dialog open={open} onOpenChange={(next) => !next && void close()}>
                <DialogContent
                    className="flex max-h-[94vh] w-[calc(100vw-1rem)] flex-col gap-0 overflow-hidden p-0 outline-none sm:max-w-5xl xl:h-[min(calc(100dvh-2rem),45.3125rem)] xl:max-w-[84rem]"
                    data-test="new-order-popup"
                    // The form is still on its way: the window itself takes the
                    // focus, rather than the cross that closes it.
                    onOpenAutoFocus={(event) => {
                        event.preventDefault();
                        (event.currentTarget as HTMLElement | null)?.focus();
                    }}
                    // A stray click beside a long form is not a wish to close it.
                    onInteractOutside={(event) => event.preventDefault()}
                    // Escape closes the list that is open, not the window under it.
                    onEscapeKeyDown={(event) => {
                        if (
                            (event.target as Element | null)?.getAttribute?.(
                                'aria-expanded',
                            ) === 'true'
                        ) {
                            event.preventDefault();
                        }
                    }}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        opener.current?.focus();
                    }}
                >
                    {restriction ? (
                        <>
                            {heading()}
                            <RestrictedState
                                restriction={restriction}
                                className="py-12"
                            />
                        </>
                    ) : ready ? (
                        <ready.Form
                            key={asked.round}
                            {...ready.data}
                            popup
                            onPlaced={() => setOpen(false)}
                            onState={(next) => {
                                state.current = next;
                            }}
                        >
                            {({ body, startOver, startedFrom }) => (
                                <>
                                    {heading(
                                        ready.data.storefronts.length > 0 && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                className="-my-1"
                                                onClick={startOver}
                                            >
                                                <RotateCcw aria-hidden="true" />
                                                {t(
                                                    'store_orders.create.start_over',
                                                )}
                                            </Button>
                                        ),
                                        startedFrom,
                                    )}
                                    {body}
                                </>
                            )}
                        </ready.Form>
                    ) : (
                        <>
                            {heading()}
                            {failed ? (
                                <ErrorState
                                    onRetry={() => show(asked.href)}
                                    className="py-12"
                                />
                            ) : (
                                <Waiting label={t('common.states.loading')} />
                            )}
                        </>
                    )}
                </DialogContent>
            </Dialog>
        </OpenContext.Provider>
    );
}

/** The form's shape while it is fetched, at the size it is about to be. */
function Waiting({ label }: { label: string }) {
    return (
        <div
            role="status"
            className="bg-background grid h-[70vh] min-h-0 flex-1 gap-3 overflow-hidden p-3 sm:p-4 lg:grid-cols-2 xl:grid-cols-[minmax(0,30fr)_minmax(0,45fr)_minmax(0,25fr)]"
            data-test="new-order-loading"
        >
            <span className="sr-only">{label}</span>
            {[7, 4, 4].map((fields) => (
                <div
                    key={fields}
                    className="bg-card space-y-4 rounded-xl border p-4 shadow-sm"
                >
                    <Bar words={[4, 6]} className="block text-base" />
                    {Array.from({ length: fields }, (_, field) => (
                        <div key={field} className="bg-muted h-9 rounded-md" />
                    ))}
                </div>
            ))}
        </div>
    );
}

/**
 * A link to the New order address that opens it in the page's popup. Still a
 * link: with Ctrl or the middle button, or where no popup is held, the address
 * itself opens. Goes inside `<Button asChild>`.
 */
export function NewOrderLink({
    href,
    onClick,
    ...props
}: Omit<ComponentProps<'a'>, 'href'> & { href: string }) {
    const show = useContext(OpenContext);

    return (
        <a
            {...props}
            href={href}
            aria-haspopup={show ? 'dialog' : undefined}
            onClick={(event) => {
                onClick?.(event);

                if (show && shouldIntercept(event)) {
                    event.preventDefault();
                    show(href);
                }
            }}
        />
    );
}
