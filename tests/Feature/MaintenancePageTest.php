<?php

/*
 * The maintenance page is shown when the rest of the application may not be
 * there, so it has to stand on its own: no assets, no scripts, no images, both
 * languages.
 */

it('renders self-contained, with nothing to fetch', function () {
    $html = view('errors.503')->render();

    expect($html)->toContain('be right back')
        // Drawn as the error page is: no logo, and gears turning, no progress bar.
        ->and($html)->not->toContain('<img')
        ->and($html)->toContain('class="gears"')
        ->and($html)->toContain('@keyframes turn')
        ->and($html)->toContain('prefers-reduced-motion')
        ->and($html)->not->toContain('progress')
        // Nothing is loaded: every src/href is inline, on this page, or this
        // page again with a choice in its address.
        ->and($html)->not->toMatch('/\s(src|href)=["\'](?!data:|#|\?)/')
        ->and($html)->not->toContain('<script')
        ->and($html)->not->toContain('@vite')
        ->and($html)->not->toMatch('/(href|src)=["\']https?:/');
});

it('speaks the language and wears the appearance chosen at its foot, keeping both (owner, 2026-12-22)', function () {
    $this->get('/?lang=bn&appearance=dark');
    $html = view('errors.503')->render();

    expect($html)->toContain('আমরা শিগগিরই ফিরে আসছি')
        // Banij's name in Bangla script, in Bangla (owner, 2026-12-22).
        ->and($html)->toContain('উন্নত অভিজ্ঞতার জন্য বণিজ আপডেট করা হচ্ছে।')
        ->and($html)->toContain('<title>বণিজ |')
        ->and($html)->not->toContain('be right back')
        ->and($html)->toContain('<html lang="bn" class="dark">')
        // Each choice keeps the other.
        ->and($html)->toContain('href="?lang=en&amp;appearance=dark"')
        ->and($html)->toContain('href="?lang=bn&amp;appearance=light"')
        // The sign-in pages' two controls, each opening its menu.
        // Each opening its menu, one at a time.
        ->and(substr_count($html, '<details class="control" name="maintenance-menu">'))->toBe(2);
});

it('starts in the appearance chosen in Banij and the language the browser asks for', function () {
    $this->withUnencryptedCookie('appearance', 'dark')
        ->withHeader('Accept-Language', 'bn-BD,bn;q=0.9,en;q=0.8')
        ->get('/');
    $html = view('errors.503')->render();

    expect($html)->toContain('<html lang="bn" class="dark">');
});

it('starts in English, following the device for light or dark, when nothing says otherwise', function () {
    $this->get('/');

    expect(view('errors.503')->render())->toContain('<html lang="en" class="system">')
        ->and(view('errors.503')->render())->toContain('be right back');
});

it('is never kept by the browser, so it is gone once Banij is back (owner, 2026-12-22)', function () {
    $this->app->maintenanceMode()->activate([]);

    try {
        $response = $this->get('/');
    } finally {
        $this->app->maintenanceMode()->deactivate();
    }

    $response->assertStatus(503);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('is always in Banij\'s orange, #fd6b04, whatever accent Branding holds (owner, 2026-12-26)', function () {
    $html = view('errors.503')->render();

    expect($html)->toMatch('/--brand-base:\s*#fd6b04;\s*\}\s*\.page\s*\{/');
});
