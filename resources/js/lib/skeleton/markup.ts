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

/** A trace written out as the markup of a skeleton. */
export function markupOf({ heads, pieces }: Trace): string {
    const out: string[] = [];

    pieces.forEach((piece) => write(piece, heads, out));

    return out.join('');
}
