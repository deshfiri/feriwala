// @vitest-environment jsdom

import { beforeEach, describe, expect, it } from 'vitest';
import { markupOf } from './markup';
import { traceOf } from './trace';

const draw = (html: string): HTMLElement => {
    document.body.innerHTML = `<main>${html}</main>`;

    return document.querySelector('main') as HTMLElement;
};

const skeletonOf = (html: string): HTMLElement => {
    const markup = markupOf(traceOf(draw(html)));
    const skeleton = document.createElement('div');
    skeleton.innerHTML = markup;

    return skeleton;
};

/** An element's shape: its tags, nested, without the bars that stand for text. */
const shape = (element: Element): string =>
    Array.from(element.children)
        .filter((child) => !child.matches('.sk-t, .sk-l'))
        .map((child) => `${child.localName}(${shape(child)})`)
        .join(' ');

describe('a skeleton traced from the real screen', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('has the very same elements, classes and places', () => {
        const html = `
            <div class="space-y-6"><h1 class="text-2xl">All orders</h1>
                <table class="w-full"><thead><tr><th colspan="2">Order</th></tr></thead>
                <tbody><tr class="border-b"><td class="px-3">A</td><td class="px-3">B</td></tr></tbody></table>
                <dl class="grid sm:grid-cols-2"><dt>Total</dt><dd>৳1,000</dd></dl></div>`;
        const skeleton = skeletonOf(html);

        expect(shape(skeleton)).toBe(shape(draw(html)));
        expect(skeleton.querySelector('table')).toHaveClass('w-full');
        expect(skeleton.querySelector('th')).toHaveAttribute('colspan', '2');
        expect(skeleton.querySelector('dl')).toHaveClass('sm:grid-cols-2');
        expect(skeleton.querySelectorAll('td .sk-t')).toHaveLength(2);
    });

    it('keeps nothing of what was written on it, or of where it led', () => {
        const trace = JSON.stringify(
            traceOf(
                draw(`
                    <a id="buyer-7" href="/orders/01SECRET" title="Karima Begum" class="font-medium">Karima Begum</a>
                    <input name="phone" value="+8801812000002" placeholder="Customer phone" class="h-9">
                    <textarea class="h-20">Please call first</textarea>
                    <select class="h-9"><option value="uttara">Uttara warehouse</option></select>
                    <img src="/storage/nid-front.jpg" alt="National ID of Karima" class="size-10">
                    <p aria-label="Balance 4,210" data-customer="Karima Begum" data-order="01M9Z8PJVFH5S44A103GV3ESV3" data-state="open" style="width: 40%; background-image: url(/secret.png); color: red">৳4,210.00</p>
                    <span class="sr-only">Karima Begum owes 4,210</span>
                    <input type="hidden" name="_token" value="abc123">`),
            ),
        );

        for (const secret of [
            'Karima',
            '8801812',
            'phone',
            'call first',
            'ttara',
            'nid-front',
            'SECRET',
            'secret',
            'buyer-7',
            '4,210',
            '01M9Z8',
            'abc123',
            'url(',
        ]) {
            expect(trace).not.toContain(secret);
        }

        // What places it is kept: its size, and a state a style may ask for.
        expect(trace).toContain('width:40%');
        expect(trace).toContain('data-state=\\"open\\"');
    });

    it('never lets a drop-down as wide as its options outgrow its place', () => {
        const select = skeletonOf(
            '<select class="h-9"><option>Uttara warehouse</option></select>',
        ).querySelector('select');

        expect(select?.style.width).toMatch(/em$/);
        expect(select?.style.maxWidth).toBe('100%');
    });

    it('keeps the room of a label a rule writes, never its words', () => {
        const label = skeletonOf(
            '<table><tr><td data-label="Restockable quantity">8</td></tr></table>',
        )
            .querySelector('td')
            ?.getAttribute('data-label');

        // Two words still, in blanks that hold their place.
        expect(label).toMatch(/^\u00a0+ \u00a0+$/);
        expect(label?.split(' ')[0].length).toBeGreaterThan(5);
    });

    it('cannot be pressed, filled in or followed', () => {
        const skeleton = skeletonOf(
            '<form action="/pay"><a href="/x">Go</a><button type="submit" onclick="pay()">Pay</button><input type="checkbox" checked></form>',
        );

        // That it leads somewhere, which a style may ask; not where.
        expect(skeleton.querySelector('a')).toHaveAttribute('href', '');
        expect(skeleton.querySelector('form')).not.toHaveAttribute('action');
        expect(skeleton.querySelector('button')).toHaveAttribute(
            'type',
            'button',
        );
        expect(skeleton.innerHTML).not.toContain('pay');
        expect(skeleton.querySelector('input')).toHaveAttribute(
            'type',
            'checkbox',
        );
    });

    it('is not broken out of by anything written in a class or a style', () => {
        const root = draw('<div></div>');
        root.firstElementChild?.setAttribute(
            'class',
            'p-4"><script>alert(1)</script>',
        );

        const markup = markupOf(traceOf(root));

        expect(markup).not.toContain('<script');
        expect(markup).toContain('&#34;&#62;&#60;script');
    });

    it('keeps what only another width shows, and leaves out what is shut', () => {
        document.head.innerHTML =
            '<style>.hidden, .md\\:hidden { display: none }</style>';
        const skeleton = skeletonOf(
            '<div class="md:hidden"><p>For a phone</p></div><div class="hidden"><p>Not open</p></div>',
        );
        document.head.innerHTML = '';

        expect(skeleton.querySelector('.md\\:hidden p')).not.toBeNull();
        expect(skeleton.querySelector('.hidden')).toBeEmptyDOMElement();
        expect(skeleton.querySelector('.hidden')).toHaveAttribute('hidden');
    });

    it('writes a line of text as the width of its words', () => {
        const trace = traceOf(draw('<p>Two words</p>'));
        const [, text] = trace.pieces[0] as [number, string];

        expect(text).toMatch(/^[\d.]+ [\d.]+$/);

        const skeleton = document.createElement('div');
        skeleton.innerHTML = markupOf(trace);

        expect(skeleton.querySelectorAll('.sk-t > u')).toHaveLength(2);
        expect(skeleton.textContent?.trim()).toBe('');
    });

    it('shares what rows have in common', () => {
        const row = '<tr class="border-b"><td class="px-3">x</td></tr>';
        const one = traceOf(draw(`<table><tbody>${row}</tbody></table>`));
        const many = traceOf(
            draw(`<table><tbody>${row.repeat(50)}</tbody></table>`),
        );

        expect(many.heads).toEqual(one.heads);
    });
});
