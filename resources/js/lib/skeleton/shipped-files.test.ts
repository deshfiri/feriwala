import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { gunzipSync } from 'node:zlib';
import { describe, expect, it } from 'vitest';
import { markupOf } from '@/lib/skeleton/markup';
import type { Piece, Trace } from '@/lib/skeleton/trace';

/*
 * Every skeleton Banij ships must be whole: each piece names an element the
 * file has. A panel file whose shared list of elements was lost (2026-12-26)
 * drew no skeleton at all, and every page opened from the menu went white
 * until it was loaded again.
 */

const ROOT = join(process.cwd(), 'resources/js/skeletons');

function filesIn(folder: string): string[] {
    return readdirSync(folder).flatMap((name) => {
        const path = join(folder, name);

        return statSync(path).isDirectory()
            ? filesIn(path)
            : name.endsWith('.json')
              ? [path]
              : [];
    });
}

/** The pieces that name an element the trace does not have. */
function missing(pieces: unknown, heads: string[]): number {
    const count = (piece: unknown): number => {
        if (typeof piece === 'string') {
            return 0;
        }

        if (!Array.isArray(piece) || typeof piece[0] !== 'number') {
            return 1;
        }

        const [index, ...inside] = piece as [number, ...unknown[]];

        return (
            (typeof heads[index] === 'string' ? 0 : 1) +
            inside.reduce<number>((sum, child) => sum + count(child), 0)
        );
    };

    return Array.isArray(pieces)
        ? pieces.reduce<number>((sum, piece) => sum + count(piece), 0)
        : 1;
}

/** Every trace in one file, by where it is. */
function tracesOf(path: string): [string, unknown, string[]][] {
    const file = JSON.parse(readFileSync(path, 'utf8')) as Record<
        string,
        unknown
    >;

    if (typeof file.gzip === 'string') {
        const panel = JSON.parse(
            gunzipSync(Buffer.from(file.gzip, 'base64')).toString(),
        ) as {
            heads: string[];
            screens: Record<string, Record<string, unknown>>;
        };

        return Object.entries(panel.screens).flatMap(([route, screen]) =>
            Object.entries(screen).map(
                ([kind, pieces]) =>
                    [`${route} ${kind}`, pieces, panel.heads] as [
                        string,
                        unknown,
                        string[],
                    ],
            ),
        );
    }

    return Object.entries(file).map(([kind, trace]) => {
        const { heads, pieces } = trace as Trace;

        return [kind, pieces, heads] as [string, unknown, string[]];
    });
}

describe('shipped skeletons', () => {
    const files = filesIn(ROOT);

    it('finds the files', () => {
        expect(files.length).toBeGreaterThan(3);
    });

    it.each(files.map((path) => [path.slice(ROOT.length + 1), path]))(
        '%s names only elements it has',
        (_name, path) => {
            const broken = tracesOf(path).filter(
                ([, pieces, heads]) =>
                    !Array.isArray(heads) || missing(pieces, heads) > 0,
            );

            expect(broken.map(([where]) => where)).toEqual([]);
        },
    );

    // What a person sees: the skeleton each screen draws while it opens. A
    // screen that ships one must draw it, as markup, without throwing.
    it.each(files.map((path) => [path.slice(ROOT.length + 1), path]))(
        '%s draws every skeleton it ships',
        (_name, path) => {
            const blank = tracesOf(path).filter(([, pieces, heads]) => {
                if (!Array.isArray(pieces) || pieces.length === 0) {
                    return false;
                }

                try {
                    return !markupOf({
                        heads,
                        pieces: pieces as Piece[],
                    }).includes('<');
                } catch {
                    return true;
                }
            });

            expect(blank.map(([where]) => where)).toEqual([]);
        },
    );
});

describe('the pages the addresses open', () => {
    const panels = filesIn(join(ROOT, 'panels'));

    // Their code is fetched by these names, together with the data.
    it.each(panels.map((path) => [path.slice(ROOT.length + 1), path]))(
        '%s names a page that is there for every screen',
        (_name, path) => {
            const { gzip } = JSON.parse(readFileSync(path, 'utf8')) as {
                gzip: string;
            };
            const { screens, pages } = JSON.parse(
                gunzipSync(Buffer.from(gzip, 'base64')).toString(),
            ) as {
                screens: Record<string, unknown>;
                pages: Record<string, string>;
            };

            expect(Object.keys(screens).filter((at) => !pages[at])).toEqual([]);
            expect(
                Object.values(pages).filter(
                    (page) =>
                        !existsSync(
                            join(
                                process.cwd(),
                                `resources/js/pages/${page}.tsx`,
                            ),
                        ),
                ),
            ).toEqual([]);
        },
    );
});

describe('markupOf', () => {
    it('draws nothing, rather than throwing, for a trace that names an element it lacks', () => {
        const broken: Trace = {
            heads: ['div class="a"'],
            pieces: [[0, [7, '2.5'] as Piece]],
        };

        expect(() => markupOf(broken)).not.toThrow();
        expect(markupOf(broken)).toBe('');
        expect(markupOf({ heads: [], pieces: [[0]] })).toBe('');
    });

    it('still draws a whole trace', () => {
        expect(
            markupOf({ heads: ['div class="a"'], pieces: [[0, '2.5']] }),
        ).toContain('<div class="a">');
    });
});
