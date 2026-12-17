// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { watchPageLoads } from '@/lib/page-loads';

vi.mock('@inertiajs/react', () => ({
    router: { on: () => () => undefined },
}));

const BUILD = 'https://hub.test/build/';
const OURS = `${BUILD}assets/login.js`;
/** What Cloudflare adds to every live page, and ad blockers refuse. */
const CLOUDFLARE = 'https://static.cloudflareinsights.com/beacon.min.js/v1';

/** The page's own small script, as the browser is sent it. */
const script = readFileSync(
    'resources/views/partials/page-not-loaded.blade.php',
    'utf8',
)
    .split('<script>')[1]
    .split('</script>')[0]
    .replace(
        /@js\(\[.*\]\)/,
        JSON.stringify({ title: 'No connection', reason: '', retry: 'Again' }),
    )
    .replace("@js(asset('build').'/')", JSON.stringify(BUILD));

describe('the script that asks again for a page that did not load', () => {
    const reload = vi.fn();
    let listening: AbortController;

    /** A page just opened: a new document, in the same tab. */
    const open = () => {
        listening?.abort();
        listening = new AbortController();
        document.body.replaceChildren();
        delete document.documentElement.dataset.ready;
        delete document.documentElement.dataset.askedAgain;

        // The browser's own `location` cannot be watched, so the script gets one that can.
        // oxlint-disable-next-line typescript/no-implied-eval
        new Function('location', 'addEventListener', script)(
            { href: 'https://hub.test/login', reload },
            (name: string, listener: EventListener, capture = false) =>
                window.addEventListener(name, listener, {
                    capture,
                    signal: listening.signal,
                }),
        );
    };
    const fail = (src: string) => {
        const element = document.createElement('script');
        element.type = 'a-test';
        element.src = src;
        document.body.append(element);
        element.dispatchEvent(new Event('error'));
    };
    const banijRuns = () => watchPageLoads(() => undefined).stop();
    const told = () => document.getElementById('page-not-loaded') !== null;

    beforeEach(() => {
        sessionStorage.clear();
        reload.mockClear();
        open();
    });

    afterEach(() => listening.abort());

    it('leaves a script alone that is not Banij’s', () => {
        fail(CLOUDFLARE);
        fail('https://hub.test/cdn-cgi/challenge-platform/scripts/main.js');

        expect(reload).not.toHaveBeenCalled();
        expect(told()).toBe(false);
    });

    it('asks once for a page whose own file is missing, then says so', () => {
        fail(OURS);
        expect(reload).toHaveBeenCalledTimes(1);

        open();
        fail(OURS);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(told()).toBe(true);
    });

    it('never asks without end when Banij starts while the page is leaving', () => {
        let asked: number;

        // As a browser does it: the next page opens only when one was asked for.
        do {
            asked = reload.mock.calls.length;
            open();
            fail(OURS);
            banijRuns();
        } while (reload.mock.calls.length > asked && asked < 5);

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('may ask again another time, once the page did load', () => {
        fail(OURS);
        open();
        banijRuns();
        open();
        fail(OURS);

        expect(reload).toHaveBeenCalledTimes(2);
    });
});
