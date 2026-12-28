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
 * To redo a few screens only, name their routes; every other screen keeps
 * exactly the trace it had, and so does every section file:
 *
 *   ONLY=/dashboard,/admin/orders/:order node scripts/trace-skeletons.mjs …
 *
 * A screen with an open part (`/admin/orders/:order`) is reached through the
 * list above it (`/admin/orders`), which is opened on the way but not redone.
 * Name another way in with VIA=/route,…, or the address itself, which no list
 * leads to, with AT=/admin/orders/01…,… . A section file is redone only when
 * named, as `section:<file name>`, along with a screen that shows it.
 *
 * To see which shipped skeletons no longer match their screens, without
 * writing anything, add CHECK=1 (and DUMP=<folder> to keep both traces of
 * each that differs). Every file is checked before it is written:
 * one that would not draw, or a screen changed that was not to be redone,
 * stops the run with nothing written.
 *
 * A screen that now only leads to another, as a website's own address does to
 * its Banij Link, keeps the trace it had until it is named: DROP=/route,….
 *
 * The panels are walked side by side, each with several screens open at once
 * (TABS, 4 as a rule); a slow computer, or a server that answers one at a time,
 * may want fewer.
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
import {
    buildPanel,
    compareTraces,
    guardPanel,
    planOf,
    readPanel,
    screenRoutes,
    screenTrace,
    sectionProblems,
    trimmed,
    writePanel,
} from './lib/skeleton-files.mjs';

const [base, ...signIns] = process.argv.slice(2);
const CHROME =
    process.env.CHROME ??
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const OUT = fileURLToPath(
    new URL('../resources/js/skeletons/', import.meta.url),
);
/** The cookie file of each panel to trace. */
const files = Object.fromEntries(
    signIns.map((signIn) => signIn.split(/=(.*)/s).slice(0, 2)),
);
const listed = (name) => (process.env[name] ?? '').split(',').filter(Boolean);
/** The screens and sections to redo, or nothing for all of them. */
const ONLY = listed('ONLY');
/** Screens to let go of. */
const DROP = listed('DROP');
const TABS = Math.max(1, Number(process.env.TABS ?? 4));
const ONLY_SCREENS = ONLY.filter((name) => !name.startsWith('section:'));
const ONLY_SECTIONS = ONLY.filter((name) => name.startsWith('section:'));
/** Only compare what ships with the screens as they are now. */
const CHECK = process.env.CHECK === '1';
const wanted = (route) => ONLY.length === 0 || ONLY_SCREENS.includes(route);
const sectionWanted = (key) => ONLY.length === 0 || ONLY_SECTIONS.includes(key);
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
const DRAWN_TWICE = new Set(['admin-charts', 'partner-charts', 'new-order']);

/**
 * What opens the windows and side panels that fetch something of their own, or
 * shows a section in its second look, so that they are traced too: a kind of
 * screen, and what to press on it in turn -- the words on a button, or a
 * selector; `type:…` writes in the field pressed last. Tried on the first few
 * screens of that kind, for not every order has a line to allocate. A page
 * shown in another look is put back last, as it is the last look that ships.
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
        // The New order window, then each of its two searches with matches.
        [
            '/orders/storefront',
            [
                '[aria-haspopup=dialog][href]',
                '[data-test=customer-lookup]',
                'type:an',
                '[data-test=product-search]',
            ],
        ],
    ],
    admin: [
        ['/admin/dashboard', PERIOD_PRESSES],
        ['/admin/orders', ['[aria-label^="Quick view of"]']],
        ['/admin/orders/:order', ['[data-test=customer-history]']],
        ['/admin/orders/:order', ['Assign source']],
        ['/admin/content-library/create', ['Select products']],
        ['/admin/content-library/products/:product', ['Download statistics']],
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
    target?.focus();
    target?.click();
    return Boolean(target);
})()`;

const routes = screenRoutes(
    JSON.parse(
        execFileSync(
            'php',
            [
                fileURLToPath(
                    new URL('./lib/screen-routes.php', import.meta.url),
                ),
            ],
            { encoding: 'utf8', maxBuffer: 1 << 26 },
        ),
    ),
);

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

/**
 * Screens opened only on the way to one being redone, never redone
 * themselves: the list above each screen with an open part, and VIA.
 */
const VIA = new Set([
    ...listed('VIA'),
    ...ONLY_SCREENS.flatMap((route) => {
        const parts = route.split('/');

        for (let end = parts.length - 1; end > 1; end--) {
            const above = parts.slice(0, end).join('/');

            if (!above.includes(':') && routes.includes(above)) {
                return [above];
            }
        }

        return [];
    }),
]);
const opened = (route) => wanted(route) || (ONLY.length > 0 && VIA.has(route));

/** The browsers still open, closed with the run however it ends. */
const browsers = new Set();

for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => {
        browsers.forEach((close) => close());
        process.exit(1);
    });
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
            // Every tab is worked in at once, as if each were in front.
            '--disable-renderer-backgrounding',
            '--disable-background-timer-throttling',
            '--disable-backgrounding-occluded-windows',
            'about:blank',
        ],
        { stdio: 'ignore' },
    );
    let closing = false;
    const close = () => {
        closing = true;
        browsers.delete(close);
        chrome.kill('SIGKILL');
        rmSync(profile, { recursive: true, force: true, maxRetries: 5 });
    };
    browsers.add(close);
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
        waiting.get(id)?.resolve(result);
        waiting.delete(id);
    });

    // A headless browser now and then goes away mid-walk. Every question
    // still waiting fails then, so the walk is taken again with a new one
    // rather than waiting for an answer that never comes.
    let gone = false;
    const lost = () =>
        Object.assign(new Error('The browser went away.'), {
            browserLost: true,
        });
    socket.addEventListener('close', () => {
        gone = true;

        if (closing) {
            return;
        }

        for (const { reject } of waiting.values()) {
            reject(lost());
        }

        waiting.clear();
        close();
    });

    const ask = (method, params = {}, sessionId) =>
        new Promise((resolve, reject) => {
            if (gone) {
                reject(lost());

                return;
            }

            waiting.set(++last, { resolve, reject });
            socket.send(
                JSON.stringify({ id: last, method, params, sessionId }),
            );
        });
    /** One more window of this browser: they share what Banij remembers. */
    const tab = async () => {
        const { targetId } = await ask('Target.createTarget', {
            url: 'about:blank',
            newWindow: true,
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

        return { say, run };
    };

    return { tab, close };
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
            const [, step, name] = /^(\\d)\\|(.*)$/.exec(cursor.result.key) ?? [];
            if (step) all[name] = cursor.result.value.trace;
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
            // Blank while its code is on the way, a page only looks quiet.
            `document.readyState + document.querySelectorAll('*').length + (document.querySelector('[data-skeleton], #app:empty') ? ${waited} : '')`,
        );
        still = now === before ? still + 200 : 0;
        before = now;
        await sleep(200);
    }
}

/** `known`: where an earlier walk found the panel's screens (a phone's menu is shut). */
async function walk(panel, cookie, [width, height], known = []) {
    const { start, owns } = PANELS[panel];
    const chrome = await browser();
    const [name, ...value] = cookie.split('=');
    const seen = new Set();
    // Every address with nothing to fill in, as a menu that is shut leads
    // nowhere; the others are found by the links on these.
    const queue = [
        ...listed('AT').filter(owns),
        ...start,
        ...known,
        ...routes.filter(
            (route) =>
                owns(route) &&
                !route.includes(':') &&
                // A route named in ONLY is wanted even where a walk of
                // everything passes it by: the payment page, the mobile check.
                (ONLY_SCREENS.includes(route) ||
                    VIA.has(route) ||
                    !/export|download|login|logout|register|password|\.|two-factor|verify|checkout/.test(
                        route,
                    )),
        ),
    ];
    const addresses = {};
    const leads = {};
    /** The page each route opened: `admin/orders/index`. */
    const pages = {};
    /** Every address seen of each route. */
    const alike = new Map();

    const tabs = await Promise.all(
        Array.from({ length: TABS }, async () => {
            const page = await chrome.tab();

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

            return page;
        }),
    );

    /** Every tab takes the next task there is, until none is left or coming. */
    const share = async (next) => {
        let busy = 0;

        await Promise.all(
            tabs.map(async (page) => {
                for (;;) {
                    const task = next();

                    if (task) {
                        busy++;

                        try {
                            await task(page);
                        } finally {
                            busy--;
                        }
                    } else if (busy > 0) {
                        await sleep(100);
                    } else {
                        return;
                    }
                }
            }),
        );
    };

    const open = async (page, path) => {
        const route = routeOf(path);
        const { errorText, isDownload } =
            (await page.say('Page.navigate', { url: base + path })) ?? {};

        // A file to download opens nothing: the last page is still there.
        if (errorText || isDownload) {
            return;
        }

        await sleep(400);
        await settled(page);

        const here = await page.run(
            `JSON.stringify([location.pathname, [...new Set([...document.querySelectorAll('a[href]')].filter((a) => a.origin === location.origin && !a.download && !a.target).map((a) => a.pathname))], JSON.parse(document.querySelector('script[data-page]')?.textContent || '{}').component ?? null])`,
        );

        if (!here) {
            return;
        }

        const [at, links, component] = JSON.parse(here);

        // A cookie that has run out signs nobody in: every screen would be
        // the sign-in page, and the run would redo nothing while looking done.
        if (/^\/(vendor\/)?login$/.test(at) && !/login/.test(path)) {
            throw new Error(
                `${panel}: the cookie is signed out (${path} went to ${at}). Sign in again; nothing written.`,
            );
        }

        addresses[at] = routeOf(at) ?? at;

        if (component) {
            pages[addresses[at]] = component;
        }

        if (addresses[at] !== route && owns(at)) {
            leads[route] = addresses[at];
        }

        queue.push(...links);

        for (const link of links) {
            const kind = routeOf(link);
            const others = alike.get(kind) ?? [];

            if (kind && !others.includes(link)) {
                alike.set(kind, [...others, link]);
            }
        }
    };

    const pressThrough = async (page, route, presses) => {
        let opened = presses.length === 0;

        for (const path of (alike.get(route) ?? [route]).slice(0, 8)) {
            if (path.includes(':')) {
                break;
            }

            await page.say('Page.navigate', { url: base + path });
            await sleep(400);
            await settled(page);

            for (const what of presses) {
                if (what.startsWith('type:')) {
                    await page.say('Input.insertText', {
                        text: what.slice('type:'.length),
                    });
                    await settled(page);

                    continue;
                }

                // A busy computer may still be drawing what is to be pressed.
                for (let tries = 0; tries < 15; tries++) {
                    opened = await page.run(press(what));

                    if (opened) {
                        break;
                    }

                    await sleep(200);
                }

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
    };

    try {
        await share(() => {
            while (queue.length > 0) {
                const path = queue.shift();
                const route = routeOf(path);

                if (route && !seen.has(route) && owns(path) && opened(route)) {
                    seen.add(route);

                    return (page) => open(page, path);
                }
            }

            return null;
        });

        // A section is redone where it opens, whichever screen that is.
        const presses = OPENED[panel].filter(
            ([route]) => wanted(route) || ONLY_SECTIONS.length > 0,
        );

        await share(() => {
            const next = presses.shift();

            return next ? (page) => pressThrough(page, ...next) : null;
        });

        const remembered = (await tabs[0].run(REMEMBERED)) ?? {};
        console.log(`${panel} at ${width}: opened ${seen.size} addresses`);

        return { remembered, addresses, leads, pages, seen };
    } finally {
        chrome.close();
    }
}

/** A walk, taken again with a new browser if one goes away mid-walk. */
async function walkSurely(...walking) {
    for (let tries = 1; ; tries++) {
        try {
            return await walk(...walking);
        } catch (error) {
            if (!error?.browserLost || tries === 3) {
                throw error;
            }

            console.warn(
                `  the browser went away; walking ${walking[0]} again`,
            );
        }
    }
}

/** What is written at the end, once every file has been checked. */
const writes = [];
const problems = [];
/** What CHECK found: where, and how it differs. */
const differences = [];

const compare = (where, shipped, fresh) => {
    if (!shipped) {
        differences.push([where, 'none shipped']);

        return;
    }

    const { verdict, drift } = compareTraces(shipped, fresh);

    if (process.env.DUMP && verdict !== 'same') {
        writeFileSync(
            join(process.env.DUMP, `${where.replace(/[^\w-]+/g, '_')}.json`),
            JSON.stringify({ shipped, fresh }),
        );
    }

    if (verdict !== 'same') {
        differences.push([
            where,
            verdict === 'layout'
                ? 'other boxes'
                : `text ${drift === null ? 'in other lines' : `up to ${drift.toFixed(2)}em wider or narrower`}`,
        ]);
    }
};

const fileOf = (panel) => `${OUT}panels/${panel}.json`;
const shippedPanel = (panel) =>
    existsSync(fileOf(panel))
        ? readPanel(readFileSync(fileOf(panel), 'utf8'))
        : { routes: [], heads: [], screens: {}, leads: {} };

/**
 * Banij names what it remembers after the addresses that ship with it. Where some
 * came or went since, they are written first: a build that does not know them
 * would file two screens under one name.
 */
const renamed = CHECK
    ? []
    : Object.keys(PANELS).filter((panel) => {
          const own = routes.filter(PANELS[panel].owns);
          const before = shippedPanel(panel);

          if (
              !files[panel] ||
              (own.length === before.routes.length &&
                  own.every((route) => before.routes.includes(route)))
          ) {
              return false;
          }

          const { panel: built } = buildPanel({
              before,
              fresh: {},
              routes: own,
              redo: () => false,
          });
          writeFileSync(fileOf(panel), writePanel(built));

          return true;
      });

if (renamed.length > 0) {
    console.error(
        `The addresses of ${renamed.join(', ')} changed and are written down. Build Banij (npm run build), then run this again.`,
    );
    process.exit(1);
}

/** Every panel is walked at once; what they found is written in one order. */
const walked = Object.fromEntries(
    await Promise.all(
        Object.keys(PANELS)
            .filter((panel) => files[panel])
            .map(async (panel) => {
                const cookie = readFileSync(files[panel], 'utf8').trim();
                const table = await walkSurely(panel, cookie, SIZES.table);
                // The phone's walk needs the addresses that one found.
                const cards = await walkSurely(
                    panel,
                    cookie,
                    SIZES.cards,
                    Object.keys(table.addresses),
                );

                return [panel, { table, cards }];
            }),
    ),
);

for (const [panel, { owns }] of Object.entries(PANELS)) {
    if (!walked[panel]) {
        continue;
    }

    const { table, cards } = walked[panel];
    const at = (walk) =>
        Object.fromEntries(
            Object.entries(walk.remembered).flatMap(([key, trace]) => {
                if (key.startsWith('section:')) {
                    return [[key, trace]];
                }

                // One look of a screen (`?tab=…`): only its first look ships.
                if (key.includes('?')) {
                    return [];
                }

                // Banij files a screen under its kind: `/catalog/:id`.
                const path = Object.keys(walk.addresses).find(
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

                return path ? [[walk.addresses[path], trace]] : [[key, trace]];
            }),
        );
    const [wide, narrow] = [at(table), at(cards)];
    const fresh = {};

    for (const [key, trace] of Object.entries(wide)) {
        if (key.startsWith('section:')) {
            const name = key.slice('section:'.length);
            const path = `${OUT}${name}.json`;

            // Only what is imported somewhere.
            if (!existsSync(path) || !sectionWanted(key)) {
                continue;
            }

            const keep = ({ heads: own, pieces }) => ({
                heads: own,
                pieces: pieces.map(trimmed),
            });
            const section = {
                table: keep(trace),
                ...(DRAWN_TWICE.has(name) && narrow[key]
                    ? { cards: keep(narrow[key]) }
                    : {}),
            };

            if (CHECK) {
                const shipped = JSON.parse(readFileSync(path, 'utf8'));

                for (const kind of Object.keys(section)) {
                    compare(`${key} ${kind}`, shipped[kind], section[kind]);
                }

                continue;
            }

            problems.push(...sectionProblems(section, key));
            writes.push([path, `${JSON.stringify(section)}\n`, `${key}`]);

            continue;
        }

        if (!owns(key)) {
            continue;
        }

        const phone = narrow[key];

        // Seen on a computer only: a list would ship without its cards, so the
        // screen keeps the outline it has.
        if (!phone) {
            console.log(
                `  not remembered on a phone, left as it was: ${key} (run it again with ONLY=${key})`,
            );

            continue;
        }

        fresh[key] = {
            table: trace,
            ...(planOf(phone) !== planOf(trace) ? { cards: phone } : {}),
        };
    }

    const before = shippedPanel(panel);

    if (CHECK) {
        for (const [key, screen] of Object.entries(fresh)) {
            if (!wanted(key)) {
                continue;
            }

            for (const kind of ['table', 'cards']) {
                const shipped =
                    screenTrace(before, key, kind) ??
                    (kind === 'cards' ? screenTrace(before, key) : null);
                const taken =
                    screen[kind] ?? (kind === 'cards' ? screen.table : null);

                if (
                    taken &&
                    (kind === 'table' ||
                        screen.cards ||
                        before.screens[key]?.cards)
                ) {
                    compare(`${key} ${kind}`, shipped, taken);
                }
            }
        }

        console.log(
            `${panel}: compared ${Object.keys(fresh).filter(wanted).length} screens`,
        );

        continue;
    }

    // An address that goes back to wherever one was (an export with nothing
    // to export) leads somewhere else each time, so both walks must agree.
    const leads = Object.fromEntries(
        Object.entries(table.leads).filter(
            ([from, to]) => cards.leads[from] === to,
        ),
    );
    const { panel: built, report } = buildPanel({
        before: {
            ...before,
            leads: Object.fromEntries(
                Object.entries(before.leads).filter(
                    ([from]) => !table.seen.has(from),
                ),
            ),
        },
        fresh,
        routes: routes.filter(owns),
        redo: wanted,
        leads,
        pages: table.pages,
        drop: DROP,
    });

    problems.push(
        ...guardPanel(before, built, report).map(
            (problem) => `${panel}: ${problem}`,
        ),
    );
    writes.push([
        fileOf(panel),
        writePanel(built),
        `${panel}: ${Object.keys(built.screens).length} screens (${report.redone.length} redone, ${report.added.length} new, ${report.kept.length} kept, ${report.dropped.length} dropped)`,
    ]);

    for (const [label, keys] of Object.entries({
        redone: report.redone,
        new: report.added,
        dropped: report.dropped,
        'not an address of Banij': report.strange,
    })) {
        if (keys.length > 0 && keys.length <= 40) {
            console.log(`  ${label}: ${keys.join(' ')}`);
        }
    }
}

if (CHECK) {
    for (const [where, how] of differences) {
        console.log(`  differs  ${where}: ${how}`);
    }

    console.log(
        differences.length === 0
            ? 'Every skeleton compared matches its screen.'
            : `${differences.length} skeleton(s) differ from their screens.`,
    );
    process.exit(differences.length === 0 ? 0 : 1);
}

if (problems.length > 0) {
    console.error('Nothing written. These files would not be whole:');

    for (const problem of problems) {
        console.error(`  ${problem}`);
    }

    process.exit(1);
}

for (const [path, text, summary] of writes) {
    writeFileSync(path, text);
    console.log(`${summary}, ${Math.round(text.length / 1024)} KB`);
}
