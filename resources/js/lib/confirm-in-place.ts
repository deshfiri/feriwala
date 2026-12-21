import {
    HttpCancelledError,
    HttpResponseError,
    XhrHttpClient,
} from '@inertiajs/core';
import type { HttpRequestConfig, HttpResponse } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';

/** Offered with a request, and answered with whose password it is (App\Support\Security\ConfirmInPlace). */
const HEADER = 'X-Confirm-In-Place';
const LOCKED = 423;

export type Whose = 'user' | 'supplier';

/** The screen that asks: what was answered, and a way to take the question back. */
export type Question = { answer: Promise<boolean>; close: () => void };

type Step = (event: PopStateEvent) => void;

let ask: ((whose: Whose) => Question) | null = null;
let step: Step | null = null;
let open: (Question & { waiting: number }) | null = null;

/** What the page on screen was sent, for the logo of the one drawn over it. */
let shown: { branding?: { logo_url?: string | null }; name?: string } = {};

export const shownProps = () => shown;

/** The addresses being fetched because the pointer is near their link, by visit. */
const ahead = new Map<string, string>();

/**
 * The screen says it is there, and is the one asked through until it is not.
 *
 * @param onStep hears of a step in the browser's history before anybody else.
 */
export function confirmThrough(
    asker: (whose: Whose) => Question,
    onStep: Step | null = null,
): () => void {
    ask = asker;
    step = onStep;

    return () => {
        if (ask === asker) {
            ask = null;
            step = null;
        }
    };
}

function whoseWasAsked(error: unknown): Whose | null {
    if (
        !(error instanceof HttpResponseError) ||
        error.response.status !== LOCKED
    ) {
        return null;
    }

    const whose = error.response.headers[HEADER.toLowerCase()];

    return whose === 'user' || whose === 'supplier' ? whose : null;
}

/**
 * One question however many requests wait for its answer. A request that is
 * given up, because its page was left, stops waiting; the last one to go takes
 * the question with it.
 */
function confirmed(
    whose: Whose,
    asker: (whose: Whose) => Question,
    signal?: AbortSignal,
): Promise<boolean> {
    if (open === null) {
        const mine = { ...asker(whose), waiting: 0 };

        open = mine;
        void mine.answer.then(() => {
            if (open === mine) {
                open = null;
            }
        });
    }

    const question = open;
    question.waiting += 1;

    return new Promise((resolve) => {
        const leave = () => {
            question.waiting -= 1;
            resolve(false);

            if (question.waiting === 0) {
                question.close();
            }
        };

        signal?.addEventListener('abort', leave, { once: true });
        void question.answer.then((yes) => {
            signal?.removeEventListener('abort', leave);
            resolve(yes);
        });
    });
}

/**
 * Sends every request of the app. One that needs a password or passkey first
 * waits while the person is asked, with the page they were on kept behind, and
 * is then sent again exactly as it was: the form, its files and its callbacks
 * never know. Turned down, it is a request that was cancelled, and the page is
 * as it was.
 *
 * The first try never reached the action it was for, so nothing happens twice.
 */
export class ConfirmingHttpClient extends XhrHttpClient {
    protected async doRequest(
        config: HttpRequestConfig,
    ): Promise<HttpResponse> {
        const asker = ask;

        // Nobody asked for what is only fetched ahead. Its `Purpose` header does
        // not say so: Inertia leaves it on the link, for the click that follows.
        if (asker === null || [...ahead.values()].includes(config.url)) {
            return super.doRequest(config);
        }

        const request = {
            ...config,
            headers: { ...config.headers, [HEADER]: '1' },
        };

        try {
            return await super.doRequest(request);
        } catch (error) {
            const whose = whoseWasAsked(error);

            if (whose === null) {
                throw error;
            }

            const yes = await confirmed(whose, asker, config.signal);

            if (!yes || config.signal?.aborted) {
                throw new HttpCancelledError('Not confirmed', config.url);
            }

            return super.doRequest(request);
        }
    }
}

/**
 * Called before anything else listens for steps in the browser's history: they
 * are told in the order they asked, and Inertia would drop the request that is
 * waiting and open its page afresh.
 *
 * @param behind pages that need confirming to open. They are not fetched while
 * the pointer is only near their link: the answer would be the question.
 */
export function startConfirmingInPlace(behind: string[]): void {
    http.setClient(new ConfirmingHttpClient());

    if (typeof window !== 'undefined') {
        window.addEventListener('popstate', (event) => step?.(event));
    }

    router.on('before', ({ detail: { visit } }) =>
        visit.prefetch && behind.includes(visit.url.pathname)
            ? false
            : undefined,
    );
    router.on('navigate', ({ detail: { page } }) => {
        shown = page.props as typeof shown;
    });
    router.on('prefetching', ({ detail: { visit } }) => {
        ahead.set(visit.id, visit.url.href.split('#')[0]);
    });
    router.on('finish', ({ detail: { visit } }) => {
        ahead.delete(visit.id);
    });
}
