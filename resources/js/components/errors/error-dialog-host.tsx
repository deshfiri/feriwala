import { router } from '@inertiajs/react';
import {
    CircleAlert,
    Clock,
    Copy,
    Check,
    Lock,
    Package,
    SearchX,
    ServerCrash,
    ShieldAlert,
    Wallet,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import type { BanijError } from '@/types/errors';

/*
 * The words for errors the server never saw (the connection dropped, or a
 * proxy answered instead of Banij), taken from the last page's translations
 * so they follow the person's language; English if there are none yet.
 */
type ErrorTranslations = {
    labels?: Record<string, string>;
    actions?: Record<string, string>;
    kinds?: Record<string, { title: string; reason: string; solution: string }>;
};

let lastTranslations: ErrorTranslations = {};

function remember(props: Record<string, unknown> | undefined): void {
    const tree = props?.translations as Record<string, unknown> | undefined;

    if (tree?.errors) {
        lastTranslations = tree.errors as ErrorTranslations;
    }
}

function rememberInitialPage(): void {
    if (typeof document === 'undefined') {
        return;
    }

    try {
        const script = document.querySelector('script[data-page]');
        const raw =
            script?.textContent ??
            document.getElementById('app')?.dataset.page ??
            null;

        if (raw) {
            remember(
                (JSON.parse(raw) as { props?: Record<string, unknown> }).props,
            );
        }
    } catch {
        // The fallback words below are enough.
    }
}

const FALLBACK = {
    labels: {
        close: 'Close',
        solution: 'What you can do',
        reference: 'Error reference',
        copy: 'Copy',
        copied: 'Copied',
        retry: 'Try again',
        reload: 'Refresh page',
    },
    kinds: {
        server: {
            title: 'Something went wrong',
            reason: 'We hit an unexpected problem on our side. Nothing you did caused it.',
            solution:
                'Please try again. If it keeps happening, contact support.',
        },
        network: {
            title: 'No connection',
            reason: 'We could not reach Banij. Your internet connection may have dropped.',
            solution: 'Check your connection, then try again.',
        },
    },
};

function kindWords(kind: string): {
    title: string;
    reason: string;
    solution: string;
} {
    return (
        lastTranslations.kinds?.[kind] ??
        FALLBACK.kinds[kind as keyof typeof FALLBACK.kinds] ??
        FALLBACK.kinds.server
    );
}

function labels(): Record<string, string> {
    return { ...FALLBACK.labels, ...(lastTranslations.labels ?? {}) };
}

/** An error built on this side, when the answer was not one of ours. */
function localError(kind: 'server' | 'network', status: number): BanijError {
    const words = kindWords(
        kind === 'server' && status >= 500
            ? ({
                  502: 'bad_gateway',
                  503: 'unavailable',
                  504: 'gateway_timeout',
              }[status] ?? 'server')
            : kind,
    );

    return {
        kind,
        status,
        tone: 'server',
        ...words,
        action: {
            key: 'retry',
            label: lastTranslations.actions?.retry ?? labels().retry,
            href: null,
        },
        support: null,
        retry: true,
        reference: null,
        labels: labels(),
    };
}

function parse(data: unknown): BanijError | null {
    let body = data;

    if (typeof body === 'string') {
        try {
            body = JSON.parse(body);
        } catch {
            return null;
        }
    }

    const error = (body as { banijError?: BanijError } | null)?.banijError;

    return error && typeof error.title === 'string' ? error : null;
}

const ICONS: Record<string, LucideIcon> = {
    package: Package,
    lock: Lock,
    account: ShieldAlert,
    wallet: Wallet,
    search: SearchX,
    time: Clock,
    warning: CircleAlert,
    server: ServerCrash,
};

/**
 * The one place a failed request is explained, on every Banij screen: when
 * the server refuses or fails, this shows what happened, why, what to do,
 * the button that helps and — for a fault on our side — a reference to quote,
 * over the page the person was on, instead of a bare error page.
 *
 * Mounted once beside the toaster (app.tsx). The explanation comes from the
 * server (App\Support\Errors\ErrorPresenter); only a dropped connection, or
 * an answer that did not come from Banij, is worded here.
 */
export default function ErrorDialogHost() {
    const [error, setError] = useState<BanijError | null>(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        rememberInitialPage();

        const offNavigate = router.on('navigate', (event) =>
            remember(event.detail.page.props as Record<string, unknown>),
        );

        const offHttp = router.on('httpException', (event) => {
            const response = event.detail.response as {
                status: number;
                data: unknown;
            };
            const explained = parse(response.data);

            // Locally, an unexplained server error keeps its debug page.
            if (!explained && import.meta.env.DEV && response.status >= 500) {
                return;
            }

            event.preventDefault();
            setCopied(false);
            setError(explained ?? localError('server', response.status));
        });

        const offNetwork = router.on('networkError', (event) => {
            event.preventDefault();
            setCopied(false);
            setError(localError('network', 0));
        });

        return () => {
            offNavigate();
            offHttp();
            offNetwork();
        };
    }, []);

    const close = () => setError(null);

    const act = () => {
        const action = error?.action;

        if (!action) {
            return close();
        }

        if (action.href) {
            close();
            router.visit(action.href);

            return;
        }

        close();

        if (action.key === 'reload') {
            window.location.reload();
        } else {
            router.reload();
        }
    };

    const copy = async () => {
        if (!error?.reference) {
            return;
        }

        try {
            await navigator.clipboard.writeText(error.reference);
            setCopied(true);
        } catch {
            setCopied(false);
        }
    };

    const Icon = ICONS[error?.tone ?? 'server'] ?? CircleAlert;
    const words = error?.labels ?? labels();

    return (
        <Dialog open={error !== null} onOpenChange={(open) => !open && close()}>
            {error && (
                <DialogContent
                    className="gap-0 overflow-hidden p-0 sm:max-w-md"
                    data-error-kind={error.kind}
                >
                    <DialogHeader className="items-center gap-3 px-6 pt-7 pb-4 text-center sm:text-center">
                        <span
                            className={cn(
                                'flex size-12 items-center justify-center rounded-2xl',
                                error.tone === 'server'
                                    ? 'bg-destructive/10 text-destructive'
                                    : 'bg-brand/10 text-brand',
                            )}
                        >
                            <Icon className="size-6" aria-hidden="true" />
                        </span>
                        <DialogTitle className="text-lg leading-snug">
                            {error.title}
                        </DialogTitle>
                        <DialogDescription className="text-sm leading-relaxed">
                            {error.reason}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="px-6 pb-5">
                        <div className="bg-muted/60 rounded-xl px-4 py-3 text-left text-sm">
                            <p className="text-brand mb-0.5 text-xs font-semibold tracking-wide uppercase">
                                {words.solution}
                            </p>
                            <p className="text-foreground leading-relaxed">
                                {error.solution}
                            </p>
                        </div>

                        {error.reference && (
                            <div className="text-muted-foreground mt-3 flex items-center justify-between gap-2 rounded-lg border border-dashed px-3 py-2 text-xs">
                                <span>
                                    {words.reference}:{' '}
                                    <code className="text-foreground font-mono font-semibold select-all">
                                        {error.reference}
                                    </code>
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="h-7 px-2"
                                    onClick={() => void copy()}
                                >
                                    {copied ? (
                                        <Check aria-hidden="true" />
                                    ) : (
                                        <Copy aria-hidden="true" />
                                    )}
                                    {copied ? words.copied : words.copy}
                                </Button>
                            </div>
                        )}
                    </div>

                    <DialogFooter className="bg-muted/30 flex-col-reverse gap-2 border-t px-6 py-4 sm:flex-row sm:justify-end">
                        {error.support && (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => {
                                    close();
                                    router.visit(error.support!.href);
                                }}
                            >
                                {error.support.label}
                            </Button>
                        )}
                        <Button type="button" variant="outline" onClick={close}>
                            {words.close}
                        </Button>
                        {error.action && (
                            <Button type="button" onClick={act}>
                                {error.action.label}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            )}
        </Dialog>
    );
}
