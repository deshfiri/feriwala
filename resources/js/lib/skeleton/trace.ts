/**
 * A skeleton traced from the real thing.
 *
 * `traceOf` walks a rendered element and notes the same boxes again without
 * what is in them: every element keeps its tag, its classes and its
 * place, so the skeleton is laid out by the very rules that lay out the page --
 * the same widths, gaps, corners and breakpoints -- and words are replaced by
 * gaps exactly as wide as they were. Nobody draws a skeleton, so none can drift
 * from the screen it stands for.
 *
 * Nothing that was on the screen is kept: no text, no names, no links, no
 * pictures, no ids. Only class names, sizes, and how wide each word was.
 *
 * `markupOf` (./markup) writes a trace out again. What the marks mean is in
 * `resources/css/skeleton.css`:
 *   `sk-t` a run of text     `sk-b` a solid piece (a button, a field, a picture)
 *   `sk-i` an icon           `sk-n` / `sk-e` a tinted ground / edge, made plain
 */

/**
 * A line of text is a string: the width of each word in the size of its own
 * letters, `1.93 1.15 2.41`. `=` in front makes it an item of a row or grid,
 * `+` joins two parts of a word a line may break between, and `\n` ends a line.
 *
 * An element is a list: which of the trace's `heads` opens it, then what is in
 * it. Rows that look alike share their heads, so a long table stays small.
 */
export type Piece = string | [number, ...Piece[]];
export type Trace = { heads: string[]; pieces: Piece[] };

/**
 * The words of a line, and the parts of a word a line may break between: after a
 * hyphen, a question mark or an ellipsis, and round a dash -- but not between a
 * minus sign and its number. A space that holds two words together (`1:20 PM`)
 * is part of the word. Asked of the browser rather than of the rule book.
 */
const WORDS =
    /([^\S\u00a0\u2007\u202f]+)|(—|[-–?…]*(?:[\u00a0\u2007\u202f]|[^\s—–?…-])+[-–?…]*|[-–?…]+)/g;

/** Never laid out, or of no use without their script. */
const DROPPED = new Set([
    'script',
    'style',
    'template',
    'noscript',
    'link',
    'meta',
    'audio',
    'dialog',
]);

/** Filled with something of their own rather than with elements. */
const PICTURES = new Set(['img', 'video', 'canvas', 'iframe', 'object']);
const FIELDS = new Set(['input', 'select', 'textarea', 'progress', 'meter']);
const FIELD_ROLES = new Set([
    'switch',
    'checkbox',
    'radio',
    'slider',
    'progressbar',
    'combobox',
    'spinbutton',
]);
const TABLE_PARTS = new Set([
    'table',
    'thead',
    'tbody',
    'tfoot',
    'tr',
    'th',
    'td',
    'colgroup',
    'col',
    'caption',
]);

/** Attributes a layout rule may read. Data attributes are handled apart. */
const KEPT_ATTRIBUTES = [
    'colspan',
    'rowspan',
    'rows',
    'cols',
    'size',
    'multiple',
    'open',
    'dir',
    'role',
    'contenteditable',
    'aria-current',
    'aria-selected',
    'aria-checked',
    'aria-expanded',
    'aria-pressed',
    'aria-invalid',
    'aria-orientation',
];
const FIELD_TYPES = new Set([
    'checkbox',
    'radio',
    'file',
    'date',
    'time',
    'datetime-local',
    'month',
    'week',
    'color',
    'range',
    'number',
]);

const LAYOUT_STYLE =
    /^(width|height|(min|max)-(width|height)|flex.*|grid.*|aspect-ratio|margin.*|padding.*|(row-|column-)?gap|top|right|bottom|left|inset.*|transform|translate|order|display|columns|position|overflow.*|opacity|visibility|float|--.+)$/;
const PLAIN_VALUE = /^[\w\s.,%()+*/-]{1,120}$/;
const PLAIN_WORD = /^[a-z][a-z-]{0,24}$/;

/** `md:hidden`, `max-sm:hidden`, or `hidden` undone at a width: `hidden md:flex`. */
const HIDDEN_AT_A_WIDTH =
    /(^|\s)(max-|min-)?(sm|md|lg|xl|2xl|\[[^\]]+\])(:[\w-]+)*:(hidden|block|flex|grid|table|table-cell|table-row|inline|inline-flex|inline-block|contents)(\s|$)/;
const READ_ALOUD_ONLY = /^(?!.*:not-sr-only).*(^|\s)sr-only(\s|$)/;

type Colour = [number, number, number, number];

const colours = new Map<string, Colour>();
let pen: CanvasRenderingContext2D | null | undefined;

function canvas(): CanvasRenderingContext2D | null {
    if (pen === undefined) {
        const element = document.createElement('canvas');
        element.width = 1;
        element.height = 1;

        try {
            pen = element.getContext('2d', { willReadFrequently: true });
        } catch {
            pen = null;
        }
    }

    return pen;
}

/** Any colour CSS can write, as red, green, blue and opacity from 0 to 255. */
function colourOf(value: string): Colour {
    const known = colours.get(value);

    if (known) {
        return known;
    }

    let colour: Colour = [0, 0, 0, 0];
    const context = canvas();

    if (context && value !== 'transparent') {
        context.clearRect(0, 0, 1, 1);
        context.fillStyle = 'rgba(0, 0, 0, 0)';
        context.fillStyle = value;
        context.fillRect(0, 0, 1, 1);
        const [red, green, blue, alpha] = context.getImageData(0, 0, 1, 1).data;
        colour = [red, green, blue, alpha];
    }

    colours.set(value, colour);

    return colour;
}

const seen = (value: string) => colourOf(value)[3] > 4;
const tinted = (value: string) => {
    const [red, green, blue, alpha] = colourOf(value);

    return (
        alpha > 4 &&
        Math.max(red, green, blue) - Math.min(red, green, blue) > 14
    );
};

const escape = (value: string) =>
    value.replace(/[&"<>]/g, (character) => `&#${character.charCodeAt(0)};`);

/** Never up: words that just fit on a line must still fit. */
const round = (value: number) => Math.floor(value * 1000) / 1000;

function classOf(element: Element): string {
    return (element.getAttribute('class') ?? '').trim();
}

/**
 * A label that is written by a rule (`before:content-[attr(data-label)]`, a
 * column's name over its figure on a phone): as wide as it was, word for word,
 * in blanks that hold their place. Nothing of what it says is kept.
 */
function asBlanks(label: string, element: Element): string {
    const style = getComputedStyle(element);
    const blank = measure('\u00a0', style) || 0.28;

    return label
        .trim()
        .split(/\s+/)
        .map((word) =>
            '\u00a0'.repeat(
                Math.round(
                    (measure(word, style) ?? word.length * 0.55) / blank,
                ),
            ),
        )
        .join(' ');
}

/** The tag's own attributes a rule may read, and the styles that place it. */
function attributesOf(element: Element): string {
    let written = '';

    for (const name of KEPT_ATTRIBUTES) {
        const value = element.getAttribute(name);

        if (value !== null) {
            written += ` ${name}="${escape(value.slice(0, 12))}"`;
        }
    }

    // A rule may ask whether a card leads anywhere; never where.
    if (element.hasAttribute('href')) {
        written += ' href=""';
    }

    // A row of tabs scrolled to the one in use ({@see Traced} scrolls it back).
    if (element.scrollLeft > 0) {
        written += ` data-scrolled="${Math.round(element.scrollLeft)}"`;
    }

    for (const { name, value } of Array.from(element.attributes)) {
        if (name === 'data-label') {
            written += ` data-label="${asBlanks(value, element)}"`;
        } else if (name.startsWith('data-') && !name.startsWith('data-test')) {
            // Its presence may be what a rule asks for; its value is kept only
            // when it is a plain word, never a name or a number of somebody's.
            written += PLAIN_WORD.test(value)
                ? ` ${name}="${value}"`
                : ` ${name}=""`;
        }
    }

    return written;
}

function styleOf(element: Element): string {
    const style = (element as HTMLElement).style as
        | CSSStyleDeclaration
        | undefined;
    let written = '';

    for (let index = 0; index < (style?.length ?? 0); index++) {
        const name = style!.item(index);
        const value = style!.getPropertyValue(name);

        if (LAYOUT_STYLE.test(name) && PLAIN_VALUE.test(value)) {
            written += `${name}:${value};`;
        }
    }

    return written;
}

function bordered(style: CSSStyleDeclaration): boolean {
    return (
        parseFloat(style.borderTopWidth) > 0 &&
        parseFloat(style.borderBottomWidth) > 0 &&
        parseFloat(style.borderLeftWidth) > 0 &&
        parseFloat(style.borderRightWidth) > 0 &&
        seen(style.borderTopColor)
    );
}

function edged(style: CSSStyleDeclaration): boolean {
    return (['Top', 'Right', 'Bottom', 'Left'] as const).some(
        (side) =>
            parseFloat(style[`border${side}Width`]) > 0 &&
            tinted(style[`border${side}Color`]),
    );
}

const CONTROLS = 'button, a, input, select, textarea, [role=button]';

/**
 * Whether an element is one solid piece to the eye -- a button, a field, a
 * badge, an avatar -- rather than a surface with things on it.
 */
function solid(
    element: Element,
    tag: string,
    style: CSSStyleDeclaration,
    box: DOMRect | null,
): boolean {
    if (FIELDS.has(tag) || PICTURES.has(tag)) {
        return true;
    }

    if (FIELD_ROLES.has(element.getAttribute('role') ?? '')) {
        return !element.querySelector('table, ul');
    }

    if (TABLE_PARTS.has(tag)) {
        return false;
    }

    const painted =
        seen(style.backgroundColor) ||
        bordered(style) ||
        style.backgroundImage !== 'none';

    if (!painted || element.querySelector(CONTROLS)) {
        return false;
    }

    const pressed = tag === 'button' || tag === 'a' || tag === 'label';

    if (box === null) {
        return (
            pressed ||
            style.display === 'inline-flex' ||
            element.getAttribute('data-slot') === 'badge'
        );
    }

    if (box.height <= 52 && (pressed || box.width <= 320)) {
        return true;
    }

    // A round or square picture frame: an avatar with initials, a photo's place.
    return (
        box.width <= 132 &&
        Math.abs(box.width - box.height) <= 4 &&
        (element.textContent ?? '').trim().length <= 3
    );
}

/**
 * Whether a drop-down is as wide as its longest option, or as the limit set on
 * it, rather than as its place.
 */
function sizedByOptions(
    element: HTMLSelectElement,
    style: CSSStyleDeclaration,
    box: DOMRect,
): boolean {
    const longest = Math.max(
        0,
        ...Array.from(
            element.options,
            (option) => measure(option.text, style) ?? 0,
        ),
    );
    const room =
        box.width -
        parseFloat(style.paddingLeft) -
        parseFloat(style.paddingRight);

    // The arrow the browser draws takes up to some 30px beside the words.
    return room < longest + 34;
}

/**
 * A word on one line is one width; broken over two, it is two. Its boxes are
 * taken from the first edge to the last: a word in two pieces (`Total` and `:`)
 * has two, and one cut short with an ellipsis is reported twice, whole and cut.
 */
function widthPerLine(boxes: DOMRectList): number[] {
    const lines = new Map<number, [number, number]>();

    for (const { top, left, right } of Array.from(boxes)) {
        if (right > left) {
            const line = Math.round(top);
            const [from, to] = lines.get(line) ?? [left, right];
            lines.set(line, [Math.min(from, left), Math.max(to, right)]);
        }
    }

    return Array.from(lines.values(), ([from, to]) => to - from);
}

/** Collects the pieces of one trace, sharing the heads that are the same. */
class Sheet {
    heads: string[] = [];
    private known = new Map<string, number>();

    piece(head: string, inside: Piece[] = []): Piece {
        let index = this.known.get(head);

        if (index === undefined) {
            index = this.heads.push(head) - 1;
            this.known.set(head, index);
        }

        return [index, ...inside];
    }
}

/**
 * Safari reports the box of a word in whole pixels, which over a line of them adds
 * up to a letter or more. There the words are measured apart from the page.
 */
const ROUNDS_WORDS =
    typeof navigator !== 'undefined' &&
    (navigator.vendor ?? '').startsWith('Apple');

/** In parts: the short form is empty wherever figures are set to one width. */
const fontOf = (style: CSSStyleDeclaration) =>
    `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;

/** Where figures are set to one width, which a canvas cannot do. */
let ruler: HTMLSpanElement | null = null;
const ruled = new Map<string, number>();

function measureOnRuler(text: string, style: CSSStyleDeclaration): number {
    const key = `${fontOf(style)}|${style.letterSpacing}|${style.fontVariantNumeric}|${text}`;
    const known = ruled.get(key);

    if (known !== undefined) {
        return known;
    }

    if (ruler === null) {
        ruler = document.createElement('span');
        ruler.setAttribute('aria-hidden', 'true');
        document.body.append(ruler);
    }

    ruler.style.cssText =
        'position:absolute;top:0;visibility:hidden;white-space:pre';
    ruler.style.font = fontOf(style);
    ruler.style.letterSpacing = style.letterSpacing;
    ruler.style.fontVariantNumeric = style.fontVariantNumeric;
    ruler.textContent = text;

    const { width } = ruler.getBoundingClientRect();
    ruled.set(key, width);

    return width;
}

/** How wide text is in a style, where its place on the page cannot say. */
function measure(text: string, style: CSSStyleDeclaration): number | null {
    const written =
        style.textTransform === 'uppercase' ? text.toUpperCase() : text;

    if (ROUNDS_WORDS && style.fontVariantNumeric !== 'normal') {
        return measureOnRuler(written, style);
    }

    const context = canvas();

    if (!context) {
        return null;
    }

    context.font = fontOf(style);

    if ('letterSpacing' in context) {
        context.letterSpacing =
            style.letterSpacing === 'normal' ? '0px' : style.letterSpacing;
    }

    return context.measureText(written).width;
}

/** One run of text: how wide each word is, in the size of its own letters. */
function textPiece(
    nodes: Text[],
    style: CSSStyleDeclaration,
    shown: boolean,
): Piece | null {
    const whole = nodes.map((node) => node.data).join('');

    // (A space that holds its place, as under an empty figure, is a line.)
    if (/^[^\S\u00a0\u2007\u202f]*$/.test(whole)) {
        return whole === '' ? null : ' ';
    }

    const size = parseFloat(style.fontSize) || 16;
    const keepsLines = style.whiteSpace.startsWith('pre');
    const range = document.createRange();
    // (A test's document has no layout to ask.)
    const laidOut = shown && typeof range.getClientRects === 'function';

    const at = (offset: number): [Text, number] => {
        let left = offset;

        for (const node of nodes) {
            if (left <= node.data.length) {
                return [node, left];
            }

            left -= node.data.length;
        }

        const last = nodes[nodes.length - 1];

        return [last, last.data.length];
    };

    // Safari evens out the lines of a paragraph by its letters, and a bar has
    // none: there each line ends where it ended.
    const evened =
        ROUNDS_WORDS &&
        laidOut &&
        /pretty|balance/.test(style.getPropertyValue('text-wrap-style'));
    let line: number | null = null;
    let written = '';

    for (const match of whole.matchAll(WORDS)) {
        const text = match[0];

        if (match[1] !== undefined) {
            const lines = keepsLines ? text.split('\n').length - 1 : 0;
            written += lines > 0 ? '\n'.repeat(lines) : ' ';

            continue;
        }

        let widths: number[] = [];

        if (laidOut) {
            range.setStart(...at(match.index));
            range.setEnd(...at(match.index + text.length));
            widths = widthPerLine(range.getClientRects());

            if (evened) {
                const { top } = range.getBoundingClientRect();

                if (line !== null && top - line > 4) {
                    written = `${written.trimEnd()}\n`;
                }

                line = top;
            }
        }

        // Not shown at this width, or in Safari: a word on one line.
        if (widths.length === 0 || (ROUNDS_WORDS && widths.length === 1)) {
            widths = [measure(text, style) ?? text.length * size * 0.55];
        }

        const parts = widths.map((width) => round(width / size)).join('+');

        written += /\d$/.test(written) ? `+${parts}` : parts;
    }

    return (/flex|grid/.test(style.display) ? '=' : '') + written;
}

function insideOf(
    element: Element,
    style: CSSStyleDeclaration,
    shown: boolean,
    sheet: Sheet,
): Piece[] {
    const pieces: Piece[] = [];
    let run: Text[] = [];

    const flush = () => {
        if (run.length > 0) {
            const text = textPiece(run, style, shown);

            if (text !== null) {
                pieces.push(text);
            }

            run = [];
        }
    };

    for (const child of Array.from(element.childNodes)) {
        if (child.nodeType === Node.TEXT_NODE) {
            run.push(child as Text);
        } else if (child.nodeType === Node.ELEMENT_NODE) {
            flush();
            pieces.push(elementPiece(child as Element, shown, sheet));
        }
    }

    flush();

    return pieces;
}

/**
 * A chart, a photo, a video: one block of the same size and proportions. A
 * canvas is laid out by the very rules a picture is, and has nothing to load.
 */
function picturePiece(
    element: Element,
    box: DOMRect | null,
    sheet: Sheet,
): Piece {
    const tag = element.localName;
    let placed = styleOf(element);

    if (tag === 'svg') {
        const place = element.parentElement?.getBoundingClientRect();

        // It is drawn to the width it was given: as wide as its place.
        if (box && place && Math.abs(place.width - box.width) < 2) {
            placed += `width:100%;height:${round(box.height)}px;`;
        }

        return sheet.piece(
            `svg class="${escape(classOf(element))} sk-b"${attributesOf(element)}` +
                ` width="${round(box?.width ?? 1)}" height="${round(box?.height ?? 1)}"` +
                ` style="${placed}"`,
        );
    }

    const image = element as HTMLImageElement & HTMLVideoElement;
    const natural =
        image.naturalWidth || image.videoWidth || Math.round(box?.width ?? 0);
    const tall =
        image.naturalHeight ||
        image.videoHeight ||
        Math.round(box?.height ?? 0);
    const asked = (name: string) =>
        parseFloat(element.getAttribute(name) ?? '') || null;
    const wide = asked('width') ?? natural;
    const high =
        asked('height') ?? (natural > 0 ? (wide * tall) / natural : tall);

    return sheet.piece(
        `canvas class="${escape(classOf(element))} sk-b${
            tag === 'img' || tag === 'video' ? ' sk-p' : ''
        }"${attributesOf(element)} width="${Math.round(wide)}" height="${Math.round(high)}"${
            placed ? ` style="${placed}"` : ''
        }`,
    );
}

function elementPiece(
    element: Element,
    parentShown: boolean,
    sheet: Sheet,
): Piece {
    const tag = element.localName;

    if (DROPPED.has(tag)) {
        return sheet.piece('span hidden');
    }

    const names = classOf(element);
    const style = getComputedStyle(element);

    if (READ_ALOUD_ONLY.test(names)) {
        return sheet.piece(`${tag} class="sr-only"`);
    }

    if (
        style.display === 'none' &&
        parentShown &&
        !HIDDEN_AT_A_WIDTH.test(names)
    ) {
        return sheet.piece(`${tag} class="${escape(names)}" hidden`);
    }

    const shown = parentShown && style.display !== 'none';
    const box =
        shown && style.display !== 'contents'
            ? element.getBoundingClientRect()
            : null;

    if (tag === 'svg') {
        return box === null || Math.max(box.width, box.height) <= 48
            ? sheet.piece(
                  `svg class="${escape(names)} sk-i"${attributesOf(element)}` +
                      ` width="${escape(element.getAttribute('width') ?? '24')}"` +
                      ` height="${escape(element.getAttribute('height') ?? '24')}"` +
                      ` viewBox="${escape(element.getAttribute('viewBox') ?? '0 0 24 24')}"` +
                      ` style="${styleOf(element)}"`,
              )
            : picturePiece(element, box, sheet);
    }

    if (PICTURES.has(tag)) {
        return picturePiece(element, box, sheet);
    }

    let marks = '';

    if (solid(element, tag, style, box)) {
        marks = ' sk-b';
    } else {
        if (tinted(style.backgroundColor)) {
            marks += ' sk-n';
        }

        if (edged(style)) {
            marks += ' sk-e';
        }
    }

    let placed = styleOf(element);

    if (FIELDS.has(tag)) {
        const type = element.getAttribute('type') ?? '';

        if (type === 'hidden') {
            return sheet.piece('input type="hidden"');
        }

        // A field sized by what is in it has nothing in it here.
        if (
            tag === 'select' &&
            box &&
            sizedByOptions(element as HTMLSelectElement, style, box)
        ) {
            placed += `width:${round(box.width / (parseFloat(style.fontSize) || 16))}em;`;

            // On a narrower window it is no wider than its place, as itself is.
            if (style.maxWidth === 'none') {
                placed += 'max-width:100%;';
            }
        }

        return sheet.piece(
            `${tag} class="${escape(names)}${marks}"${attributesOf(element)}` +
                `${FIELD_TYPES.has(type) ? ` type="${type}"` : ''} style="${placed}" tabindex="-1"`,
            // A rule may count what is inside (`:nth-child(3)`), never read it.
            Array.from(element.children)
                .slice(0, 3)
                .map(() => sheet.piece('option')),
        );
    }

    return sheet.piece(
        `${tag} class="${escape(names)}${marks}"${attributesOf(element)}` +
            `${placed ? ` style="${placed}"` : ''}${tag === 'button' ? ' type="button"' : ''}`,
        ['br', 'hr', 'wbr', 'col'].includes(tag)
            ? []
            : insideOf(element, style, shown, sheet),
    );
}

/** The trace of what is inside `root` as it is laid out now. */
export function traceOf(root: Element): Trace {
    const sheet = new Sheet();
    const pieces = insideOf(root, getComputedStyle(root), true, sheet);

    ruler?.remove();
    ruler = null;

    return { heads: sheet.heads, pieces };
}
