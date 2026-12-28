import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
    buildPanel,
    compareTraces,
    expanded,
    guardPanel,
    panelProblems,
    printOf,
    readPanel,
    screenRoutes,
    sectionProblems,
    trimmed,
    writePanel,
} from './skeleton-files.mjs';

/*
 * The tracer builds every skeleton file through these, and refuses to write
 * one they find broken. On 2026-12-26 a hand-merged panel file lost its
 * heads and every admin page opened from the menu went white.
 */

const PANELS = join(process.cwd(), 'resources/js/skeletons/panels');

const before = {
    routes: ['/a', '/b', '/c'],
    heads: ['div class="x"', 'span class="y"', 'p class="z"'],
    screens: {
        '/a': { table: [[0, [1, '2.5 3']]] },
        '/b': { table: [[2, '4']], cards: [[0, [2, '1']]] },
        '/c': { table: [[1, '7']] },
    },
    prints: { '/a': 'a1', '/b': 'b1', '/c': 'c1' },
};

/** A fresh trace, as a browser remembers it: heads of its own. */
const freshB = {
    table: {
        heads: ['section class="new"', 'b class="w"'],
        pieces: [[0, [1, '9.123456']]],
    },
};

describe('buildPanel', () => {
    it('redoes only the screens named and keeps every other exactly', () => {
        const { panel, report } = buildPanel({
            before,
            fresh: {
                '/b': freshB,
                '/a': { table: { heads: ['i'], pieces: [[0]] } },
            },
            routes: before.routes,
            redo: (key) => key === '/b',
        });

        expect(report).toEqual({
            redone: ['/b'],
            added: [],
            kept: ['/a', '/c'],
            dropped: [],
            strange: [],
        });
        expect(guardPanel(before, panel, report)).toEqual([]);
        expect(expanded(panel.heads, panel.screens['/a'].table)).toBe(
            expanded(before.heads, before.screens['/a'].table),
        );
        // The fresh trace is in, rounded, and its phone look is gone with it.
        expect(expanded(panel.heads, panel.screens['/b'].table)).toBe(
            JSON.stringify([['section class="new"', ['b class="w"', '9.12']]]),
        );
        expect(panel.screens['/b'].cards).toBeUndefined();
    });

    it('drops the screen of a route that is gone and keeps one nobody reached', () => {
        const { panel, report } = buildPanel({
            before,
            fresh: {},
            routes: ['/a', '/b'],
            redo: () => true,
        });

        expect(report.dropped).toEqual(['/c']);
        expect(Object.keys(panel.screens)).toEqual(['/a', '/b']);
        expect(guardPanel(before, panel, report)).toEqual([]);
    });

    it('rebuilds every shipped panel file unchanged', () => {
        for (const name of readdirSync(PANELS)) {
            const shipped = readPanel(readFileSync(join(PANELS, name), 'utf8'));
            const { panel, report } = buildPanel({
                before: shipped,
                fresh: {},
                routes: Object.keys(shipped.screens),
                redo: () => false,
            });

            expect(panelProblems(shipped), name).toEqual([]);
            expect(guardPanel(shipped, panel, report), name).toEqual([]);
            expect(readPanel(writePanel(panel)), name).toEqual(panel);
        }
    });
});

describe('the prints and leads of a panel', () => {
    const build = (more: object = {}) =>
        buildPanel({
            before,
            fresh: { '/b': freshB },
            routes: ['/a', '/b', '/c', '/go'],
            redo: (key: string) => key === '/b',
            ...more,
        }).panel;

    it('gives each screen a print that changes only when it is drawn anew', () => {
        const first = build({ fresh: {} });
        const then = build();

        expect(then.prints['/a']).toBe(first.prints['/a']);
        expect(then.prints['/b']).not.toBe(first.prints['/b']);
        // However its elements happen to be numbered.
        expect(printOf(['p', 'b'], { table: [[1, '2']] })).toBe(
            printOf(['b'], { table: [[0, '2']] }),
        );
    });

    it('keeps where an address leads, unless it has a screen of its own', () => {
        const { leads } = build({
            leads: { '/go': '/a', '/c': '/a', '/gone': '/a' },
        });

        expect(leads).toEqual({ '/go': '/a' });
        expect(
            panelProblems({ ...build(), leads: { '/go': '/nowhere' } }),
        ).toEqual(['/go: leads to /nowhere, which has no skeleton']);
    });

    it('keeps which page each address opens, until the address is gone', () => {
        const first = build({ pages: { '/a': 'a/index', '/gone': 'gone' } });
        expect(first.pages).toEqual({ '/a': 'a/index' });

        const { panel } = buildPanel({
            before: first,
            fresh: {},
            routes: ['/a', '/b', '/c'],
            redo: () => false,
            pages: { '/b': 'b/index' },
        });
        expect(panel.pages).toEqual({ '/a': 'a/index', '/b': 'b/index' });
    });

    it('never writes a screen at an address Banij does not have', () => {
        const { panel, report } = buildPanel({
            before,
            fresh: { '/b/:id': freshB },
            routes: ['/a', '/b', '/c'],
            redo: () => true,
        });

        expect(panel.screens['/b/:id']).toBeUndefined();
        expect(report.strange).toEqual(['/b/:id']);
    });

    it('lets go of a screen named to be dropped', () => {
        const panel = build({ drop: ['/c'], leads: { '/c': '/a' } });

        expect(panel.screens['/c']).toBeUndefined();
        expect(panel.leads).toEqual({ '/c': '/a' });
    });
});

describe('screenRoutes', () => {
    const routes = (...written: [string, object?, string?][]) =>
        screenRoutes(
            written.map(([uri, wheres = {}, name]) => ({ uri, wheres, name })),
        );

    it('writes each open part as one, however it is bound', () => {
        expect(
            routes(['/'], ['admin/orders/{order}'], ['catalog/{product?}']),
        ).toEqual(['/', '/admin/orders/:order', '/catalog/:product']);
    });

    it('makes a screen of every word a part may be', () => {
        expect(
            routes([
                'websites/{website}/settings/{section}',
                { section: 'design|home' },
            ]),
        ).toEqual([
            '/websites/:website/settings/design',
            '/websites/:website/settings/home',
        ]);
        // A pattern is no list of words.
        expect(routes(['orders/{order}', { order: '[0-9]+' }])).toEqual([
            '/orders/:order',
        ]);
    });

    it('leaves out what is no screen', () => {
        expect(
            routes(['api/v1/orders'], ['admin/{path}', {}, 'legacy.admin']),
        ).toEqual([]);
    });
});

describe('guardPanel', () => {
    it('refuses the file that went live on 2026-12-26: screens, but no heads', () => {
        const lost = { ...before, heads: [] };
        const report = {
            redone: [],
            added: [],
            kept: ['/a', '/b', '/c'],
            dropped: [],
        };

        expect(panelProblems(lost)).toContain(
            '3 screens but no elements: the heads were lost',
        );
        expect(guardPanel(before, lost, report).length).toBeGreaterThan(0);
    });

    it('refuses a screen changed that was not to be redone', () => {
        const touched = {
            ...before,
            screens: { ...before.screens, '/c': { table: [[0, '7']] } },
        };
        const report = {
            redone: [],
            added: [],
            kept: ['/a', '/b', '/c'],
            dropped: [],
        };

        expect(guardPanel(before, touched, report)).toEqual([
            '/c table: changed, but was not to be redone',
        ]);
    });

    it('refuses a screen lost without its route going', () => {
        const { '/c': _gone, ...rest } = before.screens;
        const report = {
            redone: [],
            added: [],
            kept: ['/a', '/b'],
            dropped: [],
        };

        expect(
            guardPanel(before, { ...before, screens: rest }, report),
        ).toEqual(['/c: lost']);
    });

    it('refuses a piece naming an element the file lacks', () => {
        expect(
            panelProblems({
                ...before,
                screens: { '/a': { table: [[0, [9]]] } },
            }),
        ).toEqual(['/a table: 1 piece(s) name an element the file lacks']);
        expect(
            sectionProblems({ table: { heads: [], pieces: [[0]] } }),
        ).toEqual(['section table: 1 piece(s) name an element the file lacks']);
    });
});

describe('compareTraces', () => {
    const shipped = {
        heads: ['div class="a"', 'p class="b"'],
        pieces: [[0, [1, '3.2 1.5']]],
    };

    it('compares a fresh trace as it would ship: rounded, long lists cut', () => {
        const row = [1, '1.5'];
        const list = (rows: number) => ({
            heads: ['ul', 'li'],
            pieces: [[0, ...Array.from({ length: rows }, () => row)]],
        });
        const shippedList = {
            ...list(30),
            pieces: list(30).pieces.map(trimmed),
        };

        expect(compareTraces(shippedList, list(30)).verdict).toBe('same');
        expect(
            compareTraces(
                { heads: ['p'], pieces: [[0, '3.54']] },
                { heads: ['p'], pieces: [[0, '3.541']] },
            ).verdict,
        ).toBe('same');
    });

    it('leaves out the size a picture comes back at, which its classes override', () => {
        const thumb = (size: string) => ({
            heads: [`canvas class="size-full object-cover" ${size}`],
            pieces: [[0]],
        });

        expect(
            compareTraces(
                thumb('width="320" height="180"'),
                thumb('width="541" height="304"'),
            ).verdict,
        ).toBe('same');
        expect(
            compareTraces(thumb('width="320" height="180"'), {
                heads: ['span class="x"'],
                pieces: [[0]],
            }).verdict,
        ).toBe('layout');
    });

    it('tells a match from wider words and from other boxes', () => {
        const renumbered = {
            heads: ['p class="b"', 'div class="a"'],
            pieces: [[1, [0, '3.21 1.5']]],
        };

        expect(compareTraces(shipped, renumbered).verdict).toBe('same');
        expect(
            compareTraces(shipped, {
                ...shipped,
                pieces: [[0, [1, '3.9 1.5']]],
            }),
        ).toEqual({
            verdict: 'text',
            drift: expect.closeTo(0.7, 5),
        });
        expect(
            compareTraces(shipped, { ...shipped, pieces: [[1, [0, '3.2']]] })
                .verdict,
        ).toBe('layout');
    });
});
