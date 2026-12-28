/** Written once this browser holds the fonts (`PageFonts::KEPT_COOKIE`). */
const KEPT_COOKIE = 'banij_fonts';

const WEEK_IN_SECONDS = 7 * 24 * 60 * 60;

/**
 * What nearly every page draws its text with (`PageFonts::askedForEarly()`),
 * each with a letter that face has. The ৳ of an amount is Bangla's, on an
 * English page too.
 */
const FACES = [
    ['400 1em Poppins', 'B'],
    ['500 1em Poppins', 'B'],
    ['600 1em Poppins', 'B'],
    ['400 1em "Li Ador Noirrit"', '৳'],
    ['600 1em "Li Ador Noirrit"', '৳'],
] as const;

function pageHasLoaded(): Promise<void> {
    return new Promise((resolve) => {
        if (document.readyState === 'complete') {
            resolve();
        } else {
            window.addEventListener('load', () => resolve(), { once: true });
        }
    });
}

/**
 * Has this browser keep Banij's fonts, and tells the next page so (D142).
 *
 * A first page is drawn before its fonts are asked for, in faces the device
 * already has. With everything of it here, the fonts it did not need itself are
 * fetched too, so the next page has them. Once all are held, a cookie says so,
 * and pages ask for them from the start: they come from the browser's own cache.
 */
export async function keepPageFonts(): Promise<void> {
    // The page server runs this same code, and holds no fonts.
    if (typeof window === 'undefined' || !('fonts' in document)) {
        return;
    }

    await pageHasLoaded();

    try {
        // Those this page is drawn with come first.
        await document.fonts.ready;

        const held = await Promise.all(
            FACES.map(([face, letter]) => document.fonts.load(face, letter)),
        );

        if (held.every((faces) => faces.length > 0)) {
            document.cookie = `${KEPT_COOKIE}=kept; path=/; max-age=${WEEK_IN_SECONDS}; samesite=lax`;
        }
    } catch {
        // One did not arrive: the next page asks again, after it is drawn.
    }
}
