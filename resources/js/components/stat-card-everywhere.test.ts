import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * Every figure card in Banij looks the same in all three panels (owner,
 * 2026-12-26, with the Refunds cards that had none): each one carries its
 * icon in a tinted tile. A card written without `icon` is the odd one out on
 * its screen, so the build refuses it.
 */
function sourceFiles(folder: string): string[] {
    return readdirSync(folder, { withFileTypes: true }).flatMap((entry) => {
        const path = join(folder, entry.name);

        if (entry.isDirectory()) {
            return sourceFiles(path);
        }

        return path.endsWith('.tsx') && !path.endsWith('.test.tsx')
            ? [path]
            : [];
    });
}

/** The opening tag of each figure card in a file, braces and all. */
function figureCards(source: string): string[] {
    const tags: string[] = [];

    for (const found of source.matchAll(/<(StatCard|MetricCard)\b/g)) {
        let end = found.index + found[0].length;
        let depth = 0;

        for (; end < source.length; end++) {
            const character = source[end];

            if (character === '{') {
                depth++;
            } else if (character === '}') {
                depth--;
            } else if (
                character === '>' &&
                depth === 0 &&
                source[end - 1] !== '='
            ) {
                break;
            }
        }

        tags.push(source.slice(found.index, end));
    }

    return tags;
}

describe('the figure cards across Banij', () => {
    it('all carry an icon, in every panel', () => {
        const withoutIcon = sourceFiles('resources/js')
            .filter(
                (path) =>
                    !path.endsWith('stat-card.tsx') &&
                    !path.endsWith('metric-card.tsx'),
            )
            .flatMap((path) =>
                figureCards(readFileSync(path, 'utf8'))
                    .filter(
                        (tag) => !/\bicon=/.test(tag) && !tag.includes('{...'),
                    )
                    .map((tag) => `${path}: ${tag.split('\n')[0]}`),
            );

        expect(withoutIcon).toEqual([]);
    });
});
