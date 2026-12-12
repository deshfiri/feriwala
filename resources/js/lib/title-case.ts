/** Short joining words that stay lowercase inside a title. */
const MINOR = new Set([
    'a',
    'an',
    'and',
    'as',
    'at',
    'by',
    'for',
    'from',
    'in',
    'of',
    'on',
    'or',
    'the',
    'to',
    'with',
]);

/**
 * A menu line as Banij writes it: every word starts with a capital, except a
 * short joining word ("Logo and Colours", "Returns, Exchanges & Damages").
 * The first word is always capitalised, and a word already capitalised
 * further in (SMS, KYC) is left as it is. Scripts without capitals, such as
 * Bangla, pass through unchanged.
 */
export function titleCase(text: string): string {
    return text
        .split(' ')
        .map((word, index) => {
            const lower = word.toLowerCase();

            if (index > 0 && MINOR.has(lower)) {
                return lower;
            }

            return word.charAt(0).toUpperCase() + word.slice(1);
        })
        .join(' ');
}
