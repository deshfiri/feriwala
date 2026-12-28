import { afterEach, describe, expect, it, vi } from 'vitest';
import { keepPageFonts } from '@/lib/page-fonts';

/** A browser with the fonts it can load, that notes what it is asked for. */
function browser({
    loads = () => true,
    readyState = 'complete',
}: {
    loads?: (font: string) => boolean;
    readyState?: DocumentReadyState;
} = {}) {
    const asked: string[] = [];
    const written: string[] = [];
    const listeners = new Map<string, () => void>();

    vi.stubGlobal('window', {
        addEventListener: (name: string, listener: () => void) =>
            listeners.set(name, listener),
    });
    vi.stubGlobal('document', {
        readyState,
        fonts: {
            ready: Promise.resolve(),
            load: (font: string, letter: string) => {
                asked.push(`${font} ${letter}`);

                return loads(font)
                    ? Promise.resolve([{}])
                    : Promise.reject(new DOMException('', 'NetworkError'));
            },
        },
        set cookie(value: string) {
            written.push(value);
        },
    });

    return { asked, written, finishLoading: () => listeners.get('load')?.() };
}

afterEach(() => vi.unstubAllGlobals());

describe('the fonts a browser keeps for the next page', () => {
    it('are the English and the Bangla ones nearly every page uses', async () => {
        const { asked, written } = browser();

        await keepPageFonts();

        expect(asked).toEqual([
            '400 1em Poppins B',
            '500 1em Poppins B',
            '600 1em Poppins B',
            '400 1em "Li Ador Noirrit" ৳',
            '600 1em "Li Ador Noirrit" ৳',
        ]);
        expect(written).toEqual([
            'banij_fonts=kept; path=/; max-age=604800; samesite=lax',
        ]);
    });

    it('wait for the page itself to be there', async () => {
        const { asked, written, finishLoading } = browser({
            readyState: 'interactive',
        });
        const keeping = keepPageFonts();

        await Promise.resolve();
        expect(asked).toEqual([]);

        finishLoading();
        await keeping;

        expect(asked).toHaveLength(5);
        expect(written).toHaveLength(1);
    });

    it('are not said to be kept when one of them did not arrive', async () => {
        const { written } = browser({ loads: (font) => !font.includes('Li') });

        await expect(keepPageFonts()).resolves.toBeUndefined();

        expect(written).toEqual([]);
    });

    it('are nothing to the page server, or to a browser that cannot tell', async () => {
        const { written } = browser();
        vi.stubGlobal('document', {});
        await keepPageFonts();

        vi.stubGlobal('window', undefined);
        vi.stubGlobal('document', undefined);
        await expect(keepPageFonts()).resolves.toBeUndefined();

        expect(written).toEqual([]);
    });
});
