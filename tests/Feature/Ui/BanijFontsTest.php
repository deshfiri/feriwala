<?php

use App\Domain\Notification\MailFonts;
use App\Support\Media\PageFonts;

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

/**
 * The faces a page declares, and the font files its head asks for early.
 *
 * @return array{faces: list<array{family: string, src: string, weight: string, range: string}>, early: list<string>}
 */
function banijFontsOfPage(string $html): array
{
    preg_match_all('/@font-face\s*\{(.*?)\}/s', $html, $blocks);
    preg_match_all('/<link rel="preload" href="([^"]+)" as="font" type="font\/\w+" crossorigin>/', $html, $early);

    $faces = array_map(function (string $block): array {
        $read = fn (string $name): string => preg_match("/{$name}:\s*([^;]+);/", $block, $found) === 1 ? trim($found[1]) : '';

        return [
            'family' => trim($read('font-family'), "'"),
            'src' => $read('src'),
            'weight' => $read('font-weight'),
            'range' => $read('unicode-range'),
        ];
    }, $blocks[1]);

    return ['faces' => $faces, 'early' => $early[1]];
}

it('declares each face once: Poppins for English, Li Ador Noirrit for the Bengali block, every weight covered', function () {
    $faces = collect(banijFontsOfPage($this->get(route('login'))->assertOk()->getContent())['faces']);

    expect($faces->map(fn (array $face): string => "{$face['family']} {$face['weight']}")->all())->toBe([
        'Poppins 400', 'Poppins 500', 'Poppins 600', 'Poppins 700',
        'Li Ador Noirrit 100 500', 'Li Ador Noirrit 501 650', 'Li Ador Noirrit 651 900',
    ])
        ->and($faces->where('family', 'Li Ador Noirrit')->pluck('range')->unique()->all())->toBe(['U+0964-0965, U+0980-09FF, U+200C-200D, U+25CC'])
        ->and($faces->where('family', 'Poppins')->pluck('range')->every(fn (string $range): bool => ! str_contains($range, 'U+09')))->toBeTrue();

    // Two files for one face, and a browser fetches both.
    expect($faces->pluck('src')->unique()->count())->toBe(7)
        ->and($faces->pluck('src')->implode(' '))->not->toContain('.woff\'');
});

it('draws a first page before it asks for a font, and asks with the page once the browser holds them (D142)', function () {
    expect(banijFontsOfPage($this->get(route('login'))->getContent())['early'])->toBe([]);

    $later = banijFontsOfPage($this->withUnencryptedCookie(PageFonts::KEPT_COOKIE, 'kept')->get(route('login'))->getContent());

    expect($later['early'])->toBe([
        asset('fonts/poppins-400.woff2'),
        asset('fonts/poppins-500.woff2'),
        asset('fonts/poppins-600.woff2'),
        route('email-fonts.show', 'regular'),
        route('email-fonts.show', 'semibold'),
    ]);

    // Each is a face the page declares, so the browser uses what it asked for.
    foreach ($later['early'] as $address) {
        expect(collect($later['faces'])->contains(fn (array $face): bool => str_contains($face['src'], "'{$address}'")))->toBeTrue($address);
    }
});

it('gives an error page and the maintenance page the same faces, as files the web server sends whatever has failed (D142)', function () {
    config(['app.debug' => false]);

    $named = fn (array $page): array => array_map(fn (array $face): array => array_diff_key($face, ['src' => null]), $page['faces']);
    $app = banijFontsOfPage($this->get(route('login'))->getContent());
    $error = banijFontsOfPage($this->get('/__missing-page')->assertNotFound()->getContent());
    $maintenance = banijFontsOfPage(view('errors.503')->render());

    expect($named($error))->toBe($named($app))
        ->and($named($maintenance))->toBe($named($app));

    foreach ([...$error['faces'], ...$maintenance['faces']] as $face) {
        preg_match("/^url\('([^']+)'\)/", $face['src'], $address);
        $file = rawurldecode((string) parse_url($address[1], PHP_URL_PATH));

        // Not the build's, which a deploy replaces under the maintenance page,
        // nor an address the app itself answers, which is closed meanwhile.
        expect($file)->toStartWith('/fonts/')
            ->and(is_file(public_path($file)))->toBeTrue($file);
    }

    // Nothing else is on its way with an error page; the other one links nothing.
    expect($error['early'])->toBe([asset('fonts/poppins-400.woff2'), asset('fonts/poppins-500.woff2'), asset('fonts/poppins-600.woff2')])
        ->and($maintenance['early'])->toBe([]);
});

it('names in the browser the same cookie and faces as in the page', function () {
    $script = banijFontsFile('resources/js/lib/page-fonts.ts');

    expect($script)->toContain("KEPT_COOKIE = '".PageFonts::KEPT_COOKIE."'")
        ->and(substr_count($script, '1em Poppins'))->toBe(3)
        ->and(substr_count($script, '1em "Li Ador Noirrit"'))->toBe(2);
});

it('waits in the device\'s own faces, only for what Banij\'s two will draw', function () {
    $standIns = banijFontsFile('resources/css/font-stand-ins.css');

    preg_match_all("/font-family:\s*'([^']+ as [^']+)'/", $standIns, $named);
    preg_match("/--font-sans:\s*([^;]+);/", banijFontsFile('resources/css/app.css'), $list);

    // After Banij's own two, never before them, and never a file to fetch.
    expect(array_values(array_unique($named[1])))->toBe(['Arial as Poppins', 'Roboto as Poppins', 'Noto as Li Ador', 'Kohinoor as Li Ador'])
        ->and((string) preg_replace('/\s+/', ' ', $list[1]))->toStartWith("'Poppins', 'Li Ador Noirrit', 'Arial as Poppins', 'Roboto as Poppins', 'Noto as Li Ador', 'Kohinoor as Li Ador',")
        ->and($standIns)->not->toContain('url(')
        ->and(substr_count($standIns, 'unicode-range:'))->toBe(substr_count($standIns, '@font-face {'));
});

it('ships both with the app', function () {
    foreach ([400, 500, 600, 700] as $weight) {
        expect(is_file(public_path("fonts/poppins-{$weight}.woff2")))->toBeTrue();
    }

    foreach (['Regular', 'SemiBold', 'Bold'] as $style) {
        expect(is_file(public_path("fonts/Li Ador Noirrit {$style}.ttf")))->toBeTrue();
    }

    // Banij's own server answers for them, not another company's.
    expect(banijFontsFile('vite.config.ts'))->not->toContain('laravel-vite-plugin/fonts');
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
