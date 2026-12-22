<?php

/*
 * The maintenance page is shown when the rest of the application may not be
 * there, so it has to stand on its own: no assets, no scripts, no images, both
 * languages.
 */

it('renders self-contained, in English and Bangla, with nothing to fetch', function () {
    $html = view('errors.503')->render();

    expect($html)->toContain("We'll be right back")
        ->and($html)->toContain('আমরা শিগগিরই ফিরে আসছি')
        // Drawn as the error page is: no logo, and gears turning, no progress bar.
        ->and($html)->not->toContain('<img')
        ->and($html)->toContain('class="gears"')
        ->and($html)->toContain('@keyframes turn')
        ->and($html)->not->toContain('progress')
        ->and($html)->toContain('prefers-reduced-motion')
        // Nothing else is loaded: every src/href is inline or on this page.
        ->and($html)->not->toMatch('/\\s(src|href)=["\'](?!data:|#)/')
        ->and($html)->not->toContain('<script')
        ->and($html)->not->toContain('@vite')
        ->and($html)->not->toMatch('/(href|src)=["\']https?:/');
});
