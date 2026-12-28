import type { Trace } from '@/lib/skeleton/trace';

/**
 * Remembers what each screen looks like, to draw it while it loads.
 *
 * A screen is traced after it has rendered ({@see useTraceScreens}) and kept in
 * this browser, by the kind of screen it is (`/admin/orders/:id`) and by how wide
 * the window was: a table is a list of cards on a phone. A screen this browser
 * has not shown yet comes from the traces shipped with Banij, one file a panel,
 * fetched when the browser has nothing else to do.
 *
 * A trace holds sizes and class names only, so nothing of anybody's is kept.
 */

const DATABASE = 'banij-skeletons';
const STORE = 'traces';
/**
 * Changed when the way a trace is written changes, or when screens change so
 * much that a remembered trace would draw the wrong page until it is visited
 * again: the old ones are dropped. 2: the dashboards were laid out anew
 * (2026-12-18). 3: onboarding was laid out anew, with the progress bar on every
 * step, and every panel traced again (2026-12-23). 4: a trace is kept with the
 * print of the shipped one ({@see Kept}), which from now on drops an old one by
 * itself (2026-12-28).
 */
const VERSION = 4;
const KEPT_AT_HAND = 120;

const WIDTHS = [640, 768, 1024, 1280, 1536];

/** The width the window is at, as the stylesheet counts them: 0 to 5. */
export function widthStep(width = window.innerWidth): number {
    return WIDTHS.filter((from) => width >= from).length;
}

/** Below this step a table is a list of cards, so the two never stand in for each other. */
const TABLES_FROM = 2;

const ID_SEGMENT = /^([0-9A-Za-z]{26}|\d+|[0-9a-f]{8}-[0-9a-f-]{27})$/;

/** The panels' addresses, from the shipped traces: `/catalog/:product`, in parts. */
let routes: string[][] = [];

/** The most exact ones first, so `/catalog/mine` is never taken for a product. */
export function knowRoutes(written: string[]): void {
    const open = (route: string[]) =>
        route.filter((part) => part.startsWith(':')).length;

    routes = written
        .map((route) => route.split('/'))
        .sort((one, other) => open(one) - open(other));
}

/** The route an address belongs to, as it is written, where it is known. */
function routeOf(pathname: string): string | null {
    const parts = pathname.split('/');
    const route = routes.find(
        (wanted) =>
            wanted.length === parts.length &&
            wanted.every(
                (part, index) => part.startsWith(':') || part === parts[index],
            ),
    );

    return route ? route.join('/') : null;
}

/**
 * The kind of screen at an address: "/admin/orders/01J…/edit" and
 * "/catalog/soft-pillow" are "/admin/orders/:id/edit" and "/catalog/:id". A name
 * is told from a page by the routes, which may not be here yet; an id always.
 */
export function patternOf(pathname: string): string {
    const path = pathname.length > 1 ? pathname.replace(/\/$/, '') : pathname;

    return (routeOf(path) ?? path)
        .split('/')
        .map((part) =>
            part.startsWith(':') || ID_SEGMENT.test(part) ? ':id' : part,
        )
        .join('/');
}

/**
 * What in an address chooses the look a page opens in: a tab, a module. Two of
 * them are two screens to the eye, so each is remembered for itself.
 */
const LOOKS = ['tab', 'module', 'view'];
const LOOK = /^[a-z][a-z_-]{0,40}$/;

/** The screen at an address: its kind, and the look it opens in where it says. */
export function screenOf(url: URL): string {
    const looks = LOOKS.flatMap((name) => {
        const value = url.searchParams.get(name);

        return value !== null && LOOK.test(value) ? [`${name}=${value}`] : [];
    });

    return `${patternOf(url.pathname)}${looks.length > 0 ? `?${looks.join('&')}` : ''}`;
}

/** Whether an address narrows its page down: a search, a filter, a later page. */
const narrowed = (url: URL) =>
    Array.from(url.searchParams.keys()).some((name) => !LOOKS.includes(name));

/**
 * A trace as it is kept. `print` is that of the trace shipped for the same
 * screen at the time: once Banij ships another one, the screen was drawn anew,
 * and what is remembered of it is of the old one.
 */
type Kept = { trace: Trace; print?: string };

const atHand = new Map<string, Kept>();

function keepAtHand(key: string, kept: Kept): void {
    atHand.delete(key);
    atHand.set(key, kept);

    if (atHand.size > KEPT_AT_HAND) {
        atHand.delete(atHand.keys().next().value as string);
    }
}

let opened: Promise<IDBDatabase | null> | undefined;

function database(): Promise<IDBDatabase | null> {
    opened ??= new Promise((resolve) => {
        if (typeof indexedDB === 'undefined') {
            resolve(null);

            return;
        }

        try {
            const request = indexedDB.open(DATABASE, VERSION);

            request.onupgradeneeded = () => {
                const { result } = request;

                if (result.objectStoreNames.contains(STORE)) {
                    result.deleteObjectStore(STORE);
                }

                result.createObjectStore(STORE);
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => resolve(null);
            request.onblocked = () => resolve(null);
        } catch {
            // A private window may refuse: the shipped traces still serve.
            resolve(null);
        }
    });

    return opened;
}

async function read<Value>(key: string): Promise<Value | null> {
    const store = await database();

    if (store === null) {
        return null;
    }

    return new Promise((resolve) => {
        try {
            const request = store
                .transaction(STORE)
                .objectStore(STORE)
                .get(key);

            request.onsuccess = () =>
                resolve((request.result as Value | undefined) ?? null);
            request.onerror = () => resolve(null);
        } catch {
            resolve(null);
        }
    });
}

async function write(key: string, value: Kept | string): Promise<void> {
    const store = await database();

    try {
        const transaction = store?.transaction(STORE, 'readwrite');

        if (!transaction) {
            return;
        }

        // A disk that is full answers later, not with an exception: that
        // answer is taken here too, so it is never an error on the page.
        const quiet = (event: Event) => event.preventDefault();
        transaction.onerror = quiet;
        transaction.onabort = quiet;
        transaction.objectStore(STORE).put(value, key).onerror = quiet;
    } catch {
        // Full or refused: it is remembered for this visit only.
    }
}

/** The steps a trace may be taken from, the window's own first. */
function steps(step: number): number[] {
    return [0, 1, 2, 3, 4, 5]
        .filter((other) => other < TABLES_FROM === step < TABLES_FROM)
        .sort((one, other) => Math.abs(one - step) - Math.abs(other - step));
}

/** A late section is remembered beside the screens, under a name of its own. */
export const sectionKey = (name: string) => `section:${name}`;

const keyOf = (name: string, step: number) => `${step}|${name}`;

/** Remember how `name` -- a screen, or a section -- looks at this width. */
export function remember(name: string, trace: Trace, print?: string): void {
    const key = keyOf(name, widthStep());
    const kept = { trace, print };

    keepAtHand(key, kept);
    void write(key, kept);
}

/** Whether what is kept is of the screen as Banij ships it now, as far as is known. */
const current = ({ print }: Kept, now?: string) =>
    print === undefined || now === undefined || print === now;

/** What is known of `name` without waiting. */
export function recall(name: string, print?: string): Trace | null {
    for (const step of steps(widthStep())) {
        const kept = atHand.get(keyOf(name, step));

        if (kept && current(kept, print)) {
            return kept.trace;
        }
    }

    return null;
}

/** What is known of `name`, looked up where it is not at hand. */
async function lookUp(name: string, print?: string): Promise<Trace | null> {
    const known = recall(name, print);

    if (known) {
        return known;
    }

    for (const step of steps(widthStep())) {
        const key = keyOf(name, step);
        const kept = await read<Kept>(key);

        if (kept && current(kept, print)) {
            keepAtHand(key, kept);

            return kept.trace;
        }
    }

    return null;
}

type Shipped = {
    /** Every address of the panel, written `/admin/orders/:order`. */
    routes: string[];
    heads: string[];
    /**
     * By route. `cards` is the screen on a phone, where that is drawn
     * differently rather than only laid out differently.
     */
    screens: Record<
        string,
        { cards?: Trace['pieces']; table?: Trace['pieces'] }
    >;
    /** A few letters that change when a screen's trace does, by route. */
    prints?: Record<string, string>;
    /** Addresses that only lead to another: `/settings` to `/settings/profile`. */
    leads?: Record<string, string>;
    /** The page each address opens (`admin/orders/index`), by route. */
    pages?: Record<string, string>;
};

/** As the files hold it: much of a trace repeats, so it is kept a tenth its size. */
type Packed = { gzip: string };
type ShippedFile = () => Promise<{ default: Shipped | Packed }>;

async function unpacked(file: Shipped | Packed): Promise<Shipped> {
    if (!('gzip' in file)) {
        return file;
    }

    const bytes = Uint8Array.from(atob(file.gzip), (character) =>
        character.charCodeAt(0),
    );
    const { body } = new Response(bytes);
    const stream = body!.pipeThrough(new DecompressionStream('gzip'));

    return (await new Response(stream).json()) as Shipped;
}

const panels: Record<string, ShippedFile> = {};

/** Registered by `./shipped`, so a test never loads them. */
export function shipWith(files: Record<string, ShippedFile>): void {
    Object.assign(panels, files);
}

const arrived = new Map<string, Shipped>();

export function panelOf(pathname: string): string {
    if (pathname === '/admin' || pathname.startsWith('/admin/')) {
        return 'admin';
    }

    return pathname === '/vendor' || pathname.startsWith('/vendor/')
        ? 'vendor'
        : 'partner';
}

const fetching = new Map<string, Promise<void>>();

/** Fetch the traces shipped for a panel, once, however many ask for them. */
export function fetchShipped(panel: string): Promise<void> {
    const under = fetching.get(panel);

    if (under) {
        return under;
    }

    const now = bringShipped(panel).finally(() => fetching.delete(panel));
    fetching.set(panel, now);

    return now;
}

async function bringShipped(panel: string): Promise<void> {
    const load = panels[panel];

    if (arrived.has(panel) || load === undefined) {
        return;
    }

    try {
        const shipped = await unpacked((await load()).default);

        arrived.set(panel, shipped);
        knowRoutes(Array.from(arrived.values()).flatMap((each) => each.routes));
    } catch {
        // Offline, or a browser that cannot unpack it: what it shows itself
        // is remembered all the same.
    }
}

/** The shipped file a screen's address is in, and its route there. */
function shippedAt(pathname: string): [Shipped | undefined, string] {
    return [arrived.get(panelOf(pathname)), routeOf(pathname) ?? pathname];
}

function shippedFor(pathname: string): Trace | null {
    const [shipped, route] = shippedAt(pathname);
    const screen =
        shipped?.screens[route] ??
        shipped?.screens[shipped.leads?.[route] ?? ''];
    const pieces =
        widthStep() < TABLES_FROM
            ? (screen?.cards ?? screen?.table)
            : screen?.table;

    return shipped && pieces ? { heads: shipped.heads, pieces } : null;
}

/** The page the address opens, where the shipped file knows it. */
export function pageAt(pathname: string): string | null {
    const [shipped, route] = shippedAt(pathname);

    return (
        shipped?.pages?.[route] ??
        shipped?.pages?.[shipped.leads?.[route] ?? ''] ??
        null
    );
}

function printFor(pathname: string): string | undefined {
    const [shipped, route] = shippedAt(pathname);

    return (
        shipped?.prints?.[route] ??
        shipped?.prints?.[shipped.leads?.[route] ?? '']
    );
}

/**
 * Remember the screen at `url` as it looks now: this very page for a while, and
 * its kind for the next one like it.
 *
 * A list searched, filtered or turned to a later page is not how its kind looks
 * -- often it is empty, or down to one row -- so it stands for its kind only
 * until the list itself has been seen.
 */
export async function rememberScreen(url: URL, trace: Trace): Promise<void> {
    keepAtHand(keyOf(url.pathname + url.search, widthStep()), { trace });

    // The routes come with it, and they tell a name in an address from a page.
    await fetchShipped(panelOf(url.pathname));

    const name = screenOf(url);
    const print = printFor(url.pathname);

    if (narrowed(url) && (await lookUp(name, print)) !== null) {
        return;
    }

    remember(name, trace, print);
}

const leadKey = (pattern: string) => `lead|${pattern}`;
const leads = new Map<string, string>();

/**
 * An address may only lead to another: `/admin/websites/:id` opens the Banij
 * Link. Its skeleton is then that of the page it leads to, so where the last one
 * of its kind led is remembered too.
 */
export function rememberLead(asked: URL, opened: URL): void {
    const [from, to] = [patternOf(asked.pathname), screenOf(opened)];

    if (to.split('?')[0] === from) {
        if (leads.has(from)) {
            leads.set(from, from);
            void write(leadKey(from), from);
        }

        return;
    }

    if (leads.get(from) !== to) {
        leads.set(from, to);
        void write(leadKey(from), to);
    }
}

async function leadOf(pattern: string): Promise<string | null> {
    if (!leads.has(pattern)) {
        leads.set(pattern, (await read<string>(leadKey(pattern))) ?? pattern);
    }

    const lead = leads.get(pattern);

    return lead === undefined || lead === pattern ? null : lead;
}

/**
 * What a screen may be kept as -- where its address leads, itself in its look,
 * itself in any -- and the print it must have.
 */
function namesOf(url: URL, lead: string | null): [Set<string>, string?] {
    return [
        new Set([
            ...(lead === null ? [] : [lead]),
            screenOf(url),
            patternOf(url.pathname),
        ]),
        lead === null ? printFor(url.pathname) : undefined,
    ];
}

/**
 * The trace for the screen at `url`: that very page as it was a moment ago, or
 * the last one of its kind this browser showed, or the one shipped for it.
 * Null when nothing is known -- and then nothing is drawn, rather than a guess.
 */
export async function traceFor(url: URL): Promise<Trace | null> {
    const asIs = recall(url.pathname + url.search);

    if (asIs) {
        return asIs;
    }

    const [names, print] = namesOf(url, await leadOf(patternOf(url.pathname)));

    for (const name of names) {
        const trace = await lookUp(name, print);

        if (trace) {
            return trace;
        }
    }

    // Already here as a rule; not yet when somebody is quick, or goes from one
    // panel's pages to a page all of them share.
    await fetchShipped(panelOf(url.pathname));

    return shippedFor(url.pathname);
}

/**
 * The same this instant, from what is at hand. The browser's own storage may be
 * busy for longer than the page takes, on a slow device above all, and then no
 * skeleton was drawn at all (2026-12-28).
 */
export function traceAtHand(url: URL): Trace | null {
    const pattern = patternOf(url.pathname);
    const lead = leads.get(pattern);
    const [names, print] = namesOf(
        url,
        lead === undefined || lead === pattern ? null : lead,
    );

    for (const name of [url.pathname + url.search, ...names]) {
        const trace = recall(name, print);

        if (trace) {
            return trace;
        }
    }

    return shippedFor(url.pathname);
}

/**
 * Bring every late section this browser knows to hand: a section's skeleton is
 * drawn in the same breath as its page, with no time left to look it up.
 */
export async function bringSectionsToHand(): Promise<void> {
    const store = await database();

    if (store === null) {
        return;
    }

    try {
        const request = store
            .transaction(STORE)
            .objectStore(STORE)
            .openCursor(
                IDBKeyRange.bound(
                    keyOf(sectionKey(''), widthStep()),
                    keyOf(sectionKey('\uffff'), widthStep()),
                ),
            );

        request.onsuccess = () => {
            const cursor = request.result;

            if (cursor) {
                const key = cursor.key as string;

                if (!atHand.has(key)) {
                    keepAtHand(key, cursor.value as Kept);
                }

                cursor.continue();
            }
        };
    } catch {
        // They are drawn as shipped.
    }
}

/** For tests. */
export function forgetAll(): void {
    atHand.clear();
    arrived.clear();
    leads.clear();
    routes = [];
}
