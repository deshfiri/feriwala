import data from '../../data/phone-rules.json';

/**
 * Mobile numbers of every country, by the same rules the server checks with
 * (`resources/data/phone-rules.json`, App\Support\Localization\PhoneRules).
 */

type Rule = {
    name: string;
    code: string;
    mobile: string;
    lengths: number[];
    example: string;
    main?: boolean;
    prefix?: string;
    rewrite?: string;
};

const rules = data.countries as Record<string, Rule>;
const formats = data.formats as unknown as Record<
    string,
    [pattern: string, leading: string, shape: string][]
>;

export type PhoneNumber = {
    /** Whose number it is; may be a neighbour sharing the calling code. */
    country: string;
    national: string;
    e164: string;
};

const whole = (pattern: string, text: string) =>
    new RegExp(`^(?:${pattern})$`).test(text);

/** Digits with an optional leading plus; anything else typed is dropped. */
export const phoneDigits = (text: string): string => {
    const digits = text
        .replace(/[০-৯]/g, (digit) => String(digit.charCodeAt(0) - 0x09e6))
        .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
        .trim();
    const plain = digits.replace(/\D/g, '');

    if (digits.startsWith('+')) {
        return `+${plain}`;
    }

    return plain.startsWith('00') ? `+${plain.slice(2)}` : plain;
};

/** The country itself, then the others with its calling code. */
const sharing = (country: string): string[] =>
    rules[country]
        ? [
              country,
              ...Object.keys(rules)
                  .filter(
                      (iso) =>
                          iso !== country &&
                          rules[iso].code === rules[country].code,
                  )
                  .sort(
                      (a, b) =>
                          Number(rules[b].main ?? false) -
                          Number(rules[a].main ?? false),
                  ),
          ]
        : [];

/** The number as dialled from abroad, without the `0` written before it. */
const nationalNumber = (iso: string, typed: string): string | null => {
    const rule = rules[iso];

    if (whole(rule.mobile, typed)) {
        return typed;
    }

    const found = rule.prefix
        ? new RegExp(`^(?:${rule.prefix})`).exec(typed)
        : null;

    if (!found) {
        return null;
    }

    const rest = typed.slice(found[0].length);
    const last = found.length > 1 ? found[found.length - 1] : undefined;
    const kept =
        rule.rewrite && last
            ? rule.rewrite.replace(
                  /\$(\d)/g,
                  (_, slot: string) => found[Number(slot)] ?? '',
              ) + rest
            : rest;

    return whole(rule.mobile, kept) ? kept : null;
};

/** The number when it is a mobile of that country, otherwise null. */
export const parsePhone = (
    country: string,
    text: string,
): PhoneNumber | null => {
    const digits = phoneDigits(text);
    const code = rules[country]?.code;

    if (!code || digits.length < 4) {
        return null;
    }

    let typed: string[];

    if (digits.startsWith('+')) {
        if (!digits.startsWith(`+${code}`)) {
            return null;
        }

        typed = [digits.slice(code.length + 1)];
    } else {
        typed = digits.startsWith(code)
            ? [digits, digits.slice(code.length)]
            : [digits];
    }

    for (const iso of sharing(country)) {
        for (const candidate of typed) {
            const national = nationalNumber(iso, candidate);

            if (national !== null) {
                return { country: iso, national, e164: `+${code}${national}` };
            }
        }
    }

    return null;
};

/**
 * The country a number typed in full (`+44 7…`) belongs to, the given one when
 * it fits. Null until enough is typed to tell.
 */
export const phoneCountry = (text: string, preferred: string) => {
    const digits = phoneDigits(text);

    if (!digits.startsWith('+')) {
        return null;
    }

    const matching = Object.keys(rules).filter((iso) =>
        digits.startsWith(`+${rules[iso].code}`),
    );

    if (matching.length === 0) {
        return null;
    }

    const start = matching.includes(preferred)
        ? preferred
        : (matching.find((iso) => rules[iso].main) ?? matching[0]);

    return parsePhone(start, digits)?.country ?? start;
};

/** As that country writes it, without the calling code. */
export const formatNational = (country: string, national: string): string => {
    for (const [pattern, leading, shape] of formats[rules[country]?.code] ??
        []) {
        if (
            whole(pattern, national) &&
            (leading === '' || new RegExp(`^(?:${leading})`).test(national))
        ) {
            return national.replace(new RegExp(`^${pattern}$`), shape);
        }
    }

    return national;
};

/**
 * A stored number, whose it is and how to show it: `+880 1712-345678`. Null
 * for anything that is not a whole mobile number, such as a hidden one.
 */
export const readPhone = (
    stored: string | null | undefined,
    home = 'BD',
): (PhoneNumber & { shown: string }) | null => {
    if (!stored || !/^[+\d\s\-().]+$/.test(stored)) {
        return null;
    }

    const found = parsePhone(phoneCountry(stored, home) ?? home, stored);

    return (
        found && {
            ...found,
            shown: `+${rules[found.country].code} ${formatNational(found.country, found.national)}`,
        }
    );
};

/** A country by its code or its English name. */
export const readCountry = (
    country: string | null | undefined,
): { code: string; name: string } | null => {
    if (!country) {
        return null;
    }

    const code = rules[country]
        ? country
        : Object.keys(rules).find((iso) => rules[iso].name === country);

    return code ? { code, name: rules[code].name } : null;
};

/** A number to show as an example. */
export const phoneExample = (country: string): string =>
    rules[country] ? formatNational(country, rules[country].example) : '';

/**
 * No more digits than any way of writing that country's number has: the `0`
 * in front, or the calling code, are allowed for.
 */
export const limitPhone = (country: string, text: string): string => {
    const digits = phoneDigits(text);
    const rule = rules[country];

    if (!rule) {
        return digits.slice(0, 16);
    }

    const longest = Math.max(...rule.lengths);

    if (digits.startsWith('+')) {
        return digits.slice(0, 16);
    }

    if (
        digits.startsWith(rule.code) &&
        digits.length > longest &&
        parsePhone(country, digits.slice(0, longest)) === null
    ) {
        return digits.slice(0, longest + rule.code.length + 1);
    }

    const front = digits.startsWith('0') ? 1 : 0;

    // A few countries write more than one digit in front (Hungary's 06).
    return digits.slice(
        0,
        longest + Math.max(front, frontLength(rule, digits)),
    );
};

const frontLength = (rule: Rule, digits: string): number =>
    rule.prefix
        ? (new RegExp(`^(?:${rule.prefix})`).exec(digits)?.[0].length ?? 0)
        : 0;
