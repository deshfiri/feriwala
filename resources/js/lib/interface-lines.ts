import type { TranslationTree } from '@/types';

/** Stands in a page's props for the lines kept here. */
const KEPT = 'kept';

let lines: TranslationTree = {};

const isTree = (value: unknown): value is TranslationTree =>
    typeof value === 'object' && value !== null;

/**
 * Every line of the interface, out of the props of the page that brought them and
 * kept here for all of them.
 *
 * They are sent once (`InterfaceLines.php`) and Inertia then carries them from page
 * to page, but it also writes each page into the browser's history, props and all:
 * 13,000 lines copied on every click, which a phone could be seen waiting for.
 *
 * What is left in their place tells Inertia they are still here, so it goes on
 * telling the server not to send them.
 */
export function keepLines<Page extends { props?: Record<string, unknown> }>(
    page: Page,
): Page {
    const sent = page.props?.translations;

    if (!isTree(sent)) {
        return page;
    }

    lines = sent;

    return { ...page, props: { ...page.props, translations: KEPT } };
}

/** The lines of a page: its own where it still holds them, as on the server. */
export function linesOf(
    props: Record<string, unknown> | undefined,
): TranslationTree {
    return isTree(props?.translations) ? props.translations : lines;
}

/** An answer of Banij's as it arrives, before Inertia reads it. */
export function keepLinesOfResponse<Response extends { data: unknown }>(
    response: Response,
): Response {
    const { data } = response;

    if (typeof data !== 'string' || !data.includes('"translations":{')) {
        return response;
    }

    try {
        return {
            ...response,
            data: JSON.stringify(keepLines(JSON.parse(data))),
        };
    } catch {
        // Not a page: whoever asked for it knows what to do with it.
        return response;
    }
}
