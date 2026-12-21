import { usePage } from '@inertiajs/react';
import { linesOf } from '@/lib/interface-lines';
import type { LocaleState, TranslationTree } from '@/types';

type TranslationProps = {
    locale?: LocaleState;
    translations?: TranslationTree | string;
};

/**
 * Look up a dotted key such as `common.actions.save`.
 *
 * Returns the key itself when a line is missing. That is deliberate: a visible
 * `common.actions.save` in the interface is an obvious bug that gets fixed,
 * whereas silently rendering an empty string produces a blank button nobody
 * notices until a user reports it.
 */
function lookup(tree: TranslationTree, key: string): string | undefined {
    const value = key
        .split('.')
        .reduce<string | TranslationTree | undefined>(
            (node, segment) =>
                typeof node === 'object' && node !== null
                    ? node[segment]
                    : undefined,
            tree,
        );

    return typeof value === 'string' ? value : undefined;
}

/**
 * Substitute `:name` style placeholders, matching Laravel's own syntax so a
 * line reads the same in PHP and in TSX.
 *
 * One pass, longest placeholder first. Replacing one token at a time let `:to`
 * match inside `:total`, so "Showing :from–:to of :total" rendered as
 * "Showing 1–25 of 25tal". A single pass also means a substituted value that
 * happens to contain `:something` is never substituted again. Laravel's
 * translator does the same.
 */
function interpolate(
    line: string,
    replacements: Record<string, string | number>,
): string {
    const tokens = Object.keys(replacements).sort(
        (a, b) => b.length - a.length,
    );

    if (tokens.length === 0) {
        return line;
    }

    const pattern = new RegExp(
        `:(${tokens.map((token) => token.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')})`,
        'g',
    );

    return line.replace(pattern, (_match, token: string) =>
        String(replacements[token]),
    );
}

/**
 * Pick the form of a line for a number, as Laravel's `trans_choice` does, so a
 * line reads the same in PHP and in TSX: "1 segment", never
 * "1 segment|1 segments".
 *
 * A form may say which numbers it is for: `{0} None|{1} One|[2,*] :count
 * many`. Otherwise the first form is for one and the second for the rest (the
 * rule English and Bangla share). The number is `count`, or the only number
 * passed when the line names another (`:seconds`).
 */
export function chooseForm(
    line: string,
    replacements: Record<string, string | number>,
): string {
    if (!line.includes('|')) {
        return line;
    }

    const numbers = Object.values(replacements).filter(
        (value): value is number => typeof value === 'number',
    );
    const count =
        typeof replacements.count === 'number'
            ? replacements.count
            : numbers.length === 1
              ? numbers[0]
              : null;

    if (count === null) {
        return line;
    }

    const forms = line.split('|');
    const condition = /^\s*([{[])([^}\]]*)([}\]])\s*([\s\S]*)$/;

    for (const form of forms) {
        const match = condition.exec(form);

        if (!match) {
            continue;
        }

        const [, open, inside, , text] = match;

        if (open === '{') {
            if (inside.split(',').some((one) => Number(one) === count)) {
                return text;
            }

            continue;
        }

        const [from, to] = inside.split(',').map((one) => one.trim());
        const above = from === '*' || count >= Number(from);
        const below = to === undefined || to === '*' || count <= Number(to);

        if (above && below) {
            return text;
        }
    }

    const plain = forms.map((form) => form.replace(condition, '$4').trim());

    return plain[count === 1 ? 0 : 1] ?? plain[0];
}

export type Translate = (
    key: string,
    replacements?: Record<string, string | number>,
) => string;

/** For what is mounted beside the page, where there is no page to ask. */
export function translatorOf(translations: TranslationTree): Translate {
    return (key, replacements = {}) => {
        const line = lookup(translations, key);

        if (line === undefined) {
            return key;
        }

        return interpolate(chooseForm(line, replacements), replacements);
    };
}

export function useTranslation() {
    const page = usePage<TranslationProps>();
    const locale = page.props.locale;

    return {
        t: translatorOf(linesOf(page.props)),
        locale: locale?.current ?? 'en',
        direction: locale?.direction ?? 'ltr',
        available: locale?.available ?? [],
    };
}
