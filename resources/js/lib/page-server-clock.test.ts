import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { setPageServerClock } from '@/lib/page-server-clock';

const here = process.env.TZ;
const placed = '2026-12-27T19:17:29Z';

/** The live machine's own clock. */
beforeEach(() => {
    process.env.TZ = 'UTC';
});

afterEach(() => {
    vi.unstubAllGlobals();

    if (here === undefined) {
        delete process.env.TZ;
    } else {
        process.env.TZ = here;
    }
});

describe('the clock of the page server', () => {
    it('is Bangladesh time, whatever the machine runs on', () => {
        expect(new Date(placed).toLocaleString('en')).toBe(
            '12/27/2026, 7:17:29 PM',
        );

        vi.stubGlobal('window', undefined);
        setPageServerClock();

        expect(new Date(placed).toLocaleString('en')).toBe(
            '12/28/2026, 1:17:29 AM',
        );
    });

    it('leaves a browser on its own', () => {
        vi.stubGlobal('window', {});
        setPageServerClock();

        expect(new Date(placed).toLocaleString('en')).toBe(
            '12/27/2026, 7:17:29 PM',
        );
    });
});
