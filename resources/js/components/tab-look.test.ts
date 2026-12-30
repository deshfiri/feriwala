import { describe, expect, it } from 'vitest';
import { tabLook } from './tab-look';

const sources = import.meta.glob<string>('/resources/js/**/*.tsx', {
    eager: true,
    import: 'default',
    query: '?raw',
});

/** The owner kept this one as it was (2026-12-31). */
const KEPT = '/resources/js/pages/admin/support/show.tsx';

/** Every other row of tabs is a line (D154), never a grey bar with a white pill. */
describe('tabs', () => {
    it('draws the brand line under the open one only', () => {
        expect(tabLook(true)).toContain('after:bg-brand');
        expect(tabLook(false)).not.toContain('after:bg-brand');
    });

    it('are never drawn as a grey bar', () => {
        const grey = Object.entries(sources)
            .filter(([path]) => !path.includes('.test.') && path !== KEPT)
            .filter(([, source]) =>
                /role="tablist"[^>]*className="[^"]*\bbg-muted\b/.test(source),
            )
            .map(([path]) => path);

        expect(Object.keys(sources).length).toBeGreaterThan(200);
        expect(grey).toEqual([]);
    });

    // One sliding line and one rise for all: a row or a panel drawn by hand has neither.
    it('come from the shared rows, with their shared panel', () => {
        const byHand = Object.entries(sources)
            .filter(
                ([path]) =>
                    path.includes('/pages/') &&
                    !path.includes('.test.') &&
                    path !== KEPT,
            )
            .filter(([, source]) =>
                /role="tab(list|panel)?"|<SectionTabs\b(?![\s\S]*<SectionTabPanel\b)/.test(
                    source,
                ),
            )
            .map(([path]) => path);

        expect(byHand).toEqual([]);
    });
});
