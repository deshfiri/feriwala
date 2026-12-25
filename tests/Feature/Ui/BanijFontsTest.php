<?php

use App\Domain\Notification\MailFonts;

/*
 * Banij's two faces, everywhere (Project Owner, 2026-12-26): English in
 * Poppins, Bangla in Li Ador Noirrit. Mandatory across the software: the
 * app, its error pages, the print controls and every email. A change that
 * puts any other face first fails here.
 */

function banijFontsFile(string $path): string
{
    return (string) file_get_contents(base_path($path));
}

it('sets every page in Poppins for English and Li Ador Noirrit for Bangla, whatever the language', function () {
    $css = banijFontsFile('resources/css/app.css');

    expect(preg_match("/--font-sans:\s*'Poppins',\s*'Li Ador Noirrit'/", $css))->toBe(1)
        // One list for every language and for codes: nothing switches the face.
        ->and($css)->toContain('--font-bangla: var(--font-sans);')
        ->and($css)->toContain('--font-mono: var(--font-sans);')
        ->and($css)->not->toMatch('/:lang\(bn\)\s*\{[^}]*font-family/')
        // Form controls take the page's face, not the browser's.
        ->and($css)->toMatch('/textarea,\s*optgroup,\s*option\s*\{\s*font-family:\s*var\(--font-sans\)/');
});

it('declares Li Ador Noirrit for the Bengali block only, every weight covered, and fetches it early', function () {
    $blade = banijFontsFile('resources/views/app.blade.php');

    expect($blade)->toContain("'100 500' => 'Regular', '501 650' => 'SemiBold', '651 900' => 'Bold'")
        ->and($blade)->toContain('unicode-range: U+0964-0965, U+0980-09FF')
        ->and($blade)->toContain('rel="preload"');
});

it('ships Poppins with the build and Li Ador Noirrit with the app', function () {
    expect(banijFontsFile('vite.config.ts'))->toContain("bunny('Poppins'")
        ->and(banijFontsFile('resources/views/app.blade.php'))->toContain("font-family: 'Li Ador Noirrit'");

    foreach (['Regular', 'SemiBold', 'Bold'] as $style) {
        expect(is_file(public_path("fonts/Li Ador Noirrit {$style}.ttf")))->toBeTrue();
    }
});

it('keeps the error pages, the "page did not load" box and the print controls in the same faces', function () {
    $frame = banijFontsFile('resources/views/errors/partials/frame.blade.php');

    expect($frame)->toContain("font-family: 'Poppins', 'Li Ador Noirrit'")
        ->and(banijFontsFile('resources/views/partials/page-not-loaded.blade.php'))->toContain('font:400 .9375rem/1.5 Poppins,"Li Ador Noirrit"')
        ->and(banijFontsFile('resources/views/print/panel.blade.php'))->toContain("font-family: 'Poppins', 'Li Ador Noirrit'");
});

it('writes every email in the same two faces', function () {
    expect(MailFonts::ENGLISH)->toStartWith("'Poppins',")
        ->and(MailFonts::BANGLA)->toStartWith("'Li Ador Noirrit', 'Poppins',")
        ->and(MailFonts::head('en'))->toContain("font-family: 'Poppins'")
        ->and(MailFonts::head('bn'))->toContain("font-family: 'Poppins'")
        ->and(MailFonts::head('bn'))->toContain("font-family: 'Li Ador Noirrit'");
});
