import { router } from '@inertiajs/react';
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
import { linesOf } from '@/lib/interface-lines';
import { openAgain, watchPageLoads, type FailedLoad } from '@/lib/page-loads';
import { cn } from '@/lib/utils';
import type { BanijError } from '@/types/errors';

/*
 * The words for errors the server never saw (the connection dropped, or a
 * proxy answered instead of Banij), in the person's language: the interface's
 * own lines, kept in one place for every page; English if there are none yet.
 */
type ErrorTranslations = {
    labels?: Record<string, string>;
    actions?: Record<string, string>;
    kinds?: Record<string, { title: string; reason: string; solution: string }>;
};

const errorLines = (): ErrorTranslations =>
    (linesOf(undefined).errors as ErrorTranslations | undefined) ?? {};

const FALLBACK = {
    labels: {
        close: 'Close',
        solution: 'What you can do',
        reference: 'Error reference',
        copy: 'Copy',
        copied: 'Copied',
        retry: 'Try again',
        reload: 'Refresh page',
        code: 'Error :status',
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
        errorLines().kinds?.[kind] ??
        FALLBACK.kinds[kind as keyof typeof FALLBACK.kinds] ??
        FALLBACK.kinds.server
    );
}

function labels(): Record<string, string> {
    return { ...FALLBACK.labels, ...errorLines().labels };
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
            label: errorLines().actions?.retry ?? labels().retry,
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

/**
 * The one place a failed request is explained, on every Banij screen: when
 * the server refuses or fails, this shows what happened, why, what to do,
 * the button that helps and — for a fault on our side — a reference to quote,
 * over the page the person was on, instead of a bare error page.
 *
 * Mounted once beside the toaster (app.tsx). The explanation comes from the
 * server (App\Support\Errors\ErrorPresenter); only a dropped connection, or
 * an answer that did not come from Banij, is worded here.
 *
 * "Try again" opens the page that was asked for ({@see watchPageLoads}), not the
 * one still showing behind the pop-up.
 */
export default function ErrorDialogHost() {
    const [error, setError] = useState<BanijError | null>(null);
    const [copied, setCopied] = useState(false);
    const [failed, setFailed] = useState<FailedLoad | null>(null);

    useEffect(() => {
        const loads = watchPageLoads((failure) => {
            setCopied(false);
            setFailed(failure);
            setError(localError('network', 0));
        });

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
            setFailed({ page: loads.asked(), fileMissing: false });
            setError(explained ?? localError('server', response.status));
        });

        return () => {
            offHttp();
            loads.stop();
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
            openAgain(failed ?? { page: null, fileMissing: false });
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

    const words = error?.labels ?? labels();

    return (
        <Dialog open={error !== null} onOpenChange={(open) => !open && close()}>
            {error && (
                <DialogContent
                    className="gap-0 overflow-hidden p-0 sm:max-w-md"
                    data-error-kind={error.kind}
                >
                    {/* The kind of problem in colour along the top — never an icon. */}
                    <span
                        aria-hidden="true"
                        className={cn(
                            'block h-1 w-full',
                            error.tone === 'server'
                                ? 'bg-destructive'
                                : 'bg-brand',
                        )}
                    />
                    <DialogHeader className="gap-0 px-5 pt-5 pb-1 text-left sm:px-6 sm:pt-6 sm:text-left">
                        {error.status > 0 && (
                            <span
                                data-test="error-code"
                                className="bg-muted text-muted-foreground mb-3 inline-flex h-6 w-fit items-center rounded-full px-2.5 text-xs font-medium tabular-nums"
                            >
                                {(words.code ?? 'Error :status').replace(
                                    ':status',
                                    String(error.status),
                                )}
                            </span>
                        )}
                        <DialogTitle className="text-lg leading-snug font-semibold text-balance">
                            {error.title}
                        </DialogTitle>
                        <DialogDescription className="text-muted-foreground mt-2 text-sm leading-relaxed text-pretty">
                            {error.reason}
                        </DialogDescription>
                        <p className="text-foreground mt-1.5 text-sm leading-relaxed font-medium text-pretty">
                            {error.solution}
                        </p>
                    </DialogHeader>

                    {error.reference ? (
                        <div className="px-5 pt-4 pb-5 sm:px-6">
                            <div className="flex items-center gap-2 rounded-lg border border-dashed py-1 ps-3 pe-1 text-sm">
                                <span className="text-muted-foreground">
                                    {words.reference}
                                </span>
                                <code className="text-foreground font-mono font-semibold select-all">
                                    {error.reference}
                                </code>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="ms-auto h-7 px-2"
                                    onClick={() => void copy()}
                                >
                                    {copied ? words.copied : words.copy}
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <div className="h-5" />
                    )}

                    <DialogFooter className="flex-col-reverse gap-2 border-t px-5 py-3 sm:flex-row sm:items-center sm:px-6">
                        {error.support && (
                            <Button
                                type="button"
                                variant="link"
                                className="text-muted-foreground hover:text-foreground px-0 underline underline-offset-3 sm:me-auto"
                                onClick={() => {
                                    close();
                                    router.visit(error.support!.href);
                                }}
                            >
                                {error.support.label}
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            className={cn(!error.support && 'sm:ms-auto')}
                            onClick={close}
                        >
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
