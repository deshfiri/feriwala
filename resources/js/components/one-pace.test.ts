import { describe, expect, it } from 'vitest';

const sources = import.meta.glob<string>('/resources/js/**/*.tsx', {
    eager: true,
    import: 'default',
    query: '?raw',
});

/**
 * Everything moves at one pace (owner, 2026-12-31: "animation and smoothness
 * consistent"): a colour under the pointer in the theme's own 0.15s, so with no
 * class of its own, and what opens, turns or fills in 0.24s.
 *
 * Three keep a pace the owner chose for them: the menu at the side, which leaves
 * quicker than it comes, and the wallet's balance, a little slow on purpose
 * (2026-12-18).
 */
const OWN_PACE = [
    'nav-main.tsx',
    'account-badge.tsx',
    'balance-pill.tsx',
    // Drawn anew with the other sign-in pages, where this link is gone.
    'two-factor-challenge.tsx',
];

describe('movement', () => {
    it('has no speed of its own on any screen', () => {
        const own = Object.entries(sources)
            .filter(
                ([path]) =>
                    !path.includes('.test.') &&
                    // Vendored: `motion.css` sets the pace of these.
                    !path.includes('/components/ui/') &&
                    !OWN_PACE.some((name) => path.endsWith(`/${name}`)),
            )
            .flatMap(([path, source]) =>
                Array.from(
                    source.matchAll(
                        /\bduration-(?:\d+|\[(?!240ms\])[^\]]+\])|\bease-(?:in-out|in|out|linear)\b/g,
                    ),
                    ([speed]) => `${path}: ${speed}`,
                ),
            );

        expect(own).toEqual([]);
    });
});
