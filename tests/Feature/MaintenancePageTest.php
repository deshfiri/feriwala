<?php

/*
 * The maintenance page is shown when the rest of the application may not be
 * there, so it has to stand on its own: no assets, no scripts, both languages.
 * The logo is the one image, and it is inlined rather than fetched.
 */

it('renders self-contained, in English and Bangla, with nothing to fetch', function () {
    $html = view('errors.503')->render();

    expect($html)->toContain("We'll be right back")
        ->and($html)->toContain('আমরা শিগগিরই ফিরে আসছি')
        // The Banij logo, embedded in the page itself.
        ->and($html)->toContain('<img class="logo" src="data:image/png;base64,')
        // Nothing else is loaded: every src/href is inline or on this page.
        ->and($html)->not->toMatch('/\\s(src|href)=["\'](?!data:|#)/')
        ->and($html)->not->toContain('<script')
        ->and($html)->not->toContain('@vite')
        ->and($html)->not->toMatch('/(href|src)=["\']https?:/');
});
