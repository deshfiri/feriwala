#!/usr/bin/env node
/**
 * Moves through Banij the way people do -- menu clicks and links, never a
 * full load -- and reports every page that threw, went white, landed
 * elsewhere, or opened without its skeleton.
 *
 * A page opened directly, or loaded again, draws no skeleton at all: on
 * 2026-12-26 every admin page opened from the menu went white while each one
 * opened directly was fine. Run this before every pull request that changes a
 * screen, on a copy with demo data, with a cookie file per panel (`name=value`
 * of a signed-in session):
 *
 *   node scripts/check-clicks.mjs http://localhost:8006 \
 *       admin=<cookie file> partner=<cookie file> vendor=<cookie file>
 *
 * Every visit is slowed past the skeleton's patience, so each one draws its
 * skeleton. --width=390 checks a phone. OUT=<file> keeps the findings as JSON.
 * It exits with 1 when a page threw or went white.
 */
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [base, ...rest] = process.argv.slice(2);
const width = Number(
    rest.find((a) => a.startsWith('--width='))?.slice(8) ?? 1440,
);
const signIns = rest.filter((a) => !a.startsWith('--'));
const START = {
    admin: '/admin/dashboard',
    partner: '/dashboard',
    vendor: '/vendor/dashboard',
};
const CHROME =
    process.env.CHROME ??
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function browser() {
    const profile = mkdtempSync(join(tmpdir(), 'banij-click-'));
    const port = 9500 + Math.floor(Math.random() * 30000);
    const chrome = spawn(
        CHROME,
        [
            '--headless=new',
            `--remote-debugging-port=${port}`,
            `--user-data-dir=${profile}`,
            '--no-first-run',
            '--hide-scrollbars',
            'about:blank',
        ],
        { stdio: 'ignore' },
    );
    let address;
    for (let i = 0; i < 80 && !address; i++) {
        address = await fetch(`http://127.0.0.1:${port}/json/version`)
            .then((a) => a.json())
            .then((a) => a.webSocketDebuggerUrl)
            .catch(() => sleep(250));
    }
    const socket = new WebSocket(address);
    await new Promise((r) => socket.addEventListener('open', r));
    const waiting = new Map();
    const errors = [];
    let last = 0;
    socket.addEventListener('message', ({ data }) => {
        const m = JSON.parse(data);
        if (m.id) {
            waiting.get(m.id)?.(m.result);
            waiting.delete(m.id);
            return;
        }
        if (m.method === 'Runtime.exceptionThrown') {
            errors.push(
                m.params.exceptionDetails.exception?.description?.split(
                    '\n',
                )[0] ?? m.params.exceptionDetails.text,
            );
        }
        if (
            m.method === 'Runtime.consoleAPICalled' &&
            m.params.type === 'error'
        ) {
            errors.push(
                `console: ${m.params.args
                    .map((a) => a.value ?? a.description ?? '')
                    .join(' ')
                    .slice(0, 200)}`,
            );
        }
    });
    const ask = (method, params = {}, sessionId) =>
        new Promise((r) => {
            waiting.set(++last, r);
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
    await say('Runtime.enable');
    return {
        say,
        run,
        errors,
        close: () => {
            chrome.kill('SIGKILL');
            rmSync(profile, { recursive: true, force: true, maxRetries: 5 });
        },
    };
}

/** Unfolds every section of the menu, so every page in it can be clicked. */
const UNFOLD = `(async () => {
    // On a phone the menu is a sheet, opened by its button in the top bar.
    if (!document.querySelector('[data-sidebar=sidebar] a[href]')) {
        [...document.querySelectorAll('[data-sidebar=trigger]')].find((b) => b.offsetParent !== null)?.click();
        await new Promise((r) => setTimeout(r, 600));
    }
    for (let round = 0; round < 4; round++) {
        const shut = [...document.querySelectorAll('[data-sidebar=sidebar] [aria-expanded=false]')];
        if (shut.length === 0) break;
        shut.forEach((b) => b.click());
        await new Promise((r) => setTimeout(r, 400));
    }
    return [...new Set([...document.querySelectorAll('[data-sidebar=sidebar] a[href]')].filter((a) => a.origin === location.origin).map((a) => a.pathname))];
})()`;

/** Clicks the link to a path and notes whether a skeleton showed on the way. */
const CLICK = (path, where) => `(() => {
    const link = [...document.querySelectorAll('${where} a[href]')].find((a) => a.origin === location.origin && a.pathname === ${JSON.stringify(path)});
    if (!link) return false;
    window.__sawSkeleton = false;
    const watch = new MutationObserver(() => { if (document.querySelector('[data-skeleton]')) window.__sawSkeleton = true; });
    watch.observe(document.body, { childList: true, subtree: true });
    window.__watch?.disconnect(); window.__watch = watch;
    link.click();
    return true;
})()`;

const STATE = `JSON.stringify({ at: location.pathname, text: (document.querySelector('main') ?? document.querySelector('#app'))?.innerText.trim().length ?? 0, app: document.querySelector('#app')?.children.length ?? 0, skeleton: window.__sawSkeleton === true })`;

async function arrive(page, path) {
    for (let waited = 0; waited < 12000; waited += 200) {
        await sleep(200);
        const s = JSON.parse(await page.run(STATE));
        if (
            s.at === path &&
            s.text > 0 &&
            !(await page.run(
                `Boolean(document.querySelector('[data-skeleton]'))`,
            ))
        ) {
            await sleep(300);
            return JSON.parse(await page.run(STATE));
        }
    }
    return JSON.parse(await page.run(STATE));
}

const report = [];
for (const signIn of signIns) {
    const [panel, file] = signIn.split('=');
    const cookie = readFileSync(file, 'utf8').trim();
    const [name, ...value] = cookie.split('=');
    const page = await browser();
    await page.say('Network.enable');
    await page.say('Network.setCookie', {
        name,
        value: value.join('='),
        url: base,
    });
    // Slow enough that every visit waits past the skeleton's patience (150-400ms).
    await page.say('Network.emulateNetworkConditions', {
        offline: false,
        latency: 700,
        downloadThroughput: -1,
        uploadThroughput: -1,
    });
    await page.say('Emulation.setDeviceMetricsOverride', {
        width,
        height: 900,
        deviceScaleFactor: 1,
        mobile: width < 700,
    });
    await page.say('Page.navigate', { url: base + START[panel] });
    await sleep(2500);
    // Let the panel's shipped skeletons arrive, as they do after a page is done.
    await sleep(2000);
    const menu = await page.run(UNFOLD);
    let pages = 0;
    for (const path of menu) {
        // The page it is on already: a click there goes nowhere.
        if (path === (await page.run('location.pathname'))) {
            continue;
        }

        await page.run(UNFOLD);
        page.errors.length = 0;
        if (!(await page.run(CLICK(path, '[data-sidebar=sidebar]')))) {
            report.push([panel, path, 'menu link not found']);
            continue;
        }
        const s = await arrive(page, path);
        pages++;
        const problems = [
            ...(s.at !== path ? [`landed on ${s.at}`] : []),
            ...(s.text === 0 || s.app === 0 ? ['WHITE / EMPTY PAGE'] : []),
            ...(!s.skeleton ? ['no skeleton shown'] : []),
            ...page.errors.map((e) => `error: ${e}`),
        ];
        if (problems.length) report.push([panel, path, problems.join('; ')]);
        // One detail page from each list, by its first link in the page.
        const detail = await page.run(
            `(() => { const a = [...document.querySelectorAll('main a[href]')].find((a) => a.origin === location.origin && a.pathname.startsWith(location.pathname + '/') && /[0-9A-Z]{20,}|\\/[0-9]+(\\/|$)|-[a-z0-9]+$/i.test(a.pathname.slice(location.pathname.length))); return a?.pathname ?? null; })()`,
        );
        if (detail) {
            page.errors.length = 0;
            await page.run(CLICK(detail, 'main'));
            const d = await arrive(page, detail);
            pages++;
            const dp = [
                ...(d.at !== detail ? [`landed on ${d.at}`] : []),
                ...(d.text === 0 || d.app === 0 ? ['WHITE / EMPTY PAGE'] : []),
                ...(!d.skeleton ? ['no skeleton shown'] : []),
                ...page.errors.map((e) => `error: ${e}`),
            ];
            if (dp.length)
                report.push([panel, `${detail} (from ${path})`, dp.join('; ')]);
        }
    }
    console.log(
        `${panel} at ${width}: ${menu.length} menu pages, ${pages} visits`,
    );
    page.close();
}
for (const [panel, path, what] of report)
    console.log(`  ${panel} ${path}: ${what}`);
writeFileSync(process.env.OUT ?? '/dev/null', JSON.stringify(report, null, 1));
console.log(
    report.length === 0 ? 'All clean.' : `${report.length} finding(s).`,
);
process.exit(report.some(([, , what]) => /error:|WHITE/.test(what)) ? 1 : 0);
