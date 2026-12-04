// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { cleanRichText, textToRichText } from './rich-text';

describe('cleanRichText', () => {
    it.each([
        [
            'Chrome lines',
            'Hello there<div>Second line</div><div><br></div><div>Third <b>bold</b></div>',
            '<p>Hello there</p><p>Second line</p><p>Third <b>bold</b></p>',
        ],
        [
            'bold and italic as a style',
            '<p>Some <span style="font-weight: 700;">heavy</span> and <span style="font-style:italic; font-weight:400">slant</span></p>',
            '<p>Some <strong>heavy</strong> and <em>slant</em></p>',
        ],
        [
            'Google Docs',
            '<meta charset="utf-8"><b style="font-weight:normal;" id="docs-internal-guid-1"><p dir="ltr"><span style="font-size:11pt;font-weight:700">Title bold</span></p><br><p dir="ltr"><span style="font-weight:400">Plain </span><span style="text-decoration:underline">under</span></p></b>',
            '<p><strong>Title bold</strong></p><p>Plain <u>under</u></p>',
        ],
        [
            'lines inside a list item',
            '<ul><li><div>a</div><div>b</div></li></ul>',
            '<ul><li>a<br>b</li></ul>',
        ],
        ['a big heading', '<h1>Big</h1>', '<h2>Big</h2>'],
        [
            'unsafe things',
            '<div onclick="x()">hi<script>alert(1)</script></div><img src=x onerror=alert(1)><a href="javascript:alert(1)">bad</a>',
            '<p>hi</p><p>bad</p>',
        ],
        [
            'a safe link',
            '<p><a href="https://shop.example" style="color:red">go</a></p>',
            '<p><a href="https://shop.example">go</a></p>',
        ],
    ])('%s', (_name, html, kept) => {
        expect(cleanRichText(html)).toBe(kept);
    });
});

describe('textToRichText', () => {
    it('makes paragraphs of plain text, escaped', () => {
        expect(textToRichText('One <b>\nline\r\n\r\nTwo & more')).toBe(
            '<p>One &lt;b&gt;<br>line</p><p>Two &amp; more</p>',
        );
    });
});
