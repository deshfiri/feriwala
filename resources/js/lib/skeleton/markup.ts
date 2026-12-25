import type { Piece, Trace } from '@/lib/skeleton/trace';

/** Elements with nothing inside and no closing tag. */
const EMPTY = /^(input|br|hr|wbr|col)\b/;

const bar = (text: string) =>
    `<i class="sk-t">${text
        .split(/([ +\n])/)
        .map((part) => {
            switch (part) {
                case '':
                case ' ':
                    return part;
                case '+':
                    // Side by side is enough: a line may break between two
                    // pieces, except where it may not break at all.
                    return '';
                case '\n':
                    return '<br>';
                default:
                    return `<u style="width:${part}em"></u>`;
            }
        })
        .join('')}</i>`;

/** One line of text: a bar over the very widths its words had. */
function line(piece: string): string {
    const inRow = piece.startsWith('=');
    const words = inRow ? piece.slice(1) : piece;

    if (words.trim() === '') {
        return ' ';
    }

    const text = bar(words.replace(/^ +| +$/g, ''));

    // The gaps at the ends stay outside the bar, where they were.
    return inRow
        ? `<span class="sk-l">${text}</span>`
        : `${words.startsWith(' ') ? ' ' : ''}${text}${words.endsWith(' ') ? ' ' : ''}`;
}

function write(piece: Piece, heads: string[], out: string[]): void {
    if (typeof piece === 'string') {
        out.push(line(piece));

        return;
    }

    const [index, ...inside] = piece;
    const head = heads[index];

    out.push(`<${head}>`);

    if (!EMPTY.test(head)) {
        inside.forEach((child) => write(child, heads, out));
        out.push(`</${head.split(' ', 1)[0]}>`);
    }
}

/** Whether every element a piece names is one the trace has. */
function whole(piece: Piece, heads: string[]): boolean {
    if (typeof piece === 'string') {
        return true;
    }

    if (!Array.isArray(piece)) {
        return false;
    }

    const [index, ...inside] = piece;

    return (
        typeof heads[index as number] === 'string' &&
        inside.every((child) => whole(child, heads))
    );
}

/**
 * A trace written out as the markup of a skeleton.
 *
 * A trace that names an element it does not have (a damaged file, a trace
 * from another build) draws nothing rather than taking the page down with
 * it: a page without its skeleton still opens; a page whose skeleton throws
 * is left white until it is loaded again.
 */
export function markupOf({ heads, pieces }: Trace): string {
    if (!Array.isArray(heads) || !Array.isArray(pieces)) {
        return '';
    }

    if (!pieces.every((piece) => whole(piece, heads))) {
        return '';
    }

    const out: string[] = [];

    pieces.forEach((piece) => write(piece, heads, out));

    return out.join('');
}
