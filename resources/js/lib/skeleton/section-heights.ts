import { widthStep } from '@/lib/skeleton/memory';

/**
 * How tall each late section was, for a page loaded afresh.
 *
 * A fresh page is painted before any script of ours runs, so what this browser
 * remembers of a section cannot be drawn yet -- but its height can be kept: a few
 * numbers the head of the page reads (`app.blade.php`) and sets as `--late-…`
 * before the first paint, so nothing below a section moves when it fills.
 */
export const HEIGHTS_KEY = 'late-sections:v1';

type Heights = Record<string, Record<string, number>>;

function all(): Heights {
    try {
        return JSON.parse(localStorage.getItem(HEIGHTS_KEY) ?? '{}') as Heights;
    } catch {
        return {};
    }
}

export function keepHeight(name: string, height: number): void {
    const heights = all();
    const step = String(widthStep());
    const rounded = Math.round(height * 100) / 100;

    document.documentElement.style.setProperty(
        `--late-${name}`,
        `${rounded}px`,
    );

    if (heights[step]?.[name] === rounded) {
        return;
    }

    try {
        localStorage.setItem(
            HEIGHTS_KEY,
            JSON.stringify({
                ...heights,
                [step]: { ...heights[step], [name]: rounded },
            }),
        );
    } catch {
        // Nothing to keep it in: the section takes the shape shipped for it.
    }
}
