<?php

use App\Support\Security\SafeHtml;

/*
 * What a person writes in the editor, or pastes from Word or Google Docs, keeps
 * its paragraphs and its bold when it is saved: nothing runs together.
 */

it('keeps every line the browser made, and the formatting written as a style', function (string $html, string $kept) {
    expect(SafeHtml::cleanBlocks($html))->toBe($kept);
})->with([
    'Chrome lines (Enter makes a div)' => ['Hello there<div>Second line</div><div><br></div><div>Third <b>bold</b></div>', '<p>Hello there</p><p>Second line</p><p>Third <b>bold</b></p>'],
    'bold and italic as a style' => ['<p>Some <span style="font-weight: 700;">heavy</span> and <span style="font-style:italic; font-weight:400">slant</span></p>', '<p>Some <strong>heavy</strong> and <em>slant</em></p>'],
    'Google Docs' => ['<meta charset="utf-8"><b style="font-weight:normal;" id="docs-internal-guid-1"><p dir="ltr"><span style="font-size:11pt;font-weight:700">Title bold</span></p><br><p dir="ltr"><span style="font-weight:400">Plain </span><span style="text-decoration:underline">under</span></p></b>', '<p><strong>Title bold</strong></p><p>Plain <u>under</u></p>'],
    'Word' => ['<p class=MsoNormal><b>Bold<o:p></o:p></b></p><p class=MsoNormal>Normal<o:p></o:p></p><h1>Big</h1>', '<p><b>Bold</b></p><p>Normal</p><h2>Big</h2>'],
    'lines inside a list item' => ['<ul><li><div>a</div><div>b</div></li></ul>', '<ul><li>a<br>b</li></ul>'],
    'boxes inside boxes' => ['<div><div>x</div><div>y</div></div>', '<p>x</p><p>y</p>'],
    'words between blocks' => ['<p>a</p>loose <b>b</b><p>c</p>', '<p>a</p><p>loose <b>b</b></p><p>c</p>'],
    'Bangla' => ['প্রথম লাইন<div>দ্বিতীয় <b>লাইন</b></div>', '<p>প্রথম লাইন</p><p>দ্বিতীয় <b>লাইন</b></p>'],
]);

it('still drops what is not safe while it keeps the lines', function () {
    expect(SafeHtml::cleanBlocks('<div onclick="x()">hi<script>alert(1)</script></div><span style="color:red">red</span><div style="font-weight:bold"><a href="javascript:alert(1)">bad</a></div>'))
        ->toBe('<p>hi</p><p>red</p><p><strong>bad</strong></p>');
});

describe('the formatted profile (product descriptions)', function () {
    it('keeps a table the editor made, cells and spans included, without its column widths', function () {
        $html = '<table style="min-width: 75px"><colgroup><col style="min-width: 25px"><col></colgroup><tbody>'
            .'<tr><th colspan="2" rowspan="1"><p>Spec</p></th></tr>'
            .'<tr><td colspan="1" rowspan="1"><p>Weight</p></td><td><p>2.8 kg</p></td></tr>'
            .'</tbody></table>';

        expect(SafeHtml::cleanFormatted($html))->toBe(
            '<table><tbody><tr><th colspan="2"><p>Spec</p></th></tr><tr><td><p>Weight</p></td><td><p>2.8 kg</p></td></tr></tbody></table>',
        );
    });

    it('keeps alignment and nothing else of a style', function () {
        expect(SafeHtml::cleanFormatted('<p style="text-align: center; color: red">Centred</p><h2 style="text-align:right">Right</h2><p style="text-align: left">Left</p><p style="background:url(x)">Plain</p>'))
            ->toBe('<p style="text-align: center">Centred</p><h2 style="text-align: right">Right</h2><p>Left</p><p>Plain</p>');
    });

    it('keeps strikethrough, sub- and superscript', function () {
        expect(SafeHtml::cleanFormatted('<p><s>old</s> <strike>was</strike> H<sub>2</sub>O m<sup>2</sup></p>'))
            ->toBe('<p><s>old</s> <s>was</s> H<sub>2</sub>O m<sup>2</sup></p>');
    });

    it('still drops scripts, handlers and unsafe links inside a table', function () {
        expect(SafeHtml::cleanFormatted('<table><tbody><tr><td onclick="x()" style="text-align: justify"><p>ok<script>alert(1)</script></p><a href="javascript:alert(1)">bad</a><iframe src="x"></iframe></td></tr></tbody></table>'))
            ->toBe('<table><tbody><tr><td style="text-align: justify"><p>ok</p>bad</td></tr></tbody></table>');
    });

    it('refuses an absurd span', function () {
        expect(SafeHtml::cleanFormatted('<table><tbody><tr><td colspan="999" rowspan="-1"><p>x</p></td></tr></tbody></table>'))
            ->toBe('<table><tbody><tr><td><p>x</p></td></tr></tbody></table>');
    });

    it('leaves the ordinary profile as it was: a table there is lines of words, a style is dropped', function () {
        expect(SafeHtml::cleanBlocks('<table><tbody><tr><td>a</td><td>b</td></tr></tbody></table><p style="text-align:center"><s>c</s></p>'))
            ->toBe('<p>a<br>b</p><p>c</p>');
    });
});
