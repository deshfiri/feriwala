/**
 * The search boxes that filter a list already on the page read what was typed
 * the way every server search does (app/Support/Search/Search.php): any case,
 * Bangla or English digits, words in any order with each found somewhere,
 * references however they are spaced or dashed, and phone numbers in any form.
 */

const BANGLA_DIGITS = '০১২৩৪৫৬৭৮৯';

/** What was typed, trimmed, spaces as one, Bangla digits as English ones. */
export function cleanSearch(typed: string): string {
    return typed
        .replace(/[০-৯]/g, (digit) => String(BANGLA_DIGITS.indexOf(digit)))
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase();
}

function compact(text: string): string {
    return text.toLowerCase().replace(/[^a-z0-9]/g, '');
}

function nationalDigits(text: string): string {
    const digits = text.replace(/\D/g, '');

    if (digits.startsWith('880') && digits.length > 10) {
        return digits.slice(3);
    }

    return digits.startsWith('0') && digits.length === 11
        ? digits.slice(1)
        : digits;
}

/**
 * Whether what was typed is found in these values. Nothing typed matches
 * everything.
 */
export function matchesSearch(
    typed: string,
    ...values: Array<string | number | null | undefined>
): boolean {
    const needle = cleanSearch(typed);

    if (needle === '') {
        return true;
    }

    const texts = values
        .filter((value) => value !== null && value !== undefined)
        .map((value) => cleanSearch(String(value)));
    const compacted = texts.map(compact);
    const digits = texts.map((text) => text.replace(/\D/g, ''));

    const found = (word: string): boolean => {
        const asCode = compact(word);
        const asNumber = /^\+?[0-9()\-.]{4,}$/.test(word)
            ? nationalDigits(word)
            : '';

        return texts.some(
            (text, index) =>
                text.includes(word) ||
                (asCode.length >= 2 && compacted[index].includes(asCode)) ||
                (asNumber !== '' && digits[index].includes(asNumber)),
        );
    };

    // The whole of it as one reference or number ("ORD 2601 abcd", "01712 345678").
    const whole = compact(needle);
    const wholeNumber = /^[0-9+\s\-().]+$/.test(needle)
        ? nationalDigits(needle)
        : '';

    if (
        (whole.length >= 4 && compacted.some((text) => text.includes(whole))) ||
        (wholeNumber.length >= 4 &&
            digits.some((text) => text.includes(wholeNumber)))
    ) {
        return true;
    }

    return needle.split(' ').slice(0, 6).every(found);
}
