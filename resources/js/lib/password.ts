/** Letters and digits that cannot be misread, plus symbols. */
const ALPHABET =
    'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*';

const KINDS = [
    'ABCDEFGHJKLMNPQRSTUVWXYZ',
    'abcdefghijkmnopqrstuvwxyz',
    '23456789',
    '!@#$%^&*',
];

/** An unbiased random integer in [0, max), from the browser's secure source. */
function secureRandom(max: number): number {
    // Values at or above the largest multiple of max are drawn again, so no
    // character is more likely than another.
    const limit = Math.floor(0x100000000 / max) * max;
    const value = new Uint32Array(1);

    do {
        crypto.getRandomValues(value);
    } while (value[0] >= limit);

    return value[0] % max;
}

/**
 * A strong password made in the browser from its secure random source: at
 * least one capital, small letter, digit and symbol, shuffled. The server
 * receives it like a typed one, checks it against the same rules, stores only
 * its hash and never shows it back.
 */
export function generatePassword(length = 16): string {
    const size = Math.max(length, KINDS.length);
    const chars = Array.from(
        { length: size },
        () => ALPHABET[secureRandom(ALPHABET.length)],
    );

    // One of each kind, so every password rule is met.
    KINDS.forEach((set, i) => {
        chars[i] = set[secureRandom(set.length)];
    });

    // Then shuffled, so the kinds are not always in front.
    for (let i = chars.length - 1; i > 0; i--) {
        const j = secureRandom(i + 1);
        [chars[i], chars[j]] = [chars[j], chars[i]];
    }

    return chars.join('');
}
