#!/usr/bin/env node
/**
 * Traces the skeletons that ship with Banij.
 *
 * Every browser traces the screens it shows and draws their skeletons from that
 * (resources/js/lib/skeleton). What it has not shown yet comes from the files
 * this writes: it opens every screen of every panel in a real browser, on a
 * phone and on a computer, and keeps what Banij itself remembered of them. Run
 * it on a copy of Banij with demo data, after a change of design; a screen it
 * could not reach keeps the trace it had.
 *
 *   node scripts/trace-skeletons.mjs http://localhost:8006 \
 *       partner=<cookie file> admin=<cookie file> vendor=<cookie file>
 *
 * To redo a few screens only, name their routes; every other trace is kept:
 *
 *   ONLY=/dashboard,/admin/dashboard node scripts/trace-skeletons.mjs …
 *
 * The onboarding steps are only shown to an account still being set up, each
 * at its own stage: trace them after the whole partner panel, with ONLY and the
 * cookie of an account at that stage, so they are not traced as an active
 * account sees them.
 *
 * A cookie file holds `name=value` of a signed-in session. Nothing on a screen
 * is written down but class names and sizes, so the files hold nobody's data.
 */
import { execFileSync, spawn } from 'node:child_process';
import {
    existsSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gunzipSync, gzipSync } from 'node:zlib';

const [base, ...signIns] = process.argv.slice(2);
const CHROME =
    process.env.CHROME ??
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const OUT = fileURLToPath(
    new URL('../resources/js/skeletons/', import.meta.url),
);
/** The routes to redo, or nothing for all of them. */
const ONLY = (process.env.ONLY ?? '').split(',').filter(Boolean);
const wanted = (route) => ONLY.length === 0 || ONLY.includes(route);
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/** Where each panel starts, and which addresses are its own. */
const PANELS = {
    partner: {
        start: ['/dashboard'],
        owns: (path) => !/^\/(admin|vendor)(\/|$)/.test(path),
    },
    admin: {
        start: ['/admin/dashboard'],
        owns: (path) => /^\/admin(\/|$)/.test(path),
    },
    vendor: {
        start: ['/vendor/dashboard'],
        owns: (path) => /^\/vendor(\/|$)/.test(path),
    },
};

const SIZES = { table: [1440, 900], cards: [390, 844] };

/** Sections a script draws differently on a phone, not only the stylesheet. */
const DRAWN_TWICE = new Set(['admin-charts', 'partner-charts']);

/**
 * What opens the windows and side panels that fetch something of their own, or
 * shows a section in its second look, so that they are traced too: a kind of
 * screen, and what to press on it in turn -- the words on a button, or a
 * selector. Tried on the first few screens of that kind, for not every order has
 * a line to allocate. A page shown in another look is put back last, as it is
 * the last look that ships.
 */
/** A period compared, through the dashboards' picker, and back to all time. */
const PERIOD_PRESSES = [
    '[data-test=period-trigger]',
    '[data-period=last_30_days]',
    'Apply',
    '[data-test=period-trigger]',
    '[data-period=all_time]',
    'Apply',
];

const OPENED = {
    partner: [
        // The dashboards' cards are a line taller with a period compared.
        ['/dashboard', PERIOD_PRESSES],
        ['/orders', ['[aria-label^="Quick view of"]']],
        ['/orders/storefront/:order', ['[data-test=customer-history]']],
        ['/my-products', ['History']],
    ],
    admin: [
        ['/admin/dashboard', PERIOD_PRESSES],
        ['/admin/orders', ['[aria-label^="Quick view of"]']],
        ['/admin/orders/:order', ['[data-test=customer-history]']],
        ['/admin/orders/:order', ['Assign source']],
        ['/admin/content-library/create', ['Select products']],
        [
            '/admin/catalog/products/:product/edit',
            ['Vendors', 'Assign to Vendor', 'Choose vendor'],
        ],
        ['/admin/catalog/products/trash', ['Force Delete']],
        ['/admin/suppliers/create', []],
        ['/admin/delivery-settings?tab=areas', []],
    ],
    vendor: [['/vendor/dashboard', PERIOD_PRESSES]],
};

const press = (what) => `(() => {
    const what = ${JSON.stringify(what)};
    const target = /^[[.#]/.test(what)
        ? document.querySelector(what)
        : [...document.querySelectorAll('button, [role=tab], [role=menuitem]')].findLast((button) => button.textContent.trim() === what && !button.disabled);
    target?.scrollIntoView({ block: 'center' });
    target?.click();
    return Boolean(target);
})()`;

const routes = JSON.parse(
    execFileSync('php', ['artisan', 'route:list', '--method=GET', '--json'], {
        encoding: 'utf8',
        maxBuffer: 1 << 26,
    }),
)
    // `/admin/{path}` only sends old bookmarks on. Kept, it would claim every page
    // added since the last run as its own.
    .filter(({ name }) => !name?.startsWith('legacy.'))
    .map(({ uri }) => `/${uri}`.replace(/^\/\/$/, '/'))
    .filter((uri) => !/^\/(api|_|storage|up$|horizon|docs)/.test(uri))
    .map((uri) => uri.replace(/\{(\w+)\??\}/g, ':$1'));

/** The route an address belongs to: the one with the fewest open parts. */
function routeOf(path) {
    const parts = path.split('/');

    return routes
        .filter((route) => {
            const wanted = route.split('/');

            return (
                wanted.length === parts.length &&
                wanted.every((part, i) => part[0] === ':' || part === parts[i])
            );
        })
        .sort((a, b) => a.split(':').length - b.split(':').length)[0];
}

async function browser() {
    const profile = mkdtempSync(join(tmpdir(), 'banij-skeletons-'));
    const port = 9500 + Math.floor(Math.random() * 30000);
    const chrome = spawn(
        CHROME,
        [
            '--headless=new',
            `--remote-debugging-port=${port}`,
            `--user-data-dir=${profile}`,
            '--no-first-run',
            '--hide-scrollbars',
            '--disk-cache-size=1',
            'about:blank',
        ],
        { stdio: 'ignore' },
    );
    const close = () => {
        chrome.kill('SIGKILL');
        rmSync(profile, { recursive: true, force: true, maxRetries: 5 });
    };
    let address;

    for (let tries = 0; tries < 80 && !address; tries++) {
        address = await fetch(`http://127.0.0.1:${port}/json/version`)
            .then((answer) => answer.json())
            .then((answer) => answer.webSocketDebuggerUrl)
            .catch(() => sleep(250));
    }

    const socket = new WebSocket(address);
    await new Promise((resolve) => socket.addEventListener('open', resolve));

    const waiting = new Map();
    let last = 0;
    socket.addEventListener('message', ({ data }) => {
        const { id, result } = JSON.parse(data);
        waiting.get(id)?.(result);
        waiting.delete(id);
    });

    const ask = (method, params = {}, sessionId) =>
        new Promise((resolve) => {
            waiting.set(++last, resolve);
            socket.send(
                JSON.stringify({ id: last, method, params, sessionId }),
            );
        });
    const { targetId } = await ask('Target.createTarget', {
        url: 'about:blank',
    });
    const { sessionId } = await ask('Target.attachToTarget', {
        targetId,
        flatten: true,
    });
    const say = (method, params) => ask(method, params, sessionId);
    const run = async (expression) =>
        (
            await say('Runtime.evaluate', {
                expression,
                returnByValue: true,
                awaitPromise: true,
            })
        )?.result?.value;

    await say('Page.enable');
    await say('Network.enable');

    return { say, run, close };
}

/** Everything Banij has remembered in this browser so far. */
const REMEMBERED = `new Promise((resolve) => {
    const open = indexedDB.open('banij-skeletons');
    open.onerror = () => resolve({});
    open.onsuccess = () => {
        const all = {};
        if (!open.result.objectStoreNames.contains('traces')) { resolve(all); return; }
        const cursor = open.result.transaction('traces').objectStore('traces').openCursor();
        cursor.onsuccess = () => {
            if (!cursor.result) { open.result.close(); resolve(all); return; }
            all[cursor.result.key.replace(/^\\d\\|/, '')] = cursor.result.value;
            cursor.result.continue();
        };
    };
})`;

/** Until nothing on the page has changed for a while, and Banij has traced it. */
async function settled(page, quiet = 1600) {
    let before = '';
    let still = 0;

    for (let waited = 0; waited < 14000 && still < quiet; waited += 200) {
        const now = await page.run(
            `document.readyState + document.querySelectorAll('*').length + (document.querySelector('[data-skeleton]') ? waited : '')`.replace(
                'waited',
                String(waited),
            ),
        );
        still = now === before ? still + 200 : 0;
        before = now;
        await sleep(200);
    }
}

/** `known`: where an earlier walk found the panel's screens (a phone's menu is shut). */
async function walk(panel, cookie, [width, height], known = []) {
    const { start, owns } = PANELS[panel];
    const page = await browser();
    const [name, ...value] = cookie.split('=');
    const seen = new Set();
    // Every address with nothing to fill in, as a menu that is shut leads
    // nowhere; the others are found by the links on these.
    const queue = [
        ...start,
        ...known,
        ...routes.filter(
            (route) =>
                owns(route) &&
                !route.includes(':') &&
                // A route named in ONLY is wanted even where a walk of
                // everything passes it by: the payment page, the mobile check.
                (ONLY.includes(route) ||
                    !/export|download|login|logout|register|password|\.|two-factor|verify|checkout/.test(
                        route,
                    )),
        ),
    ];
    const addresses = {};
    /** Every address seen of each route. */
    const alike = new Map();

    await page.say('Network.setCookie', {
        name,
        value: value.join('='),
        url: base,
    });
    await page.say('Emulation.setDeviceMetricsOverride', {
        width,
        height,
        deviceScaleFactor: 1,
        mobile: width < 700,
    });

    while (queue.length > 0) {
        const path = queue.shift();
        const route = routeOf(path);

        if (!route || seen.has(route) || !owns(path) || !wanted(route)) {
            continue;
        }

        seen.add(route);
        await page.say('Page.navigate', { url: base + path });
        await sleep(400);
        await settled(page);

        const here = await page.run(
            `JSON.stringify([location.pathname, [...new Set([...document.querySelectorAll('a[href]')].filter((a) => a.origin === location.origin && !a.download && !a.target).map((a) => a.pathname))]])`,
        );

        if (!here) {
            continue;
        }

        const [at, links] = JSON.parse(here);
        addresses[at] = routeOf(at) ?? at;
        queue.push(...links);

        for (const link of links) {
            const kind = routeOf(link);
            const others = alike.get(kind) ?? [];

            if (kind && !others.includes(link)) {
                alike.set(kind, [...others, link]);
            }
        }
    }

    for (const [route, presses] of OPENED[panel]) {
        if (!wanted(route)) {
            continue;
        }

        let opened = presses.length === 0;

        for (const path of (alike.get(route) ?? [route]).slice(0, 8)) {
            if (path.includes(':')) {
                break;
            }

            await page.say('Page.navigate', { url: base + path });
            await sleep(400);
            await settled(page);

            for (const what of presses) {
                opened = await page.run(press(what));

                if (!opened) {
                    break;
                }

                await settled(page);
            }

            if (opened) {
                break;
            }
        }

        if (!opened) {
            console.warn(
                `  nothing to press for ${presses.join(', then ')} on ${route}`,
            );
        }
    }

    const remembered = (await page.run(REMEMBERED)) ?? {};
    page.close();
    console.log(`${panel} at ${width}: opened ${seen.size} addresses`);

    return { remembered, addresses };
}

/**
 * One page of a list at most: all of it, as the widest row decides how wide the
 * columns are; the rest of a longer list is never in view at once.
 */
const MOST_ALIKE = 25;

function trimmed(piece) {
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

/** The same trace, its heads numbered in `heads`. */
function shared({ heads: own, pieces }, heads, known) {
    const number = (index) => {
        const head = own[index];

        if (!known.has(head)) {
            known.set(head, heads.push(head) - 1);
        }

        return known.get(head);
    };
    const move = (piece) =>
        typeof piece === 'string'
            ? piece
            : [number(piece[0]), ...piece.slice(1).map(move)];

    return pieces.map(trimmed).map(move);
}

/** Which boxes are in which, whatever is written in them. */
function plan({ heads, pieces }) {
    const write = (piece) =>
        typeof piece === 'string'
            ? ''
            : `${heads[piece[0]].replace(/ sk-[a-z]/g, '').replace(/ style="[^"]*"/, '')}(${piece.slice(1).map(write).join('')})`;

    return pieces.map(write).join('');
}

const files = Object.fromEntries(
    signIns.map((signIn) => signIn.split(/=(.*)/s).slice(0, 2)),
);

for (const [panel, { owns }] of Object.entries(PANELS)) {
    if (!files[panel]) {
        continue;
    }

    const cookie = readFileSync(files[panel], 'utf8').trim();
    const table = await walk(panel, cookie, SIZES.table);
    const cards = await walk(
        panel,
        cookie,
        SIZES.cards,
        Object.keys(table.addresses),
    );
    const at = (walked) =>
        Object.fromEntries(
            Object.entries(walked.remembered).flatMap(([key, trace]) => {
                if (key.startsWith('section:')) {
                    return [[key, trace]];
                }

                // Banij files a screen under its kind: `/catalog/:id`.
                const path = Object.keys(walked.addresses).find(
                    (address) =>
                        address === key ||
                        (routeOf(address) ?? '').replace(/:\w+/g, ':id') ===
                            key ||
                        address
                            .split('/')
                            .map((part) =>
                                /^([0-9A-Za-z]{26}|\d+|[0-9a-f]{8}-[0-9a-f-]{27})$/.test(
                                    part,
                                )
                                    ? ':id'
                                    : part,
                            )
                            .join('/') === key,
                );

                return path
                    ? [[walked.addresses[path], trace]]
                    : [[key, trace]];
            }),
        );
    const [wide, narrow] = [at(table), at(cards)];
    const heads = [];
    const known = new Map();
    const screens = {};

    for (const [key, trace] of Object.entries(wide)) {
        if (key.startsWith('section:')) {
            const name = key.slice('section:'.length);

            // Only what is imported somewhere.
            if (!existsSync(`${OUT}${name}.json`)) {
                continue;
            }

            const keep = ({ heads: own, pieces }) => ({
                heads: own,
                pieces: pieces.map(trimmed),
            });

            writeFileSync(
                `${OUT}${name}.json`,
                `${JSON.stringify({
                    table: keep(trace),
                    ...(DRAWN_TWICE.has(name) && narrow[key]
                        ? { cards: keep(narrow[key]) }
                        : {}),
                })}\n`,
            );

            continue;
        }

        if (!owns(key)) {
            continue;
        }

        const phone = narrow[key];

        screens[key] = {
            table: shared(trace, heads, known),
            ...(phone && plan(phone) !== plan(trace)
                ? { cards: shared(phone, heads, known) }
                : {}),
        };
    }

    const file = `${OUT}panels/${panel}.json`;
    const before = existsSync(file)
        ? JSON.parse(
              gunzipSync(
                  Buffer.from(
                      JSON.parse(readFileSync(file, 'utf8')).gzip,
                      'base64',
                  ),
              ),
          )
        : { heads: [], screens: {} };

    for (const [key, { table: rows, cards: deck }] of Object.entries(
        before.screens,
    )) {
        if (!screens[key] && routes.includes(key)) {
            const again = (pieces) =>
                shared({ heads: before.heads, pieces }, heads, known);

            screens[key] = {
                table: again(rows),
                ...(deck ? { cards: again(deck) } : {}),
            };
        }
    }

    const written = JSON.stringify({
        routes: routes.filter(owns),
        heads,
        screens: Object.fromEntries(
            Object.entries(screens).sort(([a], [b]) => a.localeCompare(b)),
        ),
    });

    writeFileSync(
        file,
        `${JSON.stringify({ gzip: gzipSync(written, { level: 9 }).toString('base64') })}\n`,
    );
    console.log(
        `${panel}: ${Object.keys(screens).length} screens, ${Math.round(readFileSync(file).length / 1024)} KB`,
    );
}
