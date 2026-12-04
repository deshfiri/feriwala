/**
 * The editor's HTML, tidied the same way the server cleans it ({@see SafeHtml}
 * on the PHP side): only paragraphs, line breaks, headings (h2–h4), bold,
 * italic, underline, lists, quotes, rules and links, with no attribute but a
 * link's address. What a browser or a pasted document means is kept: a line
 * Chrome makes a `div` becomes a paragraph, bold written as a style becomes
 * `strong`, and words outside any block become a paragraph of their own.
 *
 * A convenience, never the safety: the server cleans everything again.
 */

const ALLOWED = new Set([
    'p',
    'br',
    'strong',
    'b',
    'em',
    'i',
    'u',
    'h2',
    'h3',
    'h4',
    'ul',
    'ol',
    'li',
    'a',
    'blockquote',
    'hr',
]);

const DROPPED = new Set([
    'script',
    'style',
    'iframe',
    'object',
    'embed',
    'svg',
    'math',
    'template',
    'noscript',
    'head',
    'title',
    'meta',
    'link',
    'form',
    'input',
    'button',
    'textarea',
    'select',
    'img',
    'video',
    'audio',
]);

const BOXES = new Set([
    'div',
    'section',
    'article',
    'header',
    'footer',
    'main',
    'aside',
    'address',
    'figure',
    'figcaption',
    'center',
    'td',
    'th',
    'dd',
    'dt',
    'pre',
]);

const BLOCKS = new Set([
    'p',
    'h2',
    'h3',
    'h4',
    'ul',
    'ol',
    'li',
    'blockquote',
    'hr',
]);

const SAFE_HREF =
    /^(https?:\/\/[^\s"'<>]+|mailto:[^\s"'<>]+|tel:\+?[0-9\s\-()]+|\/(?!\/)\S*)$/i;

function tagOf(node: Node): string {
    return node.nodeType === Node.ELEMENT_NODE
        ? (node as Element).tagName.toLowerCase()
        : '';
}

function unwrap(element: Element): void {
    const parent = element.parentNode;

    if (!parent) {
        return;
    }

    while (element.firstChild) {
        parent.insertBefore(element.firstChild, element);
    }

    parent.removeChild(element);
}

function rename(element: Element, tag: string): Element {
    const renamed = element.ownerDocument.createElement(tag);

    for (const attribute of Array.from(element.attributes)) {
        renamed.setAttribute(attribute.name, attribute.value);
    }

    while (element.firstChild) {
        renamed.appendChild(element.firstChild);
    }

    element.replaceWith(renamed);

    return renamed;
}

function hasWordsBefore(node: Node): boolean {
    for (
        let before = node.previousSibling;
        before;
        before = before.previousSibling
    ) {
        if (tagOf(before) === 'br') {
            return false;
        }

        if ((before.textContent ?? '').trim() !== '') {
            return true;
        }
    }

    return false;
}

/** Bold, italic and underline written as a style, as tags (outermost first). */
function styleTags(style: string): string[] {
    const tags: string[] = [];

    if (/font-weight:\s*(bold|bolder|[6-9]00)\b/.test(style)) {
        tags.push('strong');
    }

    if (/font-style:\s*(italic|oblique)/.test(style)) {
        tags.push('em');
    }

    if (/text-decoration(-line)?:[^;]*underline/.test(style)) {
        tags.push('u');
    }

    return tags;
}

function styled(element: Element, style: string, keep: boolean): Element {
    const tags = styleTags(style);

    if (tags.length === 0) {
        return element;
    }

    const document = element.ownerDocument;
    const outer = document.createElement(tags[0]);
    let inner: Element = outer;

    for (const tag of tags.slice(1)) {
        inner = inner.appendChild(document.createElement(tag));
    }

    while (element.firstChild) {
        inner.appendChild(element.firstChild);
    }

    if (keep) {
        element.appendChild(outer);

        return element;
    }

    element.replaceWith(outer);

    return outer;
}

/** What the element means in the tags kept; null when it was unwrapped. */
function translate(parent: Node, element: Element): Element | null {
    const tag = tagOf(element);
    const style = (element.getAttribute('style') ?? '').toLowerCase();

    if (tag === 'h1') {
        return rename(element, 'h2');
    }

    if (tag === 'h5' || tag === 'h6') {
        return rename(element, 'h4');
    }

    if (BOXES.has(tag)) {
        const parentTag = tagOf(parent);

        if (
            !BOXES.has(parentTag) &&
            parentTag !== 'blockquote' &&
            parentTag !== ''
        ) {
            // A line inside a paragraph, heading or list item: a line break.
            if (hasWordsBefore(element)) {
                parent.insertBefore(
                    element.ownerDocument.createElement('br'),
                    element,
                );
            }

            unwrap(element);

            return null;
        }

        if (
            Array.from(element.children).some((child) =>
                BLOCKS.has(tagOf(child)),
            )
        ) {
            unwrap(element);

            return null;
        }

        return styled(rename(element, 'p'), style, true);
    }

    if (
        (tag === 'b' || tag === 'strong') &&
        /font-weight:\s*(normal|[1-4]00)\b/.test(style)
    ) {
        // Google Docs wraps a whole copied document in a "not bold" <b>.
        unwrap(element);

        return null;
    }

    if (tag === 'span' || tag === 'font') {
        const result = styled(element, style, false);

        if (result === element) {
            unwrap(element);

            return null;
        }

        return result;
    }

    return element;
}

function walk(node: Node): void {
    for (const child of Array.from(node.childNodes)) {
        if (child.nodeType === Node.TEXT_NODE) {
            continue;
        }

        if (child.nodeType !== Node.ELEMENT_NODE) {
            node.removeChild(child);

            continue;
        }

        if (DROPPED.has(tagOf(child))) {
            node.removeChild(child);

            continue;
        }

        walk(child);

        const element = translate(node, child as Element);

        if (!element) {
            continue;
        }

        const tag = tagOf(element);

        if (!ALLOWED.has(tag)) {
            unwrap(element);

            continue;
        }

        const href =
            tag === 'a' ? (element.getAttribute('href') ?? '').trim() : '';

        for (const attribute of Array.from(element.attributes)) {
            element.removeAttribute(attribute.name);
        }

        if (tag === 'a') {
            if (!SAFE_HREF.test(href)) {
                unwrap(element);

                continue;
            }

            element.setAttribute('href', href);
        }
    }
}

/** Words between blocks become a paragraph of their own. */
function wrapLooseWords(root: Element): void {
    let run: Node[] = [];

    const flush = () => {
        if (run.length === 0) {
            return;
        }

        if (
            run
                .map((node) => node.textContent ?? '')
                .join('')
                .trim() === ''
        ) {
            run.forEach((node) => root.removeChild(node));
        } else {
            const paragraph = root.ownerDocument.createElement('p');
            root.insertBefore(paragraph, run[0]);
            run.forEach((node) => paragraph.appendChild(node));
        }

        run = [];
    };

    for (const child of Array.from(root.childNodes)) {
        if (BLOCKS.has(tagOf(child))) {
            flush();
        } else {
            run.push(child);
        }
    }

    flush();
}

export function cleanRichText(html: string): string {
    if (html.trim() === '') {
        return '';
    }

    const document = new DOMParser().parseFromString(
        `<!doctype html><body><div id="root">${html}</div></body>`,
        'text/html',
    );
    const root = document.getElementById('root');

    if (!root) {
        return '';
    }

    walk(root);
    wrapLooseWords(root);

    // Empty paragraphs an editor leaves behind say nothing.
    return root.innerHTML.replace(/<p>(\s|&nbsp;|<br>)*<\/p>/g, '').trim();
}

/** Plain text as paragraphs: a blank line starts a new one, a single line break stays one. */
export function textToRichText(text: string): string {
    const escape = (value: string) =>
        value
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');

    return text
        .replace(/\r\n?/g, '\n')
        .split(/\n\s*\n/)
        .map((paragraph) => paragraph.trim())
        .filter((paragraph) => paragraph !== '')
        .map(
            (paragraph) => `<p>${escape(paragraph).replace(/\n/g, '<br>')}</p>`,
        )
        .join('');
}
