/**
 * Reading, building and checking the skeleton files Banij ships
 * (resources/js/skeletons). Used by scripts/trace-skeletons.mjs, and tested
 * on its own, so a file that would take pages down is refused before it is
 * written rather than found on live.
 *
 * A panel file holds every screen of one panel: `routes`, one shared list of
 * element `heads`, and `screens` whose pieces name those heads by number. On
 * 2026-12-26 a file went live with its heads lost (merged by hand), every
 * piece named an element the file did not have, and every admin page opened
 * from the menu went white. Building and checking it here is what stops that.
 */
import { createHash } from 'node:crypto';
import { gunzipSync, gzipSync } from 'node:zlib';

/**
 * One page of a list at most: all of it, as the widest row decides how wide the
 * columns are; the rest of a longer list is never in view at once.
 */
export const MOST_ALIKE = 25;

/** A piece with long fractions rounded and over-long runs of alike rows cut. */
export function trimmed(piece) {
    if (typeof piece === 'string') {
        return piece.replace(/\d+\.\d{3,}/g, (number) =>
            String(Math.round(number * 100) / 100),
        );
    }

    const [head, ...inside] = piece;
    const alike = new Map();

    return [
        head,
        ...inside
            .filter((child) => {
                if (typeof child === 'string') {
                    return true;
                }

                const count = (alike.get(child[0]) ?? 0) + 1;
                alike.set(child[0], count);

                return count <= MOST_ALIKE;
            })
            .map(trimmed),
    ];
}

/** A part that may only be one of a few words: `design|home|details`. */
const WORDS_ONLY = /^\(?([a-z][a-z0-9_-]*(?:\|[a-z][a-z0-9_-]*)+)\)?$/;

/** More words than this are a list of things, not the parts of a screen. */
const MOST_WORDS = 16;

/**
 * The addresses skeletons are kept by, from Banij's routes
 * (scripts/lib/screen-routes.php): `/admin/orders/:order`.
 *
 * Where an open part may only be one of a few words, each word is a screen of
 * its own: a website's `settings/design` and `settings/social` look nothing
 * alike. Kept as one `settings/:section`, every one of them was drawn as the
 * last one seen (2026-12-28).
 */
export function screenRoutes(routes) {
    const written = routes
        // `/admin/{path}` only sends old bookmarks on. Kept, it would claim every
        // page added since the last run as its own.
        .filter(({ name }) => !name?.startsWith('legacy.'))
        .flatMap(({ uri, wheres = {} }) =>
            `/${uri}`
                .replace(/^\/\/$/, '/')
                .split('/')
                .reduce(
                    (addresses, part) => {
                        const open = /^\{(\w+)(?::\w+)?\??\}$/.exec(part)?.[1];
                        const words =
                            open &&
                            WORDS_ONLY.exec(wheres[open] ?? '')?.[1].split('|');
                        const parts =
                            words && words.length <= MOST_WORDS
                                ? words
                                : [open ? `:${open}` : part];

                        return addresses.flatMap((address) =>
                            parts.map((each) => [...address, each]),
                        );
                    },
                    [[]],
                )
                .map((parts) => parts.join('/') || '/'),
        )
        .filter((uri) => !/^\/(api|_|storage|up$|horizon|docs)/.test(uri));

    return [...new Set(written)];
}

/** A few letters that change when what a screen's skeleton draws does. */
export function printOf(heads, screen) {
    const hash = createHash('sha1');

    for (const kind of ['table', 'cards']) {
        hash.update(screen[kind] ? expanded(heads, screen[kind]) : '-');
    }

    return hash.digest('base64url').slice(0, 7);
}

/** A panel file's contents, from its text. */
export function readPanel(text) {
    const outer = JSON.parse(text);

    if (typeof outer.gzip !== 'string') {
        throw new Error('A panel file holds one gzip field.');
    }

    return JSON.parse(gunzipSync(Buffer.from(outer.gzip, 'base64')).toString());
}

/** The text of a panel file. */
export function writePanel(panel) {
    return `${JSON.stringify({
        gzip: gzipSync(JSON.stringify(panel), { level: 9 }).toString('base64'),
    })}\n`;
}

/** What is wrong with the pieces of one trace, against its heads. */
function piecesProblems(pieces, heads, where) {
    if (!Array.isArray(pieces)) {
        return [`${where}: pieces are not a list`];
    }

    let missing = 0;
    let malformed = 0;
    const walk = (piece) => {
        if (typeof piece === 'string') {
            return;
        }

        if (!Array.isArray(piece) || !Number.isInteger(piece[0])) {
            malformed++;

            return;
        }

        if (typeof heads[piece[0]] !== 'string') {
            missing++;
        }

        piece.slice(1).forEach(walk);
    };

    pieces.forEach(walk);

    return [
        ...(missing > 0
            ? [`${where}: ${missing} piece(s) name an element the file lacks`]
            : []),
        ...(malformed > 0 ? [`${where}: ${malformed} malformed piece(s)`] : []),
    ];
}

/** Everything that would stop a panel file from drawing its screens. */
export function panelProblems(panel) {
    if (!panel || typeof panel !== 'object') {
        return ['the file holds no panel'];
    }

    const { routes, heads, screens, prints = {}, leads = {} } = panel;
    const problems = [];

    if (!Array.isArray(routes)) {
        problems.push('routes are not a list');
    }

    if (
        !Array.isArray(heads) ||
        heads.some((head) => typeof head !== 'string')
    ) {
        return [...problems, 'heads are not a list of elements'];
    }

    if (!screens || typeof screens !== 'object') {
        return [...problems, 'screens are missing'];
    }

    const keys = Object.keys(screens);

    if (keys.length > 0 && heads.length === 0) {
        problems.push(
            `${keys.length} screens but no elements: the heads were lost`,
        );
    }

    for (const [from, to] of Object.entries(leads)) {
        if (!screens[to]) {
            problems.push(`${from}: leads to ${to}, which has no skeleton`);
        }
    }

    for (const key of keys) {
        const screen = screens[key];

        if (typeof prints[key] !== 'string') {
            problems.push(`${key}: no print`);
        }

        if (!screen || !Array.isArray(screen.table)) {
            problems.push(`${key}: no computer trace`);

            continue;
        }

        for (const [kind, pieces] of Object.entries(screen)) {
            problems.push(...piecesProblems(pieces, heads, `${key} ${kind}`));
        }
    }

    return problems;
}

/** Everything that would stop a section file from drawing. */
export function sectionProblems(section, name = 'section') {
    if (!section || typeof section !== 'object' || !section.table) {
        return [`${name}: no computer trace`];
    }

    return Object.entries(section).flatMap(([kind, trace]) =>
        !trace || !Array.isArray(trace.heads)
            ? [`${name} ${kind}: heads are not a list`]
            : piecesProblems(trace.pieces, trace.heads, `${name} ${kind}`),
    );
}

/**
 * A trace written out with its elements in place of their numbers: two
 * traces draw the same skeleton exactly when these are equal, however their
 * heads are numbered.
 */
export function expanded(heads, pieces) {
    const open = (piece) =>
        typeof piece === 'string'
            ? piece
            : [heads[piece[0]], ...piece.slice(1).map(open)];

    return JSON.stringify(pieces.map(open));
}

/** Which boxes are in which, whatever is written in them or how wide. */
export function planOf({ heads, pieces }) {
    const write = (piece) =>
        typeof piece === 'string'
            ? ''
            : `${heads[piece[0]].replace(/ sk-[a-z]/g, '').replace(/ style="[^"]*"/, '')}(${piece.slice(1).map(write).join('')})`;

    return pieces.map(write).join('');
}

/** Every width written in a trace's lines of text, in order. */
function widthsOf(pieces) {
    const widths = [];
    const walk = (piece) => {
        if (typeof piece === 'string') {
            for (const number of piece.match(/\d+(?:\.\d+)?/g) ?? []) {
                widths.push(Number(number));
            }

            return;
        }

        piece.slice(1).forEach(walk);
    };

    pieces.forEach(walk);

    return widths;
}

/**
 * How two traces of one screen differ: `same`, `text` (the same boxes, words
 * of another width, by up to `drift` em) or `layout` (other boxes).
 */
/**
 * The boxes of a trace as they are drawn: a picture's own size, which its
 * classes override, is left out, since one demo thumbnail comes back larger
 * than another on the next visit.
 */
function drawnPlanOf(trace) {
    return planOf(trace).replace(
        /\b(canvas|img)( [^(]*?) width="\d+" height="\d+"/g,
        '$1$2',
    );
}

export function compareTraces(shipped, taken) {
    // Compared as it would ship: rounded, and long lists cut short.
    const fresh = { heads: taken.heads, pieces: taken.pieces.map(trimmed) };

    if (drawnPlanOf(shipped) !== drawnPlanOf(fresh)) {
        return { verdict: 'layout', drift: null };
    }

    const [a, b] = [widthsOf(shipped.pieces), widthsOf(fresh.pieces)];

    if (a.length !== b.length) {
        return { verdict: 'text', drift: null };
    }

    const drift = a.reduce(
        (most, width, i) => Math.max(most, Math.abs(width - b[i])),
        0,
    );

    return { verdict: drift <= 0.05 ? 'same' : 'text', drift };
}

/** A panel's screen as a trace of its own: its heads and its pieces. */
export function screenTrace(panel, key, kind = 'table') {
    const pieces = panel.screens[key]?.[kind];

    return pieces ? { heads: panel.heads, pieces } : null;
}

/**
 * A panel file built from fresh traces and the file it replaces.
 *
 * - `fresh`: screen key → `{ table, cards? }`, each a trace with heads of its
 *   own, as a browser remembered it.
 * - `redo(key)`: whether a fresh trace may replace that screen. A screen not
 *   to be redone keeps exactly the trace it had, even when a fresh one was
 *   taken on the way to another screen.
 * - A screen whose route is gone is dropped, and so is one named in `drop`; one
 *   nobody reached keeps its trace.
 * - `leads`: addresses that only led to another one. One with a screen of its
 *   own is left out: it leads elsewhere now and then only.
 * - `pages`: which page each address opened, so its code is fetched along with
 *   its data.
 *
 * Heads are numbered afresh, in the order of the sorted screens, so the same
 * traces always give the same file.
 */
export function buildPanel({
    before,
    fresh,
    routes,
    redo,
    leads = {},
    pages = {},
    drop = [],
}) {
    const heads = [];
    const known = new Map();
    const number = (head) => {
        if (!known.has(head)) {
            known.set(head, heads.push(head) - 1);
        }

        return known.get(head);
    };
    const renumber = (own, pieces, trim) => {
        const move = (piece) =>
            typeof piece === 'string'
                ? piece
                : [number(own[piece[0]]), ...piece.slice(1).map(move)];

        return (trim ? pieces.map(trimmed) : pieces).map(move);
    };

    const report = {
        redone: [],
        added: [],
        kept: [],
        dropped: [],
        /** Traced under an address Banij does not have: never written. */
        strange: [],
    };
    const chosen = {};

    for (const [key, screen] of Object.entries(fresh)) {
        if (!redo(key) || drop.includes(key)) {
            continue;
        }

        if (!routes.includes(key)) {
            report.strange.push(key);

            continue;
        }

        chosen[key] = { own: true, screen };
        (before.screens[key] ? report.redone : report.added).push(key);
    }

    for (const [key, screen] of Object.entries(before.screens)) {
        if (chosen[key]) {
            continue;
        }

        if (!routes.includes(key) || drop.includes(key)) {
            report.dropped.push(key);

            continue;
        }

        chosen[key] = { own: false, screen };
        report.kept.push(key);
    }

    const screens = {};

    for (const key of Object.keys(chosen).sort((a, b) => a.localeCompare(b))) {
        const { own, screen } = chosen[key];

        screens[key] = Object.fromEntries(
            Object.entries(screen).map(([kind, trace]) => [
                kind,
                own
                    ? renumber(trace.heads, trace.pieces, true)
                    : renumber(before.heads, trace, false),
            ]),
        );
    }

    for (const list of Object.values(report)) {
        list.sort((a, b) => a.localeCompare(b));
    }

    const prints = Object.fromEntries(
        Object.entries(screens).map(([key, screen]) => [
            key,
            printOf(heads, screen),
        ]),
    );
    const leading = Object.fromEntries(
        Object.entries({ ...before.leads, ...leads })
            .filter(
                ([from, to]) =>
                    routes.includes(from) && !screens[from] && screens[to],
            )
            .sort(([a], [b]) => a.localeCompare(b)),
    );

    const opening = Object.fromEntries(
        Object.entries({ ...before.pages, ...pages })
            .filter(([route]) => routes.includes(route))
            .sort(([a], [b]) => a.localeCompare(b)),
    );

    return {
        panel: {
            routes,
            heads,
            screens,
            prints,
            leads: leading,
            pages: opening,
        },
        report,
    };
}

/**
 * Why a built panel must not be written, if it must not: it would not draw,
 * a screen that was to be kept changed, or screens went missing that were not
 * dropped with their route.
 */
export function guardPanel(before, after, report) {
    const problems = panelProblems(after);
    const redone = new Set([...report.redone, ...report.added]);
    const dropped = new Set(report.dropped);

    for (const key of Object.keys(before.screens)) {
        if (dropped.has(key)) {
            continue;
        }

        if (!after.screens[key]) {
            problems.push(`${key}: lost`);

            continue;
        }

        if (redone.has(key)) {
            continue;
        }

        for (const kind of new Set([
            ...Object.keys(before.screens[key]),
            ...Object.keys(after.screens[key]),
        ])) {
            const [was, is] = [
                before.screens[key][kind],
                after.screens[key][kind],
            ];

            if (
                !was ||
                !is ||
                expanded(before.heads, was) !== expanded(after.heads, is)
            ) {
                problems.push(
                    `${key} ${kind}: changed, but was not to be redone`,
                );
            }
        }
    }

    return problems;
}
